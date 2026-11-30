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

    public function viewElectedTutors(User $user, SchoolClass $schoolClass): bool
    {
        if (! $user->hasPermissionTo('registrar frequencia')) {
            return false;
        }

        if ($user->hasAnyRole(['Administrador', 'Secretaria'])) {
            return true;
        }

        // Docentes veem os monitores eleitos apenas das próprias turmas.
        return $schoolClass->isInstructor($user->codpes);
    }

    public function viewEnrollments(User $user, SchoolClass $schoolClass): bool
    {
        if ($schoolClass->isInstructor($user->codpes)) {
            return true;
        }

        if (! $user->hasPermissionTo('visualizar todos inscritos')) {
            return false;
        }

        if (DepartmentScope::isGlobalReader($user)) {
            return true;
        }

        // Membro de Comissão lê apenas inscrições do próprio departamento
        // (INV-003/RGN-012). Sem Instructor vinculado, nega sem erro.
        return DepartmentScope::allowsRead($user, $schoolClass->department_id);
    }
}
