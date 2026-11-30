<?php

use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\EnsureImpersonationAllowed;
use App\Http\Middleware\RateLimitLogin;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\SanitizeLoginRedirect;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustHosts;
use App\Services\TechnicalAlertService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// O repositório de configuração ainda não está vinculado quando o Kernel
// resolve este arquivo. Carregamos a fonte única diretamente para não chamar
// variáveis de ambiente em runtime e manter o comportamento com config:cache.
$monitoriaConfig = require __DIR__.'/../config/monitoria.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($monitoriaConfig) {
        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            (array) ($monitoriaConfig['trusted_proxies'] ?? [])
        )));

        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->prepend(TrustHosts::class);
        $middleware->prepend(CorrelationIdMiddleware::class);

        $webAppend = [
            SanitizeLoginRedirect::class,
            EnsureImpersonationAllowed::class,
        ];

        // Congelamento de relógio exclusivo do E2E. A classe vive em
        // tests/Support/E2e e não é autoloadável em produção. A fonte
        // config/monitoria.php é lida diretamente porque o repositório de
        // configuração ainda não está vinculado neste ponto do boot.
        if (($monitoriaConfig['app_env'] ?? null) === 'testing'
            && filter_var($monitoriaConfig['e2e']['mode'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && ! empty($monitoriaConfig['e2e']['frozen_now'])) {
            $webAppend[] = \Tests\Support\E2e\FreezeE2eClock::class;
        }

        $middleware->web(append: $webAppend);

        $middleware->append(RateLimitLogin::class);
        $middleware->append(SecurityHeaders::class);

        $middleware->validateCsrfTokens(except: ['csp-report']);

        $middleware->alias([
            'guest' => RedirectIfAuthenticated::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Alerta automático de erro 500 (DEC-20). O callback só roda para
        // exceções reportáveis; 404/403/422 e validação já são excluídos pelo
        // handler do framework. Nunca envia payload, cookies ou SQL.
        $exceptions->report(function (\Throwable $exception) {
            try {
                app(TechnicalAlertService::class)->reportException($exception);
            } catch (\Throwable) {
                // Observabilidade nunca pode mascarar a exceção original.
            }
        });
    })->create();
