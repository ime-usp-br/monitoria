<?php

namespace App\Services;

use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Resolve explicitamente a solicitação de referência de uma turma, sem
 * assumir `SchoolClass::requisition` (hasOne) em turmas com 2+ docentes.
 *
 * A referência é sempre a de maior prioridade e, no empate, a mais recente
 * (RGN-011 / CTN-013). Uma solicitação informada explicitamente pelo ator
 * prevalece, pois a escolha deixa de ser automática.
 */
class RequisitionResolver
{
    public function forSelection(SchoolClass $schoolclass, ?User $actor = null, int|string|null $preferredId = null): Requisition
    {
        $query = $this->orderedQuery($schoolclass);

        if ($preferredId !== null) {
            $preferred = (clone $query)->whereKey($preferredId)->first();

            if (! $preferred) {
                throw ValidationException::withMessages([
                    'requisition_id' => 'A solicitação docente informada não pertence à turma.',
                ]);
            }

            return $preferred;
        }

        $requisition = $query->first();

        if (! $requisition) {
            throw ValidationException::withMessages([
                'school_class_id' => 'A turma não possui solicitação docente para vincular a monitoria.',
            ]);
        }

        return $requisition;
    }

    /**
     * Solicitação de referência da turma (maior prioridade; empate pela mais
     * recente), sem lançar exceção quando não houver solicitação.
     */
    public function referenceFor(SchoolClass $schoolclass): ?Requisition
    {
        return $this->orderedQuery($schoolclass)->first();
    }

    public function requestedNumberFor(SchoolClass $schoolclass): int
    {
        return (int) ($this->referenceFor($schoolclass)->requested_number ?? 0);
    }

    /**
     * @return Builder<Requisition>
     */
    private function orderedQuery(SchoolClass $schoolclass): Builder
    {
        return Requisition::query()
            ->whereBelongsTo($schoolclass)
            ->orderByDesc('priority')
            ->orderByDesc('id');
    }
}
