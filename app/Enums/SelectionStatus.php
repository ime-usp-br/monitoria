<?php

namespace App\Enums;

enum SelectionStatus: string
{
    case AguardandoConfirmacao = 'Aguardando Confirmação';
    case Recusado = 'Recusado';
    case Ativo = 'Ativo';
    case Concluido = 'Concluído';
    case Desligado = 'Desligado';

    /** @var array<int, self> */
    public const ACTIVE_STATUSES = [self::AguardandoConfirmacao, self::Ativo];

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
            'Selecionado', self::AguardandoConfirmacao->value => self::AguardandoConfirmacao,
            self::Recusado->value => self::Recusado,
            self::Ativo->value => self::Ativo,
            'Concluido', self::Concluido->value => self::Concluido,
            self::Desligado->value => self::Desligado,
            default => null,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function activeValues(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::ACTIVE_STATUSES);
    }

    /**
     * Grafias legadas aceitas durante a transição (normalizadas por
     * App\Support\SelectionStatusMachine / migration 2026_11_29_000000).
     *
     * @return array<int, string>
     */
    public static function legacyValues(): array
    {
        return ['Selecionado', 'Concluido'];
    }

    /**
     * Domínio físico de `selections.sitatl`: vocabulário canônico + grafias
     * legadas. Fonte única compartilhada por banco, ORM e interface.
     *
     * @return array<int, string>
     */
    public static function databaseValues(): array
    {
        return array_values(array_unique(array_merge(self::values(), self::legacyValues())));
    }

    public function isVigente(): bool
    {
        return in_array($this, self::ACTIVE_STATUSES, true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Recusado, self::Concluido, self::Desligado], true);
    }
}
