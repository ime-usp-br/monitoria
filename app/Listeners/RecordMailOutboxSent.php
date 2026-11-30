<?php

namespace App\Listeners;

use App\Models\MailOutbox;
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

        $updated = MailOutbox::whereKey((int) $value)
            ->whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])
            ->update(['status' => MailOutbox::STATUS_SENT, 'sent_at' => now(), 'error' => null]);

        if ($updated === 0) {
            Log::debug('mail_outbox: envio não estava pendente.', ['outbox_id' => (int) $value]);
        }
    }
}
