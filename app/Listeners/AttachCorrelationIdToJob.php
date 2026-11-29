<?php

namespace App\Listeners;

use App\Support\CorrelationId;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Log;
use Sentry\State\Scope;

use function Sentry\configureScope;

class AttachCorrelationIdToJob
{
    public function handle(JobProcessing $event): void
    {
        $jobId = (string) ($event->job->getJobId() ?? '');

        $correlationId = $jobId !== ''
            ? 'job-'.substr(sha1($jobId), 0, 24)
            : CorrelationId::generate();

        CorrelationId::set($correlationId);
        Log::withContext(['correlation_id' => $correlationId]);

        try {
            configureScope(function (Scope $scope) use ($correlationId): void {
                $scope->setTag('correlation_id', $correlationId);
            });
        } catch (\Throwable) {
            // Sentry é opcional.
        }
    }
}
