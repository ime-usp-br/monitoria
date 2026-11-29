<?php

namespace App\Services\Replicado;

use RuntimeException;

/**
 * Sinaliza indisponibilidade do Replicado em operações que não possuem
 * alternativa segura de leitura (ex.: leitura usada para escrita dependente).
 *
 * O adaptador tipado (`fetch`/`fetchAll`) devolve `ReplicadoResult::unavailable`;
 * os atalhos legados `rows()`/`row()` lançam esta exceção para impedir que a
 * indisponibilidade seja confundida com "ausência de dados" (INV-011).
 */
final class ReplicadoUnavailableException extends RuntimeException
{
    public static function fromResult(ReplicadoResult $result): self
    {
        return new self(
            'Replicado indisponível: '.($result->error ?? 'erro desconhecido')
        );
    }
}
