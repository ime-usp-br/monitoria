<?php

namespace App\Policies;

use App\Models\SelfEvaluation;
use App\Models\User;
use App\Services\DepartmentScope;
use Illuminate\Auth\Access\HandlesAuthorization;

class SelfEvaluationPolicy
{
    use HandlesAuthorization;

    public function view(User $user, SelfEvaluation $selfEvaluation): bool
    {
        if ($this->owns($user, $selfEvaluation)) {
            return true;
        }

        if (! $user->hasPermissionTo('Visualizar auto avaliações')) {
            return false;
        }

        return DepartmentScope::allowsRead($user, $selfEvaluation->schoolclass?->department_id);
    }

    public function update(User $user, SelfEvaluation $selfEvaluation): bool
    {
        if ($this->owns($user, $selfEvaluation)) {
            return true;
        }

        // A Secretaria pode corrigir avaliações após o prazo, com
        // justificativa e auditoria (RGN-009).
        return $user->hasRole(['Secretaria', 'Administrador']);
    }

    private function owns(User $user, SelfEvaluation $selfEvaluation): bool
    {
        return (string) $user->codpes === (string) $selfEvaluation->student->codpes;
    }
}
