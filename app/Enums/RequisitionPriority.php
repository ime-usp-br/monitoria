<?php

namespace App\Enums;

enum RequisitionPriority: int
{
    case Importante = 1;
    case ExtremamenteNecessario = 2;
    case Imprescindivel = 3;

    public function label(): string
    {
        return match ($this) {
            self::Imprescindivel => 'Imprescindivel',
            self::ExtremamenteNecessario => 'Extremamente necessário, mas não imprescindivel',
            self::Importante => 'Importante, porém posso abrir mão do auxilio de um monitor',
        };
    }

    /**
     * @return array<int, int>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromLegacy(int|string|null $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom((int) $value);
    }

    /**
     * Domínio físico de `requisitions.priority` (coluna VARCHAR legada).
     *
     * @return array<int, string>
     */
    public static function databaseValues(): array
    {
        return array_map(static fn (int $value): string => (string) $value, self::values());
    }
}
