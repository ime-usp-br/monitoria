<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Verificações reais de saúde (DEC-20).
 *
 * Não substitui o `/up` (probe leve do container): confirma banco, fila,
 * armazenamento, heartbeat do scheduler e falhas recentes da fila.
 */
class HealthCheckService
{
    /**
     * @return array<int, array{name: string, ok: bool, message: string}>
     */
    public function run(bool $schedulerOnly = false): array
    {
        if ($schedulerOnly) {
            return [$this->checkScheduler()];
        }

        return [
            $this->checkDatabase(),
            $this->checkQueue(),
            $this->checkStorage(),
            $this->checkScheduler(),
            $this->checkFailedJobs(),
        ];
    }

    /**
     * Prontidão (readiness): apenas dependências que impedem atender tráfego.
     *
     * `/up` é liveness e não prova prontidão; esta é a verificação usada pelo
     * healthcheck do container `app` e pelo endpoint `/ready`.
     *
     * @return array<int, array{name: string, ok: bool, message: string}>
     */
    public function readiness(): array
    {
        return [
            $this->checkDatabase(),
            $this->checkQueue(),
        ];
    }

    public function isReady(): bool
    {
        foreach ($this->readiness() as $check) {
            if (! $check['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    public function checkDatabase(): array
    {
        try {
            DB::select('select 1');

            return $this->result('banco de dados', true, 'consulta SELECT 1 respondeu');
        } catch (Throwable $exception) {
            return $this->result('banco de dados', false, 'indisponível: '.$exception->getMessage());
        }
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    public function checkQueue(): array
    {
        try {
            $driver = (string) config('queue.connections.'.config('queue.default').'.driver');

            if ($driver === 'database' && Schema::hasTable('jobs')) {
                $pending = (int) DB::table('jobs')->count();
                $oldest = DB::table('jobs')->min('created_at');
                $oldestAt = $oldest === null
                    ? now()->timestamp
                    : (is_numeric($oldest) ? (int) $oldest : Carbon::parse($oldest)->timestamp);
                $age = max(0, now()->timestamp - $oldestAt);
                $maxAge = (int) config('monitoria.health.queue_max_age_seconds', 3600);

                if ($pending > 0 && $age > $maxAge) {
                    return $this->result(
                        'fila',
                        false,
                        "{$pending} job(s) pendente(s); o mais antigo aguarda há {$age}s (limite {$maxAge}s)"
                    );
                }

                return $this->result('fila', true, "{$pending} job(s) pendente(s); mais antigo há {$age}s");
            }

            return $this->result('fila', true, 'driver '.$driver.' com '.Queue::size().' job(s) pendente(s)');
        } catch (Throwable $exception) {
            return $this->result('fila', false, 'indisponível: '.$exception->getMessage());
        }
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    public function checkStorage(): array
    {
        $probe = (string) config('monitoria.health.probe_path', 'storage/framework/health-probe.txt');

        if (! str_starts_with($probe, '/')) {
            $probe = base_path($probe);
        }

        $directory = dirname($probe);

        try {
            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                return $this->result('storage', false, 'diretório não criável: '.$directory);
            }

            if (! is_writable($directory)) {
                return $this->result('storage', false, 'diretório não gravável: '.$directory);
            }

            $token = bin2hex(random_bytes(8));

            if (@file_put_contents($probe, $token) === false) {
                return $this->result('storage', false, 'falha ao escrever em '.$probe);
            }

            $read = @file_get_contents($probe);
            @unlink($probe);

            if ($read !== $token) {
                return $this->result('storage', false, 'leitura divergente em '.$probe);
            }

            return $this->result('storage', true, 'escrita/leitura em '.$directory);
        } catch (Throwable $exception) {
            @unlink($probe);

            return $this->result('storage', false, 'indisponível: '.$exception->getMessage());
        }
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    public function checkScheduler(): array
    {
        $age = $this->schedulerAgeSeconds();
        $maxAge = (int) config('monitoria.health.scheduler_max_age_seconds', 300);

        if ($age === null) {
            return $this->result('scheduler', false, 'heartbeat ausente ('.self::heartbeatPath().')');
        }

        if ($age > $maxAge) {
            return $this->result('scheduler', false, "sem heartbeat há {$age}s (limite {$maxAge}s)");
        }

        return $this->result('scheduler', true, "heartbeat há {$age}s");
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    public function checkFailedJobs(): array
    {
        try {
            if (! Schema::hasTable('failed_jobs')) {
                return $this->result('failed_jobs', true, 'tabela ausente; nenhuma falha registrada');
            }

            $window = (int) config('monitoria.health.failed_jobs_window_minutes', 1440);
            $count = $this->failedJobsSince($window);

            if ($count > 0) {
                return $this->result('failed_jobs', false, "{$count} falha(s) nas últimas {$window} minuto(s)");
            }

            return $this->result('failed_jobs', true, "nenhuma falha nas últimas {$window} minuto(s)");
        } catch (Throwable $exception) {
            return $this->result('failed_jobs', false, 'indisponível: '.$exception->getMessage());
        }
    }

    public function failedJobsSince(int $minutes): int
    {
        if (! Schema::hasTable('failed_jobs')) {
            return 0;
        }

        return (int) DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subMinutes(max(1, $minutes)))
            ->count();
    }

    public function schedulerAgeSeconds(): ?int
    {
        $path = self::heartbeatPath();

        if (! is_file($path)) {
            return null;
        }

        $modified = filemtime($path);

        return $modified === false ? null : max(0, time() - $modified);
    }

    public static function heartbeatPath(): string
    {
        return storage_path('framework/scheduler.last-run');
    }

    /**
     * @return array{name: string, ok: bool, message: string}
     */
    private function result(string $name, bool $ok, string $message): array
    {
        return ['name' => $name, 'ok' => $ok, 'message' => $message];
    }
}
