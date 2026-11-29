<?php

namespace App\Support;

use App\Enums\SelectionStatus;
use InvalidArgumentException;

class SelectionStatusMachine
{
    /**
     * Transições explícitas permitidas. "Preterir" não é transição: só é
     * permitido enquanto a monitoria está em Aguardando Confirmação, antes de
     * existir frequência/avaliação, e remove o registro pendente.
     *
     * @var array<string, array<int, string>>
     */
    public const TRANSITIONS = [
        'Aguardando Confirmação' => ['Ativo', 'Recusado'],
        'Ativo' => ['Desligado', 'Concluído'],
        'Recusado' => [],
        'Concluído' => [],
        'Desligado' => [],
    ];

    public static function canTransition(SelectionStatus $from, SelectionStatus $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true);
    }

    public static function assertTransition(SelectionStatus $from, SelectionStatus $to): void
    {
        if (! self::canTransition($from, $to)) {
            throw new InvalidArgumentException(
                "Transição de monitoria inválida: {$from->value} → {$to->value}."
            );
        }
    }

    public static function canPreterir(SelectionStatus $status): bool
    {
        return $status === SelectionStatus::AguardandoConfirmacao;
    }

    public static function canDesligar(SelectionStatus $status): bool
    {
        return $status === SelectionStatus::Ativo;
    }

    public static function canReeleger(SelectionStatus $status): bool
    {
        return in_array($status, [SelectionStatus::Recusado, SelectionStatus::Desligado], true);
    }
}
