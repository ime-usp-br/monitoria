<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * RGN-015 / INV-004 — impersonação excepcional e auditada.
 *
 * - Em produção, qualquer tentativa em `/loginas` ou `/undologinas` é
 *   recusada mesmo que a rota do vendor exista (defesa em profundidade).
 * - Fora de produção, a exceção exige motivo, expiração curta e alvo que não
 *   seja Administrador; o início e o fim são gravados na trilha.
 */
class EnsureImpersonationAllowed
{
    public const SESSION_KEY = 'impersonation_audit';

    private const ROUTES = [
        'SenhaunicaLoginAsForm',
        'SenhaunicaLoginAs',
        'SenhaunicaUndoLoginAs',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (! $this->isImpersonationRequest($request)) {
            return $next($request);
        }

        $actor = $request->user();

        if (app()->isProduction()) {
            $this->deny($actor, 'production_disabled', $this->targetCodpes($request));
            abort(403, 'Impersonação desabilitada em produção.');
        }

        $name = $request->route()?->getName();

        if ($name === 'SenhaunicaUndoLoginAs' || $this->isPath($request, 'undologinas')) {
            return $this->handleUndo($request, $next);
        }

        if ($request->isMethod('POST') && $this->isPath($request, 'loginas')) {
            return $this->handleStart($request, $next);
        }

        return $next($request);
    }

    private function handleStart(Request $request, Closure $next)
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $validator = Validator::make($request->all(), [
            'codpes' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
            'expires_at' => ['required', 'date', 'after:now'],
        ]);

        if ($validator->fails()) {
            $this->deny($actor, 'invalid_payload', $this->targetCodpes($request), [
                'errors' => $validator->errors()->all(),
            ]);

            throw new ValidationException($validator);
        }

        $targetCodpes = (string) $request->input('codpes');
        $reason = trim((string) $request->input('reason'));
        $expiresAt = Carbon::parse((string) $request->input('expires_at'));

        $ttl = max(1, (int) config('senhaunica.impersonation.ttl_minutes', 30));

        if ($expiresAt->greaterThan(now()->addMinutes($ttl))) {
            throw ValidationException::withMessages([
                'expires_at' => "A expiração máxima é de {$ttl} minutos.",
            ]);
        }

        $target = User::where('codpes', $targetCodpes)->first();

        if ((string) $actor->codpes === $targetCodpes) {
            $this->deny($actor, 'self_impersonation', $targetCodpes);
            abort(403, 'Não é permitido impersonar a própria conta.');
        }

        if ($this->isAdministratorTarget($target, $targetCodpes)) {
            $this->deny($actor, 'administrator_target', $targetCodpes);
            abort(403, 'Impersonação de Administrador não é permitida.');
        }

        $context = [
            'actor_id' => $actor->getKey(),
            'actor_codpes' => (string) $actor->codpes,
            'target_codpes' => $targetCodpes,
            'target_id' => $target?->getKey(),
            'reason' => $reason,
            'expires_at' => $expiresAt->toIso8601String(),
            'started_at' => now()->toIso8601String(),
        ];

        Session::put(self::SESSION_KEY, $context);

        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            Session::forget(self::SESSION_KEY);
            throw $exception;
        }

        if (! Auth::check() || (string) Auth::user()->codpes !== $targetCodpes) {
            Session::forget(self::SESSION_KEY);
            $this->deny($actor, 'target_not_assumed', $targetCodpes);

            return $response;
        }

        app(AuditLogger::class)->impersonationStarted($actor, $targetCodpes, $reason, $expiresAt, $target);

        return $response;
    }

    private function handleUndo(Request $request, Closure $next)
    {
        $context = Session::get(self::SESSION_KEY);
        $context = is_array($context) ? $context : null;

        $response = $next($request);

        if ($context === null || ! Auth::check()) {
            return $response;
        }

        if ((string) Auth::user()->codpes !== (string) ($context['actor_codpes'] ?? '')) {
            return $response;
        }

        app(AuditLogger::class)->impersonationEnded(
            User::find($context['actor_id'] ?? null),
            (string) ($context['target_codpes'] ?? ''),
            $context,
            User::find($context['target_id'] ?? null)
        );

        Session::forget(self::SESSION_KEY);

        return $response;
    }

    private function isImpersonationRequest(Request $request): bool
    {
        $name = $request->route()?->getName();

        return in_array($name, self::ROUTES, true)
            || $this->isPath($request, 'loginas')
            || $this->isPath($request, 'undologinas');
    }

    private function isPath(Request $request, string $path): bool
    {
        return trim($request->path(), '/') === $path;
    }

    private function targetCodpes(Request $request): ?string
    {
        $codpes = $request->input('codpes');

        return $codpes === null ? null : (string) $codpes;
    }

    private function isAdministratorTarget(?User $target, string $codpes): bool
    {
        if ($target !== null && $target->hasRole('Administrador')) {
            return true;
        }

        return in_array($codpes, array_map('strval', (array) config('monitoria.log_as_administrator', [])), true);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function deny(?User $actor, string $reason, ?string $targetCodpes = null, array $context = []): void
    {
        try {
            app(AuditLogger::class)->impersonationDenied($actor, $reason, $targetCodpes, $context);
        } catch (\Throwable $exception) {
            Log::warning('Falha ao registrar negativa de impersonação.', [
                'reason' => $reason,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
