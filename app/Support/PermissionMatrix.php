<?php

namespace App\Support;

/**
 * Fachada tipada sobre config/permissions.php.
 *
 * O seeder, os gates e os testes consultam esta classe para que papéis,
 * permissões e escopos tenham uma única fonte de verdade (DEC-11).
 */
class PermissionMatrix
{
    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return (array) config('permissions', []);
    }

    /**
     * @return array<int, string>
     */
    public static function allPermissions(): array
    {
        return array_values(array_unique((array) (self::config()['permissions'] ?? [])));
    }

    public static function hasPermission(string $role, string $permission): bool
    {
        return in_array($permission, self::permissionsFor($role), true);
    }

    /**
     * @return array<int, string>
     */
    public static function permissionsFor(string $role): array
    {
        $definition = self::config()['roles'][$role] ?? null;

        if (! is_array($definition)) {
            return [];
        }

        if (($definition['all'] ?? false) === true) {
            return self::allPermissions();
        }

        return array_values(array_unique((array) ($definition['permissions'] ?? [])));
    }

    public static function scopeFor(string $role, string $permission): ?string
    {
        if (! self::hasPermission($role, $permission)) {
            return null;
        }

        $definition = self::config()['roles'][$role] ?? [];
        $scope = $definition['scopes'][$permission] ?? 'global';

        return in_array($scope, self::scopes(), true) ? $scope : 'global';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function roles(): array
    {
        return (array) (self::config()['roles'] ?? []);
    }

    /**
     * @return array<int, string>
     */
    public static function roleNames(): array
    {
        return array_keys(self::roles());
    }

    /**
     * @return array<int, string>
     */
    public static function scopes(): array
    {
        return (array) (self::config()['scopes'] ?? []);
    }
}
