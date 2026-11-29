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

    public function isVigente(): bool
    {
        return in_array($this, self::ACTIVE_STATUSES, true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Recusado, self::Concluido, self::Desligado], true);
    }
}
