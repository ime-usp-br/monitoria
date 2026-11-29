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

    public function isAndamento(): bool
    {
        return $this === self::EmAndamento;
    }
}
