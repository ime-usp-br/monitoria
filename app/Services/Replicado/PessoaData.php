<?php

namespace App\Services\Replicado;

final class PessoaData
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

    public function codpes(): ?string
    {
        return isset($this->attributes['codpes']) ? (string) $this->attributes['codpes'] : null;
    }

    public function nompes(): ?string
    {
        return $this->attributes['nompes'] ?? $this->attributes['nompesttd'] ?? null;
    }

    public function nomeSocial(): ?string
    {
        $social = $this->attributes['nome_social'] ?? $this->attributes['nompesttd'] ?? null;

        return $social !== null && $social !== '' ? (string) $social : null;
    }

    public function nomeExibicao(): ?string
    {
        return $this->nomeSocial() ?? $this->nompes();
    }

    public function codema(): ?string
    {
        return isset($this->attributes['codema']) ? (string) $this->attributes['codema'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
