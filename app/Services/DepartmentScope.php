<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Instructor;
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
}
