<?php

namespace App\Support;

/**
 * Perfil de estado compartilhado da implantação (DOS-006 / DTC-003).
 *
 * A stack nasce como single-server documentado. Quando `REPLICA_COUNT>=2`,
 * sessão, cache e locks passam a exigir armazenamento compartilhado (Redis) e
 * os arquivos passam a exigir disco compartilhado (S3 ou NFS). As funções são
 * puras para que o perfil possa ser verificado em teste sem subir a stack.
 */
final class DeploymentProfile
{
    public static function replicaCount(mixed $value): int
    {
        return max(1, (int) $value);
    }

    public static function isScaled(mixed $replicas): bool
    {
        return self::replicaCount($replicas) >= 2;
    }

    public static function sessionDriver(mixed $replicas): string
    {
        return self::isScaled($replicas) ? 'redis' : 'file';
    }

    /**
     * O cache também hospeda os locks (`Cache::lock` e `onOneServer`).
     */
    public static function cacheDriver(mixed $replicas): string
    {
        return self::isScaled($replicas) ? 'redis' : 'file';
    }

    public static function filesystemDriver(mixed $replicas): string
    {
        return self::isScaled($replicas) ? 's3' : 'local';
    }

    /**
     * Respeita sobrescrita explícita (não vazia) e recorre ao perfil quando a
     * variável foi omitida ou publicada vazia pelo Compose/Portainer.
     */
    public static function resolve(?string $explicit, string $profileDefault): string
    {
        $explicit = trim((string) $explicit);

        return $explicit !== '' ? $explicit : $profileDefault;
    }
}
