<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Models\SchoolTerm;

class SchoolTermLocator
{
    /**
     * Etapas explícitas e os estados aceitos, em ordem de preferência.
     *
     * @var array<string, array<int, SchoolTermStatus>>
     */
    private const STAGES = [
        'preparacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'turmas' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'solicitacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'inscricao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'selecao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'confirmacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'andamento' => [SchoolTermStatus::EmAndamento],
        'frequencia' => [SchoolTermStatus::EmAndamento],
        'desligamento' => [SchoolTermStatus::EmAndamento],
        'avaliacao' => [SchoolTermStatus::EmAndamento],
        'encerrado' => [SchoolTermStatus::Encerrado],
        'atestado' => [SchoolTermStatus::Encerrado],
        'relatorio' => [SchoolTermStatus::Encerrado],
    ];

    /** @var array<string, SchoolTerm|null> */
    private array $memo = [];

    public function currentFor(SchoolTermStatus $status): ?SchoolTerm
    {
        $key = 'status:'.$status->value;

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = SchoolTerm::where('status', $status->value)
                ->orderByDesc('year')
                ->orderByDesc('period')
                ->first();
        }

        return $this->memo[$key];
    }

    public function forPeriodoId(?int $periodoId): ?SchoolTerm
    {
        if ($periodoId === null) {
            return null;
        }

        $key = 'periodo:'.$periodoId;

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = SchoolTerm::find($periodoId);
        }

        return $this->memo[$key];
    }

    /**
     * Resolve o período da etapa solicitada, sem singleton implícito.
     */
    public function forStage(string $stage, ?int $periodoId = null): ?SchoolTerm
    {
        if ($periodoId !== null) {
            return $this->forPeriodoId($periodoId);
        }

        $statuses = self::STAGES[$stage] ?? null;

        if ($statuses === null) {
            return null;
        }

        foreach ($statuses as $status) {
            $term = $this->currentFor($status);

            if ($term !== null) {
                return $term;
            }
        }

        return null;
    }
}
