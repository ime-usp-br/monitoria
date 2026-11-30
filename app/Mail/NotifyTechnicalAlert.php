<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Alerta técnico operacional (DEC-20). Abstraído por `TechnicalAlertService`,
 * que registra o alerta no canal `alerts` antes de enfileirá-lo na outbox
 * transacional (INV-006/DTC-005).
 */
class NotifyTechnicalAlert extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, scalar|null>  $details
     */
    public function __construct(
        public string $title,
        public array $details = [],
        public ?string $correlationId = null
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject('[Monitoria] '.$this->title)
            ->view('emails.technicalAlert', [
                'title' => $this->title,
                'details' => $this->details,
                'correlationId' => $this->correlationId,
                'generatedAt' => now()->format('d/m/Y H:i:s'),
            ]);
    }
}
