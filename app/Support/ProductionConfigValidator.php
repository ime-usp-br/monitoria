<?php

namespace App\Support;

use RuntimeException;

/**
 * Valida, no boot, as configurações críticas de produção.
 *
 * Falhar cedo evita subir uma instância com debug exposto, chave ausente ou
 * atestados/relatório externo quebrados silenciosamente.
 */
class ProductionConfigValidator
{
    /**
     * @param  array{app_env?: string|null, app_debug: bool, app_key: string, certificate_secretaria_email: string, external_report_token: string}  $config
     */
    public static function assertValid(bool $isProduction, array $config): void
    {
        if (! $isProduction || ($config['app_env'] ?? null) !== 'production') {
            return;
        }

        $errors = [];

        if (($config['app_debug'] ?? false) === true) {
            $errors[] = 'APP_DEBUG deve ser false em produção.';
        }

        if (trim((string) ($config['app_key'] ?? '')) === '') {
            $errors[] = 'APP_KEY deve estar definida em produção.';
        }

        if (trim((string) ($config['certificate_secretaria_email'] ?? '')) === '') {
            $errors[] = 'CERTIFICATE_SECRETARIA_EMAIL deve estar definido para emissão de atestados.';
        }

        if (trim((string) ($config['external_report_token'] ?? '')) === '') {
            $errors[] = 'EXTERNAL_REPORT_TOKEN deve estar definido para o relatório externo.';
        }

        if ($errors !== []) {
            throw new RuntimeException('Configuração inválida para produção: '.implode(' ', $errors));
        }
    }
}
