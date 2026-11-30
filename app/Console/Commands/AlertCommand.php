<?php

namespace App\Console\Commands;

use App\Services\HealthCheckService;
use App\Services\TechnicalAlertService;
use Illuminate\Console\Command;

/**
 * Alerta automático de falhas e de agendador inativo (DEC-20 / DTC-007).
 *
 * Executado por agente EXTERNO ao scheduler (serviço `watchdog`, cron ou
 * systemd): um alerta dentro do próprio scheduler nunca detectaria o scheduler
 * parado. O limiar é de segundos/minutos, não de horas.
 *
 *   php artisan monitoria:alerts
 *   php artisan monitoria:alerts --dry-run
 *   php artisan monitoria:alerts --scheduler-only
 */
class AlertCommand extends Command
{
    protected $signature = 'monitoria:alerts
        {--dry-run : Apenas relata, sem registrar/enviar alertas}
        {--scheduler-only : Verifica apenas o heartbeat do scheduler (dead-man\'s switch)}';

    protected $description = 'Dispara alertas técnicos de failed_jobs e de heartbeat do scheduler';

    public function handle(HealthCheckService $health, TechnicalAlertService $alerts): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $schedulerOnly = (bool) $this->option('scheduler-only');
        $problems = 0;

        if (! $schedulerOnly) {
            $window = (int) config('monitoria.alerts.failed_jobs_window_minutes', 1440);
            $failed = $health->failedJobsSince($window);

            if ($failed > 0) {
                $problems++;
                $this->warn("failed_jobs: {$failed} falha(s) nas últimas {$window} minuto(s).");

                if (! $dryRun) {
                    $alerts->notify(
                        'Falhas definitivas na fila',
                        ['failed_jobs' => $failed, 'window_minutes' => $window],
                        'failed-jobs'
                    );
                }
            } else {
                $this->line("OK: nenhuma falha de fila nas últimas {$window} minuto(s).");
            }
        }

        $age = $health->schedulerAgeSeconds();
        $maxAge = max(1, (int) config('monitoria.health.alerts_scheduler_max_age_seconds', 90));

        if ($age === null || $age > $maxAge) {
            $problems++;
            $this->warn($age === null
                ? 'scheduler: heartbeat ausente.'
                : "scheduler: heartbeat há {$age}s (limite {$maxAge}s).");

            if (! $dryRun) {
                $alerts->reportSchedulerMissing($age);
            }
        } else {
            $this->line("OK: scheduler com heartbeat há {$age}s.");
        }

        if ($problems > 0) {
            $this->error("monitoria:alerts encontrou {$problems} problema(s).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
