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

    public function codtur(): ?string
    {
        return isset($this->attributes['codtur']) ? (string) $this->attributes['codtur'] : null;
    }

    public function coddis(): ?string
    {
        return isset($this->attributes['coddis']) ? (string) $this->attributes['coddis'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
