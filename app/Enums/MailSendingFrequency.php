<?php

namespace App\Enums;

enum MailSendingFrequency: string
{
    case Unica = 'Única';
    case Mensal = 'Mensal';
    case InicioAvaliacao = 'Inicio do período de avaliação';
    case FinalAvaliacao = 'Final do período de avaliação';
    case Manual = 'Manual';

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
            self::Unica->value => self::Unica,
            self::Mensal->value => self::Mensal,
            'Início do período de avaliação', self::InicioAvaliacao->value => self::InicioAvaliacao,
            'Fim do período de avaliação', self::FinalAvaliacao->value => self::FinalAvaliacao,
            self::Manual->value => self::Manual,
            default => null,
        };
    }
}
