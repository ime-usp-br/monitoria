<?php

namespace App\Http\Middleware;

use App\Rules\InternalRedirect;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impede open redirect no fluxo de login SenhaÚnica (TEC-05).
 *
 * O pacote uspdev/senhaunica-socialite registra as rotas `login` e `callback`
 * e guarda o destino em sessão. Este middleware roda antes do controller,
 * sanitizando tanto o parâmetro `redirect` quanto o destino já gravado em
 * sessão/`url.intended`.
 */
class SanitizeLoginRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('login')) {
            $redirect = $request->query('redirect', $request->session()->get('url.intended'));
            $safe = InternalRedirect::sanitize($redirect);

            if ($safe === null) {
                $request->query->remove('redirect');
                $request->session()->forget('url.intended');
            } else {
                $request->query->set('redirect', $safe);
                $request->session()->put('url.intended', $safe);
            }
        }

        if ($request->is('callback')) {
            $key = config('senhaunica.session_key').'.redirect';
            $stack = (array) $request->session()->get($key, []);

            if ($stack !== []) {
                $request->session()->put($key, array_map(
                    fn ($value) => InternalRedirect::sanitize($value) ?? '/',
                    $stack
                ));
            }
        }

        return $next($request);
    }
}
