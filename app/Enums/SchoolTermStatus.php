<?php

namespace App\Enums;

enum SchoolTermStatus: string
{
    case EmPreparacao = 'Em Preparação';
    case EmAndamento = 'Em Andamento';
    case Encerrado = 'Encerrado';

    public function label(): string
    {
        return $this->value;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromLegacy(?string $value): ?self
    {
        return match ($value) {
            self::EmPreparacao->value => self::EmPreparacao,
            'Aberto', self::EmAndamento->value => self::EmAndamento,
            'Fechado', self::Encerrado->value => self::Encerrado,
            default => null,
        };
    }

    /**
     * Valores aceitos como "semestre em andamento" durante a transição
     * (o legado "Aberto" é normalizado para "Em Andamento" pela migration).
     *
     * @return array<int, string>
     */
    public static function openValues(): array
    {
        return ['Aberto', self::EmAndamento->value];
    }

    /**
     * Grafias legadas aceitas durante a transição (normalizadas por
     * App\Support\SelectionStatusMachine / migration 2026_11_29_000000).
     *
     * @return array<int, string>
     */
    public static function legacyValues(): array
    {
        return ['Aberto', 'Fechado'];
    }

    /**
     * Domínio físico de `school_terms.status`: vocabulário canônico + grafias
     * legadas. Fonte única compartilhada por banco, ORM e interface.
     *
     * @return array<int, string>
     */
    public static function databaseValues(): array
    {
        return array_values(array_unique(array_merge(self::values(), self::legacyValues())));
    }

    public function isAndamento(): bool
    {
        return $this === self::EmAndamento;
    }
}
