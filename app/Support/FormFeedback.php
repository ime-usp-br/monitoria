<?php

namespace App\Support;

use Illuminate\Support\ViewErrorBag;

/**
 * Atributos ARIA de associação entre campo e erro de validação (RGN-007).
 *
 * A fonte de restrições continua sendo o Form Request; a view apenas espelha
 * o erro usando o mesmo nome de campo para gerar um id estável.
 */
class FormFeedback
{
    public static function errorId(string $field): string
    {
        $normalized = preg_replace('/[^A-Za-z0-9_-]+/', '-', $field) ?? $field;

        return trim($normalized, '-').'-error';
    }

    public static function attributes(ViewErrorBag $errors, string $field): string
    {
        if (! $errors->has($field)) {
            return 'aria-invalid="false"';
        }

        return 'aria-invalid="true" aria-describedby="'.self::errorId($field).'"';
    }
}
