<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Identificador de correlação por requisição/job (DEC-20).
 *
 * O valor aparece no cabeçalho `X-Request-Id`, no contexto dos logs e na tag
 * do Sentry. Nunca inclui dados pessoais.
 */
final class CorrelationId
{
    private static ?string $current = null;

    public static function generate(): string
    {
        return (string) Str::uuid();
    }

    public static function set(?string $id): void
    {
        self::$current = ($id === null || $id === '') ? null : $id;
    }

    public static function get(): string
    {
        return self::$current ??= self::generate();
    }

    public static function current(): ?string
    {
        return self::$current;
    }

    public static function reset(): void
    {
        self::$current = null;
    }

    /**
     * Aceita somente identificadores simples vindos de proxies confiáveis.
     */
    public static function sanitize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^[A-Za-z0-9._-]{8,64}$/', $value) === 1 ? $value : null;
    }
}
