<?php

namespace App\Jobs;

use App\Mail\Concerns\HasOutboxHeader;
use App\Models\MailOutbox;
use App\Services\MailOutboxService;
use App\Support\CorrelationId;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Worker dedicado da outbox (DOS-016 / INV-006 / DTC-005).
 *
 * A linha é reclamada atomicamente (`queued` -> `sending`) antes de qualquer
 * envio. Um segundo worker que receba o mesmo id não encontra a linha em
 * `queued` e encerra sem enviar. O `MessageSent` do mailable fecha a linha como
 * `sent`; falhas viram `failed` e ficam disponíveis para reenvio.
 */
class SendMailOutboxMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $outboxId, public ?string $correlationId = null)
    {
        // Worker dedicado de e-mail (DTC-005): a própria outbox e o envio real
        // do mailable ficam na fila `mail`, isolados de `import`/`reports`.
        $this->onQueue((string) config('queue.queues.mail', 'mail'));

        // Correlação HTTP -> job -> outbox (DOS-018 / DTC-007). O valor chega
        // pelo payload criado na requisição ou pela linha persistida.
        $this->correlationId ??= CorrelationId::current();
    }

    public function handle(MailOutboxService $service): void
    {
        $this->restoreCorrelationContext();

        $claimed = MailOutbox::whereKey($this->outboxId)
            ->where('status', MailOutbox::STATUS_QUEUED)
            ->update([
                'status' => MailOutbox::STATUS_SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'error' => null,
            ]);

        if ($claimed === 0) {
            Log::debug('mail_outbox: linha não estava queued; envio ignorado.', [
                'outbox_id' => $this->outboxId,
            ]);

            return;
        }

        $outbox = MailOutbox::find($this->outboxId);

        if (! $outbox) {
            return;
        }

        try {
            $mailable = $service->restoreMailable($outbox);

            if (in_array(HasOutboxHeader::class, class_uses_recursive($mailable), true)) {
                $mailable->forOutbox((int) $outbox->id);
            }

            // O envio real também é consumido pelo worker dedicado de e-mail.
            Queue::route(
                \Illuminate\Mail\Mailable::class,
                (string) config('queue.queues.mail', 'mail')
            );

            Mail::to($outbox->recipient)->queue($mailable);
        } catch (Throwable $exception) {
            $service->markFailed((int) $outbox->id, mb_substr($exception->getMessage(), 0, 2000));

            throw $exception;
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->outboxId;
    }

    /**
     * Reaplica no worker a correlação criada na requisição. A linha da outbox
     * é a fonte durável; o payload do job é a fonte em trânsito.
     */
    private function restoreCorrelationContext(): void
    {
        $persisted = MailOutbox::whereKey($this->outboxId)->value('correlation_id');

        $correlationId = CorrelationId::sanitize(
            is_string($persisted) ? $persisted : $this->correlationId
        );

        if ($correlationId === null) {
            return;
        }

        $this->correlationId = $correlationId;
        CorrelationId::set($correlationId);
        Log::withContext(['correlation_id' => $correlationId]);
    }
}
