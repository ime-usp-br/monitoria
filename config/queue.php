<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue API supports an assortment of back-ends via a single
    | API, giving you convenient access to each back-end using the same
    | syntax for every one. Here you may define a default connection.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'sync'),

    /*
    |--------------------------------------------------------------------------
    | Filas segregadas por domínio (DTC-005 / INV-006)
    |--------------------------------------------------------------------------
    |
    | Cada domínio tem fila própria e worker dedicado: `mail` (outbox e envio
    | real), `import` (importação de turmas do Replicado) e `reports` (PDFs de
    | relatório e atestado). Assim uma importação longa não consome os workers
    | de e-mail. `default` permanece como dreno de compatibilidade.
    |
    */

    'queues' => [
        'mail' => env('QUEUE_MAIL', 'mail'),
        'import' => env('QUEUE_IMPORT', 'import'),
        'reports' => env('QUEUE_REPORTS', 'reports'),
        'default' => env('QUEUE_DEFAULT', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Limites de lote (DTC-006)
    |--------------------------------------------------------------------------
    |
    | `chunk_size` define o bloco de leitura (streaming) e
    | `max_per_dispatch` o teto explícito de destinatários efetivamente
    | enfileirados por disparo em massa (após deduplicação), não de registros
    | de entrada. Um mesmo registro pode expandir para vários destinatários
    | (docentes + seleções), e todos consomem o mesmo teto (DTC-006/FIS-003).
    |
    */

    'batch' => [
        'chunk_size' => max(1, (int) env('QUEUE_BATCH_CHUNK', 100)),
        'max_per_dispatch' => max(1, (int) env('QUEUE_MAX_BATCH', 500)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection information for each server that
    | is used by your application. A default configuration has been added
    | for each back-end shipped with Laravel. You are free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            // Deve ser estritamente maior que o --timeout do worker
            // (docker/entrypoint.sh). Worker em 3600s, retry_after em 3900s
            // evita que um job longo seja reenfileirado enquanto ainda roda.
            'retry_after' => (int) env('QUEUE_RETRY_AFTER', 3900),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => 'localhost',
            'queue' => 'default',
            'retry_after' => 90,
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => 90,
            'block_for' => null,
            'after_commit' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control which database and table are used to store the jobs that
    | have failed. You may change them to any database / table you wish.
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],

];
