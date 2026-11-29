<?php

namespace App\Console\Commands;

use App\Services\HealthCheckService;
use Illuminate\Console\Command;

class HealthCommand extends Command
{
    protected $signature = 'monitoria:health
        {--deep : Mantido por compatibilidade; o comando padrão já executa todas as checagens}
        {--scheduler-only : Valida apenas o heartbeat do scheduler (usado pelo container)}';

    protected $description = 'Verifica a saúde operacional do Sistema de Monitoria';

    public function handle(HealthCheckService $health): int
    {
        $schedulerOnly = (bool) $this->option('scheduler-only');
        $checks = $health->run($schedulerOnly);
        $failures = 0;

        foreach ($checks as $check) {
            $prefix = $check['ok'] ? 'OK' : 'ERRO';

            if ($check['ok']) {
                $this->line("{$prefix}: {$check['name']} — {$check['message']}");
                continue;
            }

            $this->error("{$prefix}: {$check['name']} — {$check['message']}");
            $failures++;
        }

        if ($failures > 0) {
            $this->error("Healthcheck com {$failures} falha(s).");

            return self::FAILURE;
        }

        $this->info('OK: sistema saudável.');

        return self::SUCCESS;
    }
}
