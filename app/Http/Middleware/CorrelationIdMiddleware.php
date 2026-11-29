<?php

namespace App\Http\Middleware;

use App\Support\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Sentry\State\Scope;
use Symfony\Component\HttpFoundation\Response;

use function Sentry\configureScope;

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

        $response = $next($request);
        $response->headers->set('X-Request-Id', $correlationId);

        return $response;
    }
}
