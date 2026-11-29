<?php

namespace App\Services\Replicado;

use Throwable;

/**
 * Resultado tipado de uma consulta ao Replicado.
 *
 * Os três estados substituem o antigo "array vazio" ambíguo: queda do
 * Replicado não pode ser confundida com "pessoa inexistente" (DEC-12).
 */
final class ReplicadoResult
{
    public const OK = 'ok';
    public const UNAVAILABLE = 'unavailable';
    public const NOT_FOUND = 'not_found';

    /**
     * @param  mixed  $data
     */
    public function __construct(
        public readonly string $status,
        public readonly mixed $data = null,
        public readonly ?string $error = null
    ) {
    }

    public static function ok(mixed $data): self
    {
        return new self(self::OK, $data);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, []);
    }

    public static function unavailable(?string $error = null): self
    {
        return new self(self::UNAVAILABLE, [], $error);
    }

    public static function fromThrowable(Throwable $exception): self
    {
        return self::unavailable($exception->getMessage());
    }

    public function isOk(): bool
    {
        return $this->status === self::OK;
    }

    public function isUnavailable(): bool
    {
        return $this->status === self::UNAVAILABLE;
    }

    public function isNotFound(): bool
    {
        return $this->status === self::NOT_FOUND;
    }

    /**
     * Verdadeiro apenas quando a fonte respondeu e não havia registros.
     * Indisponibilidade não é "vazio": é erro observável.
     */
    public function isEmpty(): bool
    {
        if ($this->isNotFound()) {
            return true;
        }

        return $this->isOk() && $this->data === [];
    }

    public function dataOr(mixed $default = null): mixed
    {
        return $this->isOk() ? $this->data : $default;
    }
}
