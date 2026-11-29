<?php

namespace App\Policies;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\DepartmentScope;
use Illuminate\Auth\Access\HandlesAuthorization;

class SchoolClassPolicy
{
    use HandlesAuthorization;

    public function update(User $user, SchoolClass $schoolClass): bool
    {
        if ($user->hasAnyRole(['Administrador', 'Secretaria'])) {
            return true;
        }

        if (! $user->hasPermissionTo('editar turma') || ! $schoolClass->isInstructor($user->codpes)) {
            return false;
        }

        // Docente só edita turma do próprio departamento; instrutores nunca
        // são alterados por Docente (regra aplicada também no controller).
        return DepartmentScope::userBelongsToDepartment($user, $schoolClass->department_id);
    }

    public function viewEnrollments(User $user, SchoolClass $schoolClass): bool
    {
        return $user->hasPermissionTo('visualizar todos inscritos')
            || $schoolClass->isInstructor($user->codpes);
    }
}
