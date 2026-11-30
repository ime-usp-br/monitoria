<?php

namespace App\Console\Commands;

use App\Models\MailOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use romanzipp\QueueMonitor\Enums\MonitorStatus;

/**
 * Poda operacional por idade (DOS-022 / DTC-011).
 *
 * Remove dados de fila/monitoramento que crescem sem limite (`queue_monitor`,
 * `mail_outbox` terminal e `failed_jobs`) e aplica lifecycle aos artefatos
 * regeneráveis (PDFs de relatório, gráficos) e ao log do Replicado. A retenção
 * legal de PII continua sob responsabilidade de `monitoria:purge-personal-data`
 * (ETP-021); aqui o prazo de `mail_outbox` nunca excede o definido em
 * `config/privacy.php`.
 */
class PruneOperationalDataCommand extends Command
{
    protected $signature = 'monitoria:prune-operational-data
        {--dry-run : Relata o que seria removido sem alterar dados}
        {--days= : Sobrescreve os prazos operacionais em dias}';

    protected $description = 'Poda dados operacionais e artefatos regeneráveis por idade';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $override = $this->numericOption($this->option('days'));
        $retention = (array) config('monitoria.operational_retention', []);

        $counts = [
            'queue_monitor' => $this->pruneQueueMonitor(
                $override ?? max(0, (int) config('queue-monitor.retention_days', 14)),
                $dryRun
            ),
            'mail_outbox' => $this->pruneMailOutbox(
                $override ?? $this->days($retention, 'mail_outbox_days', 365),
                $dryRun
            ),
            'failed_jobs' => $this->pruneFailedJobs(
                $override ?? $this->days($retention, 'failed_jobs_days', 30),
                $dryRun
            ),
            'report_pdfs' => $this->pruneReportArtifacts($override, $retention, $dryRun),
            'certificate_pdfs' => $this->pruneDirectory(
                (string) ($retention['certificate_artifacts_path'] ?? storage_path('app/reports/certificates')),
                $override ?? $this->days($retention, 'certificate_artifacts_days', 1825),
                $dryRun
            ),
            'graphs' => $this->pruneDirectory(
                (string) ($retention['graphs_path'] ?? storage_path('app/graphs')),
                $override ?? $this->days($retention, 'graphs_days', 30),
                $dryRun
            ),
            'replicado_log' => $this->rotateReplicadoLog(
                $override ?? $this->days($retention, 'replicado_log_days', 14),
                $this->days($retention, 'replicado_log_max_mb', 50),
                $dryRun
            ),
        ];

        foreach ($counts as $target => $count) {
            $this->line(sprintf('%s: %d item(ns) %s.', $target, $count, $dryRun ? 'seriam podados' : 'podados'));
        }

        if ($dryRun) {
            $this->warn('Dry-run: nenhuma alteração foi aplicada.');
        }

        $this->info('Poda operacional concluída.');

