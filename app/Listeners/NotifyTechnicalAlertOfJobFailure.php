<?php

namespace App\Listeners;

use App\Services\TechnicalAlertService;
use Illuminate\Queue\Events\JobFailed;

class NotifyTechnicalAlertOfJobFailure
{
    public function __construct(private TechnicalAlertService $alerts)
    {
    }

    public function handle(JobFailed $event): void
    {
        $this->alerts->reportFailedJob(
            $event->job->resolveName(),
            $event->connectionName,
            $event->job->getQueue(),
            $event->exception
        );
    }
}
