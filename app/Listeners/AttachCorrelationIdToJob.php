<?php

namespace App\Listeners;

use App\Support\CorrelationId;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Log;
use Sentry\State\Scope;

use function Sentry\configureScope;

/**
 * Propagação do correlation_id HTTP -> job (DOS-018 / DTC-007).
 *
 * O identificador é criado na requisição pelo `CorrelationIdMiddleware` e
 * injetado no payload da fila por `Queue::createPayloadUsing` (registrado em
 * `AppServiceProvider`). Quando o job nasce fora de uma requisição (scheduler,
 * retry administrativo), o identificador persistido na outbox é reaplicado
 * pelo próprio job. Nunca geramos um id sintético por job: sem upstream, a
 * execução é a raiz do trace.
 */
class AttachCorrelationIdToJob
{
    public function handle(JobProcessing $event): void
    {
        $correlationId = CorrelationId::sanitize($this->fromPayload($event))
            ?? CorrelationId::generate();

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

    private function fromPayload(JobProcessing $event): ?string
    {
        try {
            $payload = $event->job->payload();
        } catch (\Throwable) {
            return null;
        }

        $value = $payload['correlation_id'] ?? null;

        return is_string($value) ? $value : null;
    }
}
