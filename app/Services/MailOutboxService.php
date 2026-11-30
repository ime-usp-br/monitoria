<?php

namespace App\Services;

use App\Mail\Concerns\HasOutboxHeader;
use App\Models\CertificateRequest;
use App\Models\MailOutbox;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * Caixa de saída de e-mails (DEC-13).
 *
 * Todo envio passa por aqui: registra o mailable serializado, o destinatário e
 * o status. Reenvio é permitido apenas para registros `failed`.
 */
class MailOutboxService
{
    public function queue(Mailable $mailable, string $recipient, ?int $certificateRequestId = null): MailOutbox
    {
        $outbox = MailOutbox::create([
            'mailable' => get_class($mailable),
            'recipient' => $recipient,
            'subject' => null,
            'payload' => base64_encode(serialize($mailable)),
            'status' => MailOutbox::STATUS_QUEUED,
            'attempts' => 0,
            'certificate_request_id' => $certificateRequestId,
        ]);

        if ($certificateRequestId !== null) {
            CertificateRequest::whereKey($certificateRequestId)->update(['outbox_id' => (string) $outbox->id]);
        }

        $this->dispatch($mailable, $recipient, $outbox);

        return $outbox;
    }

    public function retry(MailOutbox $outbox): MailOutbox
    {
        if (! $outbox->isFailed()) {
            throw new InvalidArgumentException('Somente envios com falha podem ser reenviados.');
        }

        $mailable = $this->restore($outbox);

        return DB::transaction(function () use ($outbox, $mailable) {
            $outbox->update([
                'status' => MailOutbox::STATUS_QUEUED,
                'attempts' => $outbox->attempts + 1,
                'error' => null,
                'sent_at' => null,
            ]);

            $this->dispatch($mailable, $outbox->recipient, $outbox);

            return $outbox->refresh();
        });
    }

    /**
     * Reenvia somente os registros em falha.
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
        foreach ($query->get() as $outbox) {
            $this->retry($outbox);
            $count++;
        }

        return $count;
    }

    public function markSent(int $outboxId): void
    {
        MailOutbox::whereKey($outboxId)->update([
            'status' => MailOutbox::STATUS_SENT,
            'sent_at' => now(),
            'error' => null,
        ]);
    }

    public function markFailed(int $outboxId, ?string $error = null): void
    {
        MailOutbox::whereKey($outboxId)->update([
            'status' => MailOutbox::STATUS_FAILED,
            'error' => $error,
        ]);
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

    private function dispatch(Mailable $mailable, string $recipient, MailOutbox $outbox): void
    {
        if (in_array(HasOutboxHeader::class, class_uses_recursive($mailable), true)) {
            $mailable->outboxId = $outbox->id;
        }

        Mail::to($recipient)->queue($mailable);
    }

    private function restore(MailOutbox $outbox): Mailable
    {
        $mailable = $outbox->payload ? unserialize(base64_decode($outbox->payload), ['allowed_classes' => true]) : null;

        if (! $mailable instanceof Mailable) {
            Log::error('Payload inválido em mail_outbox; reenvio abortado.', ['outbox_id' => $outbox->id]);
            throw new InvalidArgumentException('Não foi possível restaurar o e-mail para reenvio.');
        }

        return $mailable;
    }
}
