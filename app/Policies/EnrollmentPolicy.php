<?php

namespace App\Policies;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class EnrollmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('visualizar todos inscritos');
    }

    public function view(User $user, Enrollment $enrollment): bool
    {
        return $this->owns($user, $enrollment)
            || $user->hasPermissionTo('visualizar todos inscritos');
    }

    public function create(User $user): bool
    {
        return $user->hasRole('Aluno');
    }

    public function update(User $user, Enrollment $enrollment): bool
    {
        if ($user->hasAnyRole(['Secretaria', 'Administrador'])) {
            return $user->hasPermissionTo('editar inscrição');
        }

        if (! $user->hasRole('Aluno')
            || ! $user->hasPermissionTo('editar inscrição')
            || ! $this->owns($user, $enrollment)) {
            return false;
        }

        // Aluno só altera a inscrição antes de a monitoria entrar em vigor
        // (Aguardando Confirmação/Ativo). Depois disso, só Secretaria/Admin.
        $selection = $enrollment->selection;

        return ! $selection || ! in_array($selection->status_enum, [
            SelectionStatus::AguardandoConfirmacao,
            SelectionStatus::Ativo,
            SelectionStatus::Concluido,
        ], true);
    }

    public function delete(User $user, Enrollment $enrollment): bool
    {
        return $user->hasRole('Aluno')
            && $user->hasPermissionTo('deletar inscrição')
            && $this->owns($user, $enrollment);
    }

    private function owns(User $user, Enrollment $enrollment): bool
    {
        return (string) $user->codpes === (string) $enrollment->student->codpes;
    }
}
