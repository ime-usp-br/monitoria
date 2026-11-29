<?php

namespace App\Services\Replicado;

final class TurmaData
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(private readonly array $attributes)
    {
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function fromRow(array $attributes): self
    {
        return new self($attributes);
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return array<int, self>
     */
    public static function fromRows(iterable $rows): array
    {
        $turmas = [];
        foreach ($rows as $row) {
            $turmas[] = new self((array) $row);
        }

        return $turmas;
    }

    public function codtur(): ?string
    {
        return isset($this->attributes['codtur']) ? (string) $this->attributes['codtur'] : null;
    }

    public function coddis(): ?string
    {
        return isset($this->attributes['coddis']) ? (string) $this->attributes['coddis'] : null;
    }

    public function nomdis(): ?string
    {
        return isset($this->attributes['nomdis']) ? (string) $this->attributes['nomdis'] : null;
    }

    public function tiptur(): ?string
    {
        return isset($this->attributes['tiptur']) ? (string) $this->attributes['tiptur'] : null;
    }

    public function dtainitur(): ?string
    {
        return isset($this->attributes['dtainitur']) ? (string) $this->attributes['dtainitur'] : null;
    }

    public function dtafimtur(): ?string
    {
        return isset($this->attributes['dtafimtur']) ? (string) $this->attributes['dtafimtur'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
