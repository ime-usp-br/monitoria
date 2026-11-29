<?php

namespace App\Mail\Concerns;

/**
 * Permite correlacionar o envio real (MessageSent) ao registro em mail_outbox,
 * inclusive quando o mailable é processado pelo worker.
 */
trait HasOutboxHeader
{
    public ?int $outboxId = null;

    /**
     * Espera progressiva entre tentativas de envio (DEC-20): 1 min, 5 min e
     * 15 min. Evita martelar um SMTP indisponível e dá tempo de o operador
     * corrigir credenciais/rede.
     *
     * @var array<int, int>
     */
    public array $backoff = [60, 300, 900];

    protected function attachOutboxHeader(): void
    {
        $this->withSymfonyMessage(function ($message) {
            if (! $this->outboxId) {
                return;
            }

            $headers = $message->getHeaders();
            if (! $headers->has('X-Outbox-Id')) {
                $headers->addTextHeader('X-Outbox-Id', (string) $this->outboxId);
            }
        });
    }
}
