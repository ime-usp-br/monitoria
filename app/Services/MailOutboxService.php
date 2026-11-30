<?php

namespace App\Services;

use App\Jobs\SendMailOutboxMessage;
use App\Mail\Outbox\MailOutboxPayload;
use App\Models\CertificateRequest;
use App\Models\MailOutbox;
use App\Support\CorrelationId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Caixa de saída de e-mails (DEC-13 / DOS-016 / INV-006 / DTC-005).
 *
 * A linha `queued` nasce na transação da regra de negócio. O job que a envia
 * só é despachado após o commit (`afterCommit`); um rollback da regra de
 * negócio remove a linha e nunca há envio. O worker reclama a linha de forma
 * atômica (`queued` -> `sending`) antes de enfileirar o mailable, de modo que
 * retries concorrentes não duplicam envios.
 */
class MailOutboxService
{
    /**
     * Tempo máximo que uma linha pode permanecer em `sending` antes de ser
     * considerada órfã por worker morto no meio do envio.
     */
    public const STALE_SENDING_SECONDS = 600;

    /**
     * Limite de exibição do erro técnico na Caixa de Saída (DTC-016).
     */
    public const ERROR_DISPLAY_LIMIT = 300;

    /**
     * Sanitiza a mensagem técnica antes de persistir/exibir (DTC-016).
     *
     * Remove caracteres de controle e novas linhas (evita forjar linhas de
     * log), descarta credenciais embutidas na URL e remove query string e
     * fragmento, que frequentemente carregam tokens. O texto restante é
     * truncado para não expor pilhas completas ao operador.
     */
    public static function sanitizeErrorText(?string $error, int $limit = self::ERROR_DISPLAY_LIMIT): ?string
    {
        if ($error === null) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", $error);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = str_replace("\n", ' ', $text);

        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://)([^/\s@]+@)~i', '$1', $text);
        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s<>"?]+)\?[^\s<>"]*~i', '$1', $text);
        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s<>"#]+)#[^\s<>"]*~i', '$1', $text);

        $text = trim($text);

        if ($text === '') {
            return null;
        }

        return $limit > 0 ? Str::limit($text, $limit) : $text;
    }

    public function queue(
        Mailable $mailable,
        string $recipient,
        ?int $certificateRequestId = null,
        ?string $idempotencyKey = null
    ): MailOutbox {
        $payload = MailOutboxPayload::fromMailable($mailable);
        $idempotencyKey ??= (string) Str::uuid();

        if ($existing = MailOutbox::where('idempotency_key', $idempotencyKey)->first()) {
            return $existing;
        }

        try {
            $outbox = MailOutbox::create([
                'mailable' => $payload->mailableClass(),
                'recipient' => $recipient,
                'subject' => null,
                'payload' => $payload->toJson(),
                'payload_version' => $payload->version(),
                'idempotency_key' => $idempotencyKey,
                'correlation_id' => CorrelationId::current(),
                'status' => MailOutbox::STATUS_QUEUED,
                'attempts' => 0,
                'certificate_request_id' => $certificateRequestId,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = MailOutbox::where('idempotency_key', $idempotencyKey)->first();

            if (! $existing) {
                throw $exception;
            }

            return $existing;
        }

        if ($certificateRequestId !== null) {
            CertificateRequest::whereKey($certificateRequestId)->update(['outbox_id' => (string) $outbox->id]);
        }

        $this->dispatchAfterCommit($outbox);

        return $outbox;
    }

    public function retry(MailOutbox $outbox): MailOutbox
    {
        if (! $outbox->isFailed()) {
            throw new InvalidArgumentException('Somente envios com falha podem ser reenviados.');
        }

        // Valida o payload antes de reabrir a linha; envelope inválido não deve
        // voltar para a fila.
        $this->restoreMailable($outbox);

        $outbox = DB::transaction(function () use ($outbox) {
            $reopened = MailOutbox::whereKey($outbox->id)
                ->where('status', MailOutbox::STATUS_FAILED)
                ->update([
                    'status' => MailOutbox::STATUS_QUEUED,
                    'error' => null,
                    'sent_at' => null,
                ]);

            if ($reopened > 0) {
                $this->syncCertificateRequestStatus($outbox, CertificateRequest::STATUS_PENDENTE);
            }

            return $outbox->refresh();
        });

        $this->dispatchAfterCommit($outbox);

        return $outbox;
    }

    /**
     * Reenvia somente os registros em falha, em lotes com teto explícito
     * (DTC-006/CTN-039): nunca carrega toda a caixa de saída em memória.
     *
     * @return int quantidade reenfileirada
     */
    public function retryFailed(?int $onlyId = null): int
    {
        $query = MailOutbox::where('status', MailOutbox::STATUS_FAILED);
        if ($onlyId !== null) {
            $query->whereKey($onlyId);
        }

        $count = 0;
        $cap = max(1, (int) config('queue.batch.max_per_dispatch', 500));
        $chunkSize = max(1, (int) config('queue.batch.chunk_size', 100));

        $query->orderBy('id')->chunkById($chunkSize, function ($rows) use (&$count, $cap) {
            foreach ($rows as $outbox) {
                if ($count >= $cap) {
                    return false;
                }

                $this->retry($outbox);
                $count++;
            }

            return true;
        });

        return $count;
    }

    /**
     * Varre linhas órfãs da outbox.
     *
     * 1. `queued` sem job: worker morreu entre o commit e o dispatch.
     * 2. `sending` estagnada: worker morreu entre o claim e o envio (SIGKILL,
     *    timeout de processo), então o `MailFailuing` nunca disparou. A linha é
     *    reaberta para `queued` e reenfileirada.
     *
     * O claim atômico do job (`queued` -> `sending`) garante que a varredura
     * não duplica envios mesmo se dois jobs forem enfileirados: só um worker
     * encontra a linha em `queued` e os demais encerram sem enviar.
     */
    public function sweepOrphaned(int $olderThanSeconds = 120, ?int $staleSendingSeconds = null): int
    {
        $staleSendingSeconds ??= self::STALE_SENDING_SECONDS;
        $count = 0;

        $cutoff = now()->subSeconds(max(0, $olderThanSeconds));

        MailOutbox::where('status', MailOutbox::STATUS_QUEUED)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$count) {
                foreach ($rows as $outbox) {
                    $this->dispatchAfterCommit($outbox);
                    $count++;
                }
            });

        $staleCutoff = now()->subSeconds(max(0, $staleSendingSeconds));

        MailOutbox::where('status', MailOutbox::STATUS_SENDING)
            ->where('updated_at', '<=', $staleCutoff)
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$count, $staleCutoff) {
                foreach ($rows as $outbox) {
                    $reopened = MailOutbox::whereKey($outbox->id)
                        ->where('status', MailOutbox::STATUS_SENDING)
                        ->where('updated_at', '<=', $staleCutoff)
                        ->update([
                            'status' => MailOutbox::STATUS_QUEUED,
                            'error' => null,
                        ]);

                    if ($reopened === 0) {
                        continue;
                    }

                    $this->dispatchAfterCommit($outbox->refresh());
                    $count++;
                }
            });

        return $count;
    }

    public function markSent(int $outboxId): int
    {
        $outbox = MailOutbox::find($outboxId);

        $updated = MailOutbox::whereKey($outboxId)
            ->whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])
            ->update([
                'status' => MailOutbox::STATUS_SENT,
                'sent_at' => now(),
                'error' => null,
            ]);

        if ($updated > 0 && $outbox !== null) {
            $this->syncCertificateRequestStatus($outbox, CertificateRequest::STATUS_ENVIADO);
        }

        return $updated;
    }

    public function markFailed(int $outboxId, ?string $error = null): int
    {
        $outbox = MailOutbox::find($outboxId);

        $updated = MailOutbox::whereKey($outboxId)
            ->whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])
            ->update([
                'status' => MailOutbox::STATUS_FAILED,
                'error' => self::sanitizeErrorText($error, 2000),
            ]);

        if ($updated > 0 && $outbox !== null) {
            $this->syncCertificateRequestStatus($outbox, CertificateRequest::STATUS_ERRO);
        }

        return $updated;
    }

    /**
     * Mantém `certificate_requests.status` coerente com o estado real da
     * outbox (RGN-009 / CTN-011).
     */
    private function syncCertificateRequestStatus(MailOutbox $outbox, string $status): void
    {
        if ($outbox->certificate_request_id === null) {
            return;
        }

        $request = CertificateRequest::find($outbox->certificate_request_id);

        // Um pedido cancelado não volta a `enviado`/`erro` por evento atrasado.
        if ($request === null || $request->status === CertificateRequest::STATUS_CANCELADO) {
            return;
        }

        // Só há um pedido ativo por seleção. Um evento atrasado de um pedido
        // antigo não pode reativá-lo quando já existe uma reemissão ativa.
        if (in_array($status, CertificateRequest::ACTIVE_STATUSES, true)) {
            $otherActive = CertificateRequest::where('selection_id', $request->selection_id)
                ->whereKeyNot($request->getKey())
                ->whereIn('status', CertificateRequest::ACTIVE_STATUSES)
                ->exists();

            if ($otherActive) {
                return;
            }
        }

        $request->update(['status' => $status]);
    }

    /**
     * Elimina linhas de outbox acima do prazo de retenção (DOS-012 / RGN-013).
     *
     * A outbox guarda destinatário, assunto e payload serializado com PII. É
     * tratada antes de `certificate_requests` porque a FK
     * `mail_outbox.certificate_request_id` é `RESTRICT`; apagar a linha-filha
     * libera a referência sem tocar no histórico do atestado.
     */
    public function purgeExpired(Carbon $cutoff): int
    {
        return MailOutbox::where('created_at', '<', $cutoff)->delete();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function restoreMailable(MailOutbox $outbox): Mailable
    {
        try {
            return MailOutboxPayload::fromStored(
                $outbox->payload,
                $outbox->payload_version,
                $outbox->mailable
            )->restoreMailable();
        } catch (Throwable $exception) {
            Log::error('Payload inválido em mail_outbox; envio abortado.', [
                'outbox_id' => $outbox->id,
                'version' => $outbox->payload_version,
            ]);

            throw new InvalidArgumentException('Não foi possível restaurar o e-mail da outbox.', 0, $exception);
        }
    }

    private function dispatchAfterCommit(MailOutbox $outbox): void
    {
        SendMailOutboxMessage::dispatch($outbox->getKey(), $outbox->correlation_id)
            ->onQueue((string) config('queue.queues.mail', 'mail'))
            ->afterCommit();
    }
}
