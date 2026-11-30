<?php

namespace App\Listeners;

use App\Models\MailOutbox;
use App\Services\MailOutboxService;
use Illuminate\Queue\Events\JobFailed;

class MarkMailOutboxFailed
{
    public function handle(JobFailed $event): void
    {
        $command = (string) data_get($event->job->payload(), 'data.command', '');

        if ($command === '') {
            return;
        }

        $service = app(MailOutboxService::class);
        $error = mb_substr((string) $event->exception->getMessage(), 0, 2000);

        if (preg_match('/outboxId[^;]*;i:(\d+)/s', $command, $matches)) {
            $service->markFailed((int) $matches[1], $error);

            return;
        }

        foreach (MailOutbox::whereIn('status', [MailOutbox::STATUS_QUEUED, MailOutbox::STATUS_SENDING])->latest('id')->get() as $outbox) {
            if (str_contains($command, $outbox->mailable) && str_contains($command, $outbox->recipient)) {
                $service->markFailed((int) $outbox->id, $error);

                return;
            }
        }
    }
}
