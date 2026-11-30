<?php

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;

// Produção nunca opera em `debug` (DTC-016/SEG-014): o piso é `warning`,
// mesmo que LOG_LEVEL seja definido incorretamente no ambiente. Em dev/test
// o valor explícito de LOG_LEVEL prevalece.
$appEnv = strtolower((string) env('APP_ENV', 'production'));
$isProduction = in_array($appEnv, ['production', 'prod'], true);
$logLevel = $isProduction ? 'warning' : env('LOG_LEVEL', 'debug');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog",
    |                    "custom", "stack"
    |
    */

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => ['daily', 'sentry'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => $logLevel,
            'formatter' => \App\Logging\JsonFormatter::class,
        ],

        'sentry' => [
            'driver' => 'sentry',
            'level' => env('SENTRY_LOG_LEVEL', 'error'),
        ],

        // Rotação temporal de 30 a 90 dias (DEC-20). O deploy usa `stderr`
        // (capturado pelo Docker); `daily` é o padrão da aplicação em disco.
        // O piso de 1 dia impede retenção indefinida por configuração inválida
        // (DTC-011). O `replicado.log` não usa este canal: é rotacionado pelo
        // comando `monitoria:prune-operational-data`.
        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => $logLevel,
            'days' => max(1, (int) env('LOG_DAILY_DAYS', 60)),
            'formatter' => \App\Logging\JsonFormatter::class,
        ],

        // Alertas operacionais (nunca dados pessoais). Alimenta o e-mail
        // técnico e serve de trilha quando o SMTP também está indisponível.
        'alerts' => [
            'driver' => 'daily',
            'path' => storage_path('logs/alerts.log'),
            'level' => 'warning',
            'days' => max(1, (int) env('LOG_DAILY_DAYS', 60)),
            'formatter' => \App\Logging\JsonFormatter::class,
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => $isProduction ? 'critical' : env('LOG_LEVEL', 'critical'),
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => $logLevel,
            'handler' => SyslogUdpHandler::class,
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
            ],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => $logLevel,
            'handler' => StreamHandler::class,
            'formatter' => env('LOG_STDERR_FORMATTER') ?: \App\Logging\JsonFormatter::class,
            'with' => [
                'stream' => 'php://stderr',
            ],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => $logLevel,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => $logLevel,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],
    ],

];
