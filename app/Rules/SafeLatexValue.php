<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SafeLatexValue implements ValidationRule
{
    /**
     * Allowlist para metadados acadêmicos exibidos em LaTeX. Rejeita
     * comandos, cifrões, percentuais, ampersands, chaves e underscores.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            $fail('O campo :attribute é obrigatório para o atestado.');
            return;
        }

        if (preg_match('/^[\pL\pN .,\-\/()]+$/u', $value) !== 1) {
            $fail('O campo :attribute contém caracteres não permitidos no atestado.');
        }
    }
}
