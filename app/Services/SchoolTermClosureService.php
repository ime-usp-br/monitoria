<?php

namespace App\Services;

use App\Models\SchoolTerm;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fachada de compatibilidade do encerramento de períodos.
 *
 * FIS-003: a escrita de `school_terms` e `selections` pertence a
 * `SchoolTermService` (dono de `school_terms`) e a
 * `SelectionManagementService` (dono de `selections`). Este serviço apenas
 * orquestra chamando os donos, sem gravar nenhuma das tabelas diretamente.
 */
class SchoolTermClosureService
{
    /**
     * Fecha períodos vencidos com cascata transacional e catch-up. Delega ao
     * dono único de `school_terms` (RGN-001 / RGN-002 / CTN-001 / CTN-002).
     *
     * @return array<int, int> IDs dos períodos fechados nesta execução.
     */
    public function closeFinishedTerms(?Carbon $now = null): array
    {
        return app(SchoolTermService::class)->closeFinishedTerms($now);
    }

    /**
     * Encerra um período previamente bloqueado, delegando a escrita ao dono.
     *
     * Deve ser chamado dentro de uma transação do chamador para que status e
     * seleções sejam atômicos (RGN-002 / CTN-002 / CTN-003).
     *
     * @return int quantidade de seleções concluídas
     */
    public function closeTerm(SchoolTerm $term): int
    {
        return DB::transaction(fn () => app(SchoolTermService::class)->closeLockedTerm($term));
    }

    /**
     * Reconciliação de reabertura delegada ao dono de `selections`.
     *
     * @return int quantidade de seleções concluídas
     */
    public function reconcileForReopen(SchoolTerm $term): int
    {
        return app(SchoolTermService::class)->reconcileForReopen($term);
    }

    /**
     * Alias explícito para execução de catch-up no boot do scheduler.
     *
     * @return array<int, int>
     */
    public function runCatchUp(?Carbon $now = null): array
    {
        return $this->closeFinishedTerms($now);
    }
}
