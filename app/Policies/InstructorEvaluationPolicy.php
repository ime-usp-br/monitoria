<?php

namespace App\Policies;

use App\Models\InstructorEvaluation;
use App\Models\User;
use App\Services\DepartmentScope;
use Illuminate\Auth\Access\HandlesAuthorization;

class InstructorEvaluationPolicy
{
    use HandlesAuthorization;

    public function view(User $user, InstructorEvaluation $instructorEvaluation): bool
    {
        if ($this->owns($user, $instructorEvaluation)) {
            return true;
        }

        if (! $user->hasPermissionTo('Visualizar avaliações dos docentes')) {
            return false;
        }

        return DepartmentScope::allowsRead($user, $instructorEvaluation->schoolclass?->department_id);
    }

    public function update(User $user, InstructorEvaluation $instructorEvaluation): bool
    {
        if ($this->owns($user, $instructorEvaluation)) {
            return true;
        }

        // A Secretaria pode corrigir avaliações após o prazo, com
        // justificativa e auditoria (RGN-009).
        return $user->hasRole(['Secretaria', 'Administrador']);
    }

    private function owns(User $user, InstructorEvaluation $instructorEvaluation): bool
    {
        return (string) $user->codpes === (string) $instructorEvaluation->instructor->codpes;
    }
}
