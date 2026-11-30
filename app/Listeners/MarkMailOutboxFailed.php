<?php

namespace App\Listeners;

use App\Models\MailOutbox;
use Illuminate\Queue\Events\JobFailed;

class MarkMailOutboxFailed
{
    public function handle(JobFailed $event): void
    {
        $command = (string) data_get($event->job->payload(), 'data.command', '');

        if ($command === '') {
            return;
        }

        if (preg_match('/outboxId[^;]*;i:(\d+)/s', $command, $matches)) {
            MailOutbox::whereKey((int) $matches[1])
                ->whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])
                ->update([
                    'status' => MailOutbox::STATUS_FAILED,
                    'error' => mb_substr((string) $event->exception->getMessage(), 0, 2000),
                ]);

            return;
        }

        foreach (MailOutbox::whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])->latest('id')->get() as $outbox) {
            if (str_contains($command, $outbox->mailable) && str_contains($command, $outbox->recipient)) {
                $outbox->update([
                    'status' => MailOutbox::STATUS_FAILED,
                    'error' => mb_substr((string) $event->exception->getMessage(), 0, 2000),
                ]);
                return;
            }
        }
    }
}
