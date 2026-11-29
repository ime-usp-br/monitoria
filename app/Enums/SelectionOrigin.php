<?php

namespace App\Enums;

enum SelectionOrigin: string
{
    case Inscricao = 'inscricao';
    case EleicaoNaoInscrito = 'eleicao_nao_inscrito';
    case ImportacaoLegada = 'importacao_legada';

    public function label(): string
    {
        return match ($this) {
            self::Inscricao => 'Inscrição',
            self::EleicaoNaoInscrito => 'Eleição de aluno não inscrito',
            self::ImportacaoLegada => 'Importação legada',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
