<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Instructor;
use App\Models\SchoolClass;
use App\Models\User;

/**
 * Comparação de escopo de departamento por chave primária inteira.
 *
 * Comparar instâncias Eloquent com `==` depende de atributos internos e pode
 * produzir falsos positivos/negativos; todas as regras de autorização por
 * departamento usam exclusivamente o `department_id`.
 */
class DepartmentScope
{
    /**
     * Papéis com leitura global explícita (INV-003/RGN-012). Membro de
     * Comissão só é global quando acumula um destes papéis.
     */
    public const GLOBAL_READ_ROLES = [
        'Administrador',
        'Secretaria',
        'Presidente de Comissão',
        'Vice Presidente de Comissão',
    ];

    /**
     * Papéis que enxergam conteúdo sensível (texto livre, `motdes` e bolsas)
     * independentemente do vínculo com a turma. Presidência participa das
     * decisões da Comissão; Membro e Vice só veem quando são o docente
     * responsável pela turma (need-to-know).
     */
    public const SENSITIVE_GLOBAL_ROLES = [
        'Administrador',
        'Secretaria',
        'Presidente de Comissão',
    ];

    public static function sameDepartment(?Department $a, ?Department $b): bool
    {
        if (! $a || ! $b) {
            return false;
        }

        return (int) $a->getKey() === (int) $b->getKey();
    }

    public static function sameDepartmentId(int|string|null $a, int|string|null $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        return (int) $a === (int) $b;
    }

    public static function instructorDepartment(User $user): ?Department
    {
        return Instructor::where('codpes', $user->codpes)->first()?->department;
    }

    public static function userBelongsToDepartment(User $user, ?int $departmentId): bool
    {
        return self::sameDepartmentId(self::instructorDepartment($user)?->getKey(), $departmentId);
    }

    public static function isGlobalReader(User $user): bool
    {
        return $user->hasAnyRole(self::GLOBAL_READ_ROLES);
    }

    /**
     * Membro de Comissão sem papel global é o único perfil cuja leitura é
     * obrigatoriamente limitada ao próprio departamento (INV-003/RGN-012).
     */
    public static function restrictsToDepartment(User $user): bool
    {
        return $user->hasRole('Membro Comissão') && ! self::isGlobalReader($user);
    }

    public static function departmentIdFor(User $user): ?int
    {
        $departmentId = self::instructorDepartment($user)?->getKey();

        return $departmentId !== null ? (int) $departmentId : null;
    }

    /**
     * Decisão de leitura por departamento reutilizada por policies e
     * controllers. Um Membro sem cadastro de `Instructor` não tem
     * departamento e, portanto, não lê nada — sem provocar erro.
     */
    public static function allowsRead(User $user, ?int $departmentId): bool
    {
        if (self::isGlobalReader($user)) {
            return true;
        }

        if (! self::restrictsToDepartment($user)) {
            return false;
        }

        return self::sameDepartmentId(self::departmentIdFor($user), $departmentId);
    }

    public static function canViewSensitive(User $user, ?SchoolClass $schoolClass): bool
    {
        if (! $schoolClass) {
            return false;
        }

        if ($user->hasAnyRole(self::SENSITIVE_GLOBAL_ROLES)) {
            return true;
        }

        return $schoolClass->isInstructor($user->codpes);
    }
}
