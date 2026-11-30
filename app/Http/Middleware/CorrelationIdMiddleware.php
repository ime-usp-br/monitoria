<?php

namespace App\Http\Middleware;

use App\Support\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Sentry\State\Scope;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Sentry\configureScope;

/**
 * Correlação por requisição e sinal mínimo de latência/erro (DOS-018 /
 * DTC-007). O `X-Request-Id` recebido de proxy confiável é saneado e
 * reaproveitado; o mesmo valor alimenta logs JSON, Sentry e o payload dos
 * jobs disparados pela requisição.
 */
class CorrelationIdMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $correlationId = CorrelationId::sanitize($request->header('X-Request-Id'))
            ?? CorrelationId::generate();

        CorrelationId::set($correlationId);
        Log::withContext(['correlation_id' => $correlationId]);
        $request->attributes->set('correlation_id', $correlationId);

        try {
            configureScope(function (Scope $scope) use ($correlationId): void {
                $scope->setTag('correlation_id', $correlationId);
            });
        } catch (\Throwable) {
            // Sentry é opcional; observabilidade nunca pode derrubar a request.
        }

        $startedAt = microtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->logRequest($request, null, $startedAt, $exception);

            throw $exception;
        }

        $response->headers->set('X-Request-Id', $correlationId);
        $this->logRequest($request, $response, $startedAt);

        return $response;
    }

    private function logRequest(Request $request, ?Response $response, float $startedAt, ?Throwable $exception = null): void
    {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $context = [
            'method' => $request->getMethod(),
            'route' => $request->route()?->getName(),
            'status' => $response?->getStatusCode(),
            'duration_ms' => $durationMs,
            'error' => $exception === null ? null : $exception::class,
        ];

        try {
            if ($exception !== null || ($response !== null && $response->getStatusCode() >= 500)) {
                Log::warning('http_request', $context);

                return;
            }

            Log::info('http_request', $context);
        } catch (Throwable) {
            // Falha de log nunca interrompe a resposta.
        }
    }
}
