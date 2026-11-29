<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class HealthCommand extends Command
{
    protected $signature = 'monitoria:health {--deep : Valida banco, fila e storage além do heartbeat} {--scheduler-only : Valida apenas o heartbeat do scheduler}';

    protected $description = 'Verifica a saúde operacional do Sistema de Monitoria';

    public function handle(): int
    {
        $failures = 0;

        if ($this->option('scheduler-only')) {
            $failures += $this->checkScheduler();
        } else {
            $failures += $this->checkDatabase();
            $failures += $this->checkStorage();
            $failures += $this->checkScheduler();

            if ($this->option('deep')) {
                $failures += $this->checkQueue();
            }
        }

        if ($failures > 0) {
            $this->error("Healthcheck com {$failures} falha(s).");

            return self::FAILURE;
        }

        $this->info('OK: sistema saudável.');

        return self::SUCCESS;
    }

    private function checkDatabase(): int
    {
        try {
            DB::select('select 1');
            $this->line('OK: banco de dados');
            return 0;
        } catch (\Throwable $exception) {
            $this->error('ERRO: banco de dados indisponível ('.$exception->getMessage().').');
            return 1;
        }
    }

    private function checkStorage(): int
    {
        $failures = 0;

        foreach ([storage_path('framework'), storage_path('app'), storage_path('logs')] as $path) {
            if (is_dir($path) && is_writable($path)) {
                $this->line('OK: storage '.str_replace(base_path().'/', '', $path));
                continue;
            }

            $this->error('ERRO: storage não gravável: '.$path);
            $failures++;
        }

        return $failures;
    }

    private function checkQueue(): int
    {
        try {
            $size = Queue::size();
            $this->line("OK: fila ({$size} job(s) pendente(s))");
            return 0;
        } catch (\Throwable $exception) {
            $this->error('ERRO: fila indisponível ('.$exception->getMessage().').');
            return 1;
        }
    }

    private function checkScheduler(): int
    {
        $path = storage_path('framework/scheduler.last-run');

        if (! is_file($path)) {
            $this->error('ERRO: heartbeat do scheduler ausente ('.$path.').');
            return 1;
        }

        $age = time() - (int) filemtime($path);

        if ($age > 300) {
            $this->error("ERRO: scheduler sem execução há {$age}s (máximo 300s).");
            return 1;
        }

        $this->line("OK: scheduler ativo (último heartbeat há {$age}s)");
        return 0;
    }
}
