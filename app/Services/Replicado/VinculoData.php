<?php

namespace App\Services\Replicado;

use Carbon\Carbon;

final class VinculoData
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(private readonly array $attributes)
    {
    }

    public function tipvin(): string
    {
        return (string) ($this->attributes['tipvin'] ?? '');
    }

    public function tipfnc(): string
    {
        return (string) ($this->attributes['tipfnc'] ?? '');
    }

    public function dtafimvin(): ?string
    {
        $value = $this->attributes['dtafimvin'] ?? null;

        return $value !== null && $value !== '' ? (string) $value : null;
    }

    public function dtainivin(): ?Carbon
    {
        $value = $this->attributes['dtainivin'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public function isAtivo(): bool
    {
        return $this->dtafimvin() === null;
    }

    public function isAluno(): bool
    {
        return str_contains($this->tipvin(), 'ALUNOGR')
            || str_contains($this->tipvin(), 'ALUNOPOS')
            || str_contains($this->tipvin(), 'ALUNOPOSESP');
    }

    public function isDocente(): bool
    {
        return str_contains($this->tipvin(), 'SERVIDOR') && $this->tipfnc() === 'Docente';
    }

    /**
     * @return array<int, string>
     */
    public function roles(): array
    {
        $roles = [];
        if ($this->isAluno()) {
            $roles[] = 'Aluno';
        }
        if ($this->isDocente()) {
            $roles[] = 'Docente';
        }

        return $roles;
    }
}
