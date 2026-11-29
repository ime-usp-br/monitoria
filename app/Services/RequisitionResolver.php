<?php

namespace App\Services;

use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Resolve explicitamente a solicitação docente de uma turma, sem assumir
 * `SchoolClass::requisition` (hasOne) em turmas com 2+ docentes (DEC-04).
 */
class RequisitionResolver
{
    public function forSelection(SchoolClass $schoolclass, ?User $actor = null, int|string|null $preferredId = null): Requisition
    {
        $query = Requisition::whereBelongsTo($schoolclass);

        if ($preferredId !== null) {
            $preferred = (clone $query)->whereKey($preferredId)->first();

            if (! $preferred) {
                throw ValidationException::withMessages([
                    'requisition_id' => 'A solicitação docente informada não pertence à turma.',
                ]);
            }

            return $preferred;
        }

        if ($actor !== null) {
            $instructor = Instructor::where('codpes', $actor->codpes)->first();

            if ($instructor) {
                $own = (clone $query)->where('instructor_id', $instructor->id)
                    ->orderByDesc('priority')
                    ->orderByDesc('id')
                    ->first();

                if ($own) {
                    return $own;
                }
            }
        }

        $requisition = $query->orderByDesc('priority')->orderByDesc('id')->first();

        if (! $requisition) {
            throw ValidationException::withMessages([
                'school_class_id' => 'A turma não possui solicitação docente para vincular a monitoria.',
            ]);
        }

        return $requisition;
    }
}
