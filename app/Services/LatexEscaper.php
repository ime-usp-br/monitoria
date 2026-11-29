<?php

namespace App\Services;

class LatexEscaper
{
    /**
     * Neutraliza caracteres especiais de LaTeX em qualquer valor interpolado
     * em templates (.blade.php) usados para gerar PDF.
     */
    public static function escape(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';

        return strtr($value, [
            '\\' => '\textbackslash{}',
            '{' => '\{',
            '}' => '\}',
            '$' => '\$',
            '&' => '\&',
            '#' => '\#',
            '^' => '\textasciicircum{}',
            '_' => '\_',
            '%' => '\%',
            '~' => '\textasciitilde{}',
        ]);
    }
}
