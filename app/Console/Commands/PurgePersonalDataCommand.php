<?php

namespace App\Console\Commands;

use App\Jobs\PurgeExpiredPersonalData;
use App\Services\AuditLogger;
use App\Services\MailOutboxService;
use App\Services\PiiAnonymizer;
use Illuminate\Console\Command;

/**
 * Executa a retenção/expurgo de dados pessoais (DOS-012 / RGN-013).
 *
 * Agendado em `ScheduledTasks::register`. A matriz real é executada pelo job
 * `PurgeExpiredPersonalData`, que respeita a ordem das FKs `restrictOnDelete`.
 */
class PurgePersonalDataCommand extends Command
{
    protected $signature = 'monitoria:purge-personal-data';

    protected $description = 'Expurga ou anonimiza dados pessoais acima do prazo de retenção';

    public function handle(
        PurgeExpiredPersonalData $job,
        PiiAnonymizer $anonymizer,
        MailOutboxService $outbox,
        AuditLogger $audit
    ): int {
        $summary = $job->handle($anonymizer, $outbox, $audit);

        foreach ($summary as $table => $count) {
            $this->line(sprintf('%s: %d registro(s) tratado(s).', $table, $count));
        }

        $this->info('Expurgo de dados pessoais concluído.');

        return self::SUCCESS;
    }
}
