<?php

namespace App\Listeners;

use App\Services\MailOutboxService;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;

class RecordMailOutboxSent
{
    public function handle(MessageSent $event): void
    {
        $header = $event->message->getHeaders()->get('X-Outbox-Id');
        $value = $header?->getBodyAsString();

        if (! $value || ! ctype_digit($value)) {
            return;
        }

        $updated = app(MailOutboxService::class)->markSent((int) $value);

        if ($updated === 0) {
            Log::debug('mail_outbox: envio não estava pendente.', ['outbox_id' => (int) $value]);
        }
    }
}
