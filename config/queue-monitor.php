<?php

use romanzipp\QueueMonitor\Models\Monitor;

/*
 * Monitoramento de fila (DOS-034 / DTC-015 / ETP-049).
 *
 * Dono explícito da tabela `queue_monitor`:
 * - escrita: jobs monitorados (`ProcessGetSchoolClassesFromReplicado` via
 *   `romanzipp\QueueMonitor\Traits\IsMonitored` e demais jobs enfileirados);
 * - leitura: `App\Http\Controllers\MonitorController`;
 * - retenção: `App\Console\Commands\PruneOperationalDataCommand`, que usa
 *   `retention_days` abaixo e nunca remove jobs em execução.
 *
 * A tabela é mantida (não é zumbi): tem consumidor e expurgo; ver
 * docs/TECHNICAL_DOCUMENTATION.md.
 */
return [
    // Set the table to be used for monitoring data.
    'table' => 'queue_monitor',
    'connection' => null,

    /*
     * Set the model used for monitoring.
     * If using a custom model, be sure to implement the
     *   romanzipp\QueueMonitor\Models\Contracts\MonitorContract
     * interface or extend the base model.
     */
    'model' => Monitor::class,

    // Retenção operacional (DOS-022 / DTC-011). O comando
    // `monitoria:prune-operational-data` remove monitores concluídos acima
    // deste prazo; jobs em execução nunca são removidos.
    'retention_days' => max(0, (int) env('QUEUE_MONITOR_RETENTION_DAYS', 14)),

    // Determined if the queued jobs should be monitored
    'monitor_queued_jobs' => true,

    // Specify the max character length to use for storing exception backtraces.
    'db_max_length_exception' => 4294967295,
    'db_max_length_exception_message' => 65535,

    // The optional UI settings.
    'ui' => [
        // Enable the UI
        'enabled' => false,

        // Accepts route group configuration
        'route' => [
            'prefix' => 'jobs',
            // 'middleware' => [],
        ],

        // Set the monitored jobs count to be displayed per page.
        'per_page' => 35,

        // Show custom data stored on model
        'show_custom_data' => false,

        // Allow the deletion of single monitor items.
        'allow_deletion' => true,

        // Allow retry for a single failed monitor item.
        'allow_retry' => true,

        // Allow purging all monitor entries.
        'allow_purge' => true,

        'show_metrics' => true,

        // Time frame used to calculate metrics values (in days).
        'metrics_time_frame' => 14,

        // The interval before refreshing the dashboard (in seconds).
        'refresh_interval' => null,

        // Order the queued but not started jobs first
        'order_queued_first' => false,
    ],
];
