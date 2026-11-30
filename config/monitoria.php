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

$proxies = env('TRUSTED_PROXIES', '127.0.0.1,::1');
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
        'disable_rate_limit' => filter_var(env('E2E_DISABLE_RATE_LIMIT', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'replicado' => [
        'pathlog' => env('REPLICADO_PATHLOG'),
    ],

    'report' => [
        'python_cmd' => env('PYTHON_CMD', '/usr/bin/python3'),
        'external_bearer_only' => filter_var(env('REPORT_EXTERNAL_BEARER_ONLY', false), FILTER_VALIDATE_BOOLEAN),
        // Contrato versionado do relatório externo (DOS-020/DTC-009). O valor
        // acompanha o path `/v1/reports/external` e é ecoado no envelope.
        'external_version' => env('REPORT_EXTERNAL_VERSION', 'v1'),
        // Janela de depreciação (PND-008): o token em query só segue aceito
        // quando explicitamente habilitado. Em produção o padrão é fechado,
        // exigindo Authorization: Bearer. Use apenas durante a transição.
        'external_allow_query_token' => filter_var(env('REPORT_EXTERNAL_ALLOW_QUERY_TOKEN', false), FILTER_VALIDATE_BOOLEAN),
        // Cabeçalho Sunset (RFC 8594) da credencial em query. Sem data
        // configurada, o cabeçalho não é emitido.
        'external_sunset' => env('REPORT_EXTERNAL_SUNSET', ''),
    ],

    'backup' => [
        'dir' => env('BACKUP_DIR', 'storage/backups'),
        'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 14),
    ],

    /*
    |----------------------------------------------------------------------
    | Observabilidade (DEC-20)
    |----------------------------------------------------------------------
    |
    | TECH_ALERT_EMAIL recebe os alertas operacionais. Uma instalação sem
    | e-mail técnico continua registrando tudo no canal `alerts`, mas não
    | envia mensagens. Nenhum `env()` é lido fora de config/.
    |
    */
    'alerts' => [
        'email' => env('TECH_ALERT_EMAIL', ''),
        'dedupe_minutes' => (int) env('TECH_ALERT_DEDUPE_MINUTES', 15),
        'failed_jobs_window_minutes' => (int) env('TECH_ALERT_FAILED_JOBS_WINDOW', 1440),
    ],

    /*
    |----------------------------------------------------------------------
    | Disparos agendados (DTC-007)
    |----------------------------------------------------------------------
    |
    | Janela de recuperação de e-mails cuja ocorrência caiu durante uma
    | parada do scheduler. A execução é registrada por template/período em
    | `scheduled_email_dispatches`, garantindo catch-up sem duplicar.
    |
    */
    'scheduled_email' => [
        'catch_up_minutes' => (int) env('SCHEDULED_EMAIL_CATCH_UP_MINUTES', 1440),
    ],

    'health' => [
        // Host enviado pelo healthcheck interno. É aceito por TrustHosts mesmo
        // quando difere do APP_URL (probe interno pelo nome do serviço).
        'host' => (string) env('HEALTHCHECK_HOST', ''),
        'scheduler_max_age_seconds' => (int) env('HEALTH_SCHEDULER_MAX_AGE', 300),
        // Dead-man's switch externo: o heartbeat é gravado a cada minuto; 90s
        // detecta a primeira execução perdida sem falso positivo de jitter.
        'alerts_scheduler_max_age_seconds' => (int) env('ALERTS_SCHEDULER_MAX_AGE', 90),
        'queue_max_age_seconds' => (int) env('HEALTH_QUEUE_MAX_AGE', 3600),
        'failed_jobs_window_minutes' => (int) env('HEALTH_FAILED_JOBS_WINDOW', 1440),
        'probe_path' => env('HEALTH_PROBE_PATH', 'storage/framework/health-probe.txt'),
    ],

    /*
    |----------------------------------------------------------------------
    | Bulkhead por rota (DOS-006 / DTC-003)
    |----------------------------------------------------------------------
    |
    | Teto de requisições por minuto aplicado individualmente a cada rota
    | (a chave inclui o nome da rota). Impede que uma rota lenta consuma
    | todos os workers e derrube as demais. Em testes/E2E os tetos são
    | elevados para não interferir na suíte.
    |
    */
    'bulkhead' => [
        'authenticated_per_minute' => (int) env('BULKHEAD_AUTHENTICATED_PER_MINUTE', 60),
        'public_evaluation_per_minute' => (int) env('BULKHEAD_PUBLIC_EVALUATION_PER_MINUTE', 10),
        'public_frequency_per_minute' => (int) env('BULKHEAD_PUBLIC_FREQUENCY_PER_MINUTE', 20),
    ],

    /*
    |----------------------------------------------------------------------
    | Formulários (DEC-22)
    |----------------------------------------------------------------------
    |
    | Tetos de caracteres exibidos na tela e validados no servidor. A fonte
    | única evita divergência entre criação e edição.
    |
    */
    'forms' => [
        'comments_max' => 1000,
        'text_max' => 1000,
    ],
];
