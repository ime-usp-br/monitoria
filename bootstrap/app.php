<?php

use App\Http\Middleware\FreezeE2eClock;
use App\Http\Middleware\RateLimitLogin;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\SanitizeLoginRedirect;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustHosts;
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
        api: __DIR__.'/../routes/api.php',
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

        $webAppend = [SanitizeLoginRedirect::class];

        if (! empty($monitoriaConfig['e2e']['frozen_now'])) {
            $webAppend[] = FreezeE2eClock::class;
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
        //
    })->create();
