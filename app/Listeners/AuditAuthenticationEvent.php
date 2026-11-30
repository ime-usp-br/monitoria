<?php

namespace App\Listeners;

use App\Http\Middleware\EnsureImpersonationAllowed;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Session;

/**
 * Registra login/logout na trilha de auditoria (INV-004).
 *
 * Durante impersonação, o ator real é preservado a partir do contexto
 * gravado pelo middleware, evitando que o alvo apareça como autor das ações.
 */
class AuditAuthenticationEvent
{
    public function handle(Login|Logout $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $context = Session::get(EnsureImpersonationAllowed::SESSION_KEY);
        $context = is_array($context) ? $context : null;

        if ($event instanceof Login) {
            app(AuditLogger::class)->authenticationEvent(AuditLogger::AUTH_LOGIN, $user, $context);

            return;
        }

        if ($context !== null) {
            $actor = User::find($context['actor_id'] ?? null);
            $target = User::find($context['target_id'] ?? null);

            app(AuditLogger::class)->impersonationEnded(
                $actor,
                (string) ($context['target_codpes'] ?? $user->codpes),
                $context,
                $target,
                'logout'
            );

            Session::forget(EnsureImpersonationAllowed::SESSION_KEY);
        }

        app(AuditLogger::class)->authenticationEvent(AuditLogger::AUTH_LOGOUT, $user);
    }
}
