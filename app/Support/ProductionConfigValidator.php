<?php

namespace App\Support;

use RuntimeException;

/**
 * Valida, no boot, as configurações críticas de produção.
 *
 * Falhar cedo evita subir uma instância com debug exposto, autenticação
 * enfraquecida, URL sem TLS, proxy aberto, e-mail sem cifra, banco sem TLS
 * ou atestados/relatório externo quebrados silenciosamente.
 */
class ProductionConfigValidator
{
    /**
     * @param  array<string, mixed>  $config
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

        $appUrl = trim((string) ($config['app_url'] ?? ''));

        if ($appUrl === '' || preg_match('#^https://#i', $appUrl) !== 1) {
            $errors[] = 'APP_URL deve usar HTTPS em produção.';
        }

        if (($config['force_https'] ?? false) !== true) {
            $errors[] = 'FORCE_HTTPS deve ser true em produção.';
        }

        if (! self::isDisabledFlag($config['senhaunica_dev'] ?? null)) {
            $errors[] = 'SENHAUNICA_DEV deve estar desabilitado ("no") em produção.';
        }

        if (($config['senhaunica_debug'] ?? false) === true) {
            $errors[] = 'SENHAUNICA_DEBUG deve ser false em produção.';
        }

        if (($config['senhaunica_disable_loginas'] ?? false) !== true) {
            $errors[] = 'SENHAUNICA_DISABLE_LOGINAS deve ser true em produção.';
        }

        $proxies = array_values(array_filter(array_map(
            'trim',
            (array) ($config['trusted_proxies'] ?? [])
        )));

        if ($proxies === []) {
            $errors[] = 'TRUSTED_PROXIES deve listar o proxy reverso em produção.';
        } elseif (array_intersect($proxies, ['*', '0.0.0.0/0', '::/0']) !== []) {
            $errors[] = 'TRUSTED_PROXIES não pode aceitar qualquer origem em produção.';
        }

        $mailEncryption = strtolower(trim((string) ($config['mail_encryption'] ?? '')));

        if (! in_array($mailEncryption, ['tls', 'ssl'], true)) {
            $errors[] = 'MAIL_ENCRYPTION deve ser tls ou ssl em produção.';
        }

        $dbDriver = strtolower(trim((string) ($config['db_driver'] ?? '')));

        if (in_array($dbDriver, ['mysql', 'mariadb'], true)) {
            if (! self::mysqlHasTlsCa((array) ($config['db_options'] ?? []))) {
                $errors[] = 'Banco MySQL/MariaDB exige MYSQL_ATTR_SSL_CA (TLS) em produção.';
            }
        } elseif ($dbDriver === 'pgsql') {
            $sslMode = strtolower(trim((string) ($config['db_sslmode'] ?? '')));

            if (! in_array($sslMode, ['require', 'verify-ca', 'verify-full'], true)) {
                $errors[] = 'Banco PostgreSQL exige sslmode require/verify-ca/verify-full em produção.';
            }
        }

        if ($errors !== []) {
            throw new RuntimeException('Configuração inválida para produção: '.implode(' ', $errors));
        }
    }

    /**
     * Trata os valores que desligam o modo de desenvolvimento do SenhaÚnica.
     */
    private static function isDisabledFlag(mixed $value): bool
    {
        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['', 'no', 'false', '0', 'off'], true);
    }

    /**
     * @param  array<int|string, mixed>  $options
     */
    private static function mysqlHasTlsCa(array $options): bool
    {
        // PDO::MYSQL_ATTR_SSL_CA (1009) só existe quando pdo_mysql está
        // carregado; o fallback numérico mantém a checagem determinística em
        // processos que só leem a configuração.
        $keys = [1009];

        if (defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $keys[] = (int) constant('PDO::MYSQL_ATTR_SSL_CA');
        }

        foreach (array_unique($keys) as $key) {
            if (array_key_exists($key, $options) && trim((string) $options[$key]) !== '') {
                return true;
            }
        }

        return false;
    }
}