        return self::SUCCESS;
    }

    private function pruneQueueMonitor(int $days, bool $dryRun): int
    {
        $table = (string) config('queue-monitor.table', 'queue_monitor');

        if (! Schema::hasTable($table)) {
            return 0;
        }

        $cutoff = now()->subDays(max(0, $days));

        $query = DB::table($table)
            ->whereIn('status', [MonitorStatus::SUCCEEDED, MonitorStatus::FAILED, MonitorStatus::STALE])
            ->where(function ($query) use ($cutoff) {
                $query->where('started_at', '<', $cutoff)
                    ->orWhere(function ($query) use ($cutoff) {
                        $query->whereNull('started_at')->where('queued_at', '<', $cutoff);
                    });
            });

        return $this->deleteByChunks($query, $table, $dryRun);
    }

    private function pruneMailOutbox(int $days, bool $dryRun): int
    {
        if (! Schema::hasTable('mail_outbox')) {
            return 0;
        }

        $privacyDays = max(1, (int) config('privacy.retention.mail_outbox.days', 365));
        $days = min(max(0, $days), $privacyDays);
        $cutoff = now()->subDays($days);

        $query = DB::table('mail_outbox')
            ->whereIn('status', [MailOutbox::STATUS_SENT, MailOutbox::STATUS_FAILED])
            ->where('created_at', '<', $cutoff);

        return $this->deleteByChunks($query, 'mail_outbox', $dryRun);
    }

    private function pruneFailedJobs(int $days, bool $dryRun): int
    {
        if (! Schema::hasTable('failed_jobs')) {
            return 0;
        }

        $query = DB::table('failed_jobs')
            ->where('failed_at', '<', now()->subDays(max(0, $days)));

        return $this->deleteByChunks($query, 'failed_jobs', $dryRun);
    }

    /**
     * PDFs de relatório são regeneráveis e seguem o TTL curto; os atestados em
     * `reports/certificates` são documentos oficiais e usam a retenção
     * documental própria, por isso a poda da raiz não é recursiva.
     */
    private function pruneReportArtifacts(?int $override, array $retention, bool $dryRun): int
    {
        $root = (string) ($retention['report_artifacts_path'] ?? storage_path('app/reports'));
        $days = $override ?? $this->days($retention, 'report_artifacts_days', 90);

        $count = $this->pruneDirectory($root, $days, $dryRun, false);
        $count += $this->pruneDirectory($root.'/generations', $days, $dryRun);

        return $count;
    }

    private function pruneDirectory(string $path, int $days, bool $dryRun, bool $recursive = true): int
    {
        if (! File::isDirectory($path)) {
            return 0;
        }

        $cutoff = now()->subDays(max(0, $days))->getTimestamp();
        $files = $recursive ? File::allFiles($path) : File::files($path);
        $count = 0;

        foreach ($files as $file) {
            if ($file->getMTime() >= $cutoff) {
                continue;
            }

            $count++;

            if (! $dryRun) {
                File::delete($file->getPathname());
            }
        }

        if (! $dryRun && $recursive) {
            $this->pruneEmptyDirectories($path);
        }

        return $count;
    }

    private function pruneEmptyDirectories(string $path): void
    {
        $directories = File::allDirectories($path);
        usort($directories, fn (string $left, string $right) => strlen($right) <=> strlen($left));

        foreach ($directories as $directory) {
            if (File::isDirectory($directory)
                && count(File::files($directory)) === 0
                && count(File::directories($directory)) === 0) {
                File::deleteDirectory($directory);
            }
        }
    }

    /**
     * Rotaciona `replicado.log` diariamente (ou ao exceder o teto de tamanho) e
     * remove as rotações além do prazo. O arquivo aberto pelo Replicado
     * continua válido após o rename; a próxima escrita cria o arquivo novo.
     */
    private function rotateReplicadoLog(int $days, int $maxMb, bool $dryRun): int
    {
        $path = $this->absolutePath((string) config(
            'monitoria.operational_retention.replicado_log_path',
            storage_path('logs/replicado.log')
        ));

        if (! File::exists($path)) {
            return 0;
        }

        $directory = dirname($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $stem = pathinfo($path, PATHINFO_FILENAME);
        $maxBytes = max(1, $maxMb) * 1024 * 1024;
        $size = (int) File::size($path);
        $lastModified = (int) File::lastModified($path);

        $count = 0;

        if ($size > 0 && ($lastModified <= now()->subDay()->getTimestamp() || $size >= $maxBytes)) {
            $count++;

            if (! $dryRun) {
                $target = $this->availableLogPath($directory, $stem, $extension);
                File::move($path, $target);
            }
        }

        $cutoff = now()->subDays(max(0, $days))->getTimestamp();
        $pattern = $directory.'/'.$stem.'-*.'.($extension !== '' ? $extension : '*');

        foreach (File::glob($pattern) as $rotated) {
            if ((int) File::lastModified($rotated) >= $cutoff) {
                continue;
            }

            $count++;

            if (! $dryRun) {
                File::delete($rotated);
            }
        }

        return $count;
    }

    private function availableLogPath(string $directory, string $stem, string $extension): string
    {
        $suffix = now()->format('Ymd-His');
        $candidate = $directory.'/'.$stem.'-'.$suffix.($extension !== '' ? '.'.$extension : '');
        $counter = 1;

        while (File::exists($candidate)) {
            $candidate = $directory.'/'.$stem.'-'.$suffix.'-'.$counter.($extension !== '' ? '.'.$extension : '');
            $counter++;
        }

        return $candidate;
    }

    private function absolutePath(string $path): string
    {
        if ($path === '') {
            return storage_path('logs/replicado.log');
        }

        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);
    }

    private function deleteByChunks($query, string $table, bool $dryRun): int
    {
        $count = (clone $query)->count();

        if ($count === 0 || $dryRun) {
            return $count;
        }

        $query->orderBy('id')->chunkById(500, function ($rows) use ($table) {
            DB::table($table)->whereIn('id', $rows->pluck('id'))->delete();
        });

        return $count;
    }

    private function days(array $retention, string $key, int $default): int
    {
        return max(0, (int) ($retention[$key] ?? $default));
    }

    private function numericOption(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
