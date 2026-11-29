<?php

/*
|--------------------------------------------------------------------------
| Configuração da aplicação
|--------------------------------------------------------------------------
|
| Fonte única das variáveis de runtime da aplicação. Fora deste diretório,
| nenhum código deve chamar env(): tudo passa por config() para funcionar
| corretamente com config:cache.
|
*/

$proxies = env('TRUSTED_PROXIES', '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16');
$administrators = env('LOG_AS_ADMINISTRATOR', '');

return [
    // APP_ENV bruto: permite falhar cedo apenas quando o ambiente foi declarado
    // explicitamente como produção (o build da imagem roda sem APP_ENV).
    'app_env' => env('APP_ENV'),

    'unidade' => env('UNIDADE'),

    'is_supervisor' => filter_var(env('IS_SUPERVISOR_CONFIG', false), FILTER_VALIDATE_BOOLEAN),

    'force_https' => filter_var(env('FORCE_HTTPS', false), FILTER_VALIDATE_BOOLEAN),

    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) $proxies)
    ))),

    'log_as_administrator' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) $administrators)
    ))),

    'e2e' => [
        'mode' => filter_var(env('E2E_MODE', false), FILTER_VALIDATE_BOOLEAN),
        'replicado_fake' => filter_var(env('E2E_REPLICADO_FAKE', false), FILTER_VALIDATE_BOOLEAN),
        'frozen_now' => env('E2E_FROZEN_NOW'),
        'replicado_fixture' => env('E2E_REPLICADO_FIXTURE', '/e2e-artifacts/replicado.json'),
    ],

    'replicado' => [
        'pathlog' => env('REPLICADO_PATHLOG'),
    ],

    'report' => [
        'python_cmd' => env('PYTHON_CMD', '/usr/bin/python3'),
        'external_bearer_only' => filter_var(env('REPORT_EXTERNAL_BEARER_ONLY', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'backup' => [
        'dir' => env('BACKUP_DIR', 'storage/backups'),
        'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 14),
    ],
];
