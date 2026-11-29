<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Aceita apenas destinos internos relativos ("/...") no login SenhaÚnica.
 *
 * Rejeita URLs absolutas, scheme-relative ("//evil"), barras invertidas,
 * javascript:/data: e qualquer destino que, após decodificação percentual,
 * escape do próprio sistema (TEC-05).
 */
class InternalRedirect implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::sanitize($value) === null) {
            $fail('O destino de redirecionamento deve ser um caminho interno.');
        }
    }

    public static function sanitize(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return '/';
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
            return null;
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $value) === 1) {
            return null;
        }

        if (! str_starts_with($value, '/')) {
            return null;
        }

        $decoded = rawurldecode($value);

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded) === 1) {
            return null;
        }

        if (str_starts_with($decoded, '//') || str_contains($decoded, '://')) {
            return null;
        }

        if (preg_match('/^\/\s*\//', $decoded) === 1) {
            return null;
        }

        return $value;
    }
}
