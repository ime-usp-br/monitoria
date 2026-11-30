<?php

namespace App\Jobs;

use App\Models\RetentionAggregate;
use App\Models\RetentionPolicy;
use App\Models\Selection;
use App\Services\AuditLogger;
use App\Services\MailOutboxService;
use App\Services\PiiAnonymizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Executa a matriz de retenção/expurgo de dados pessoais (DOS-012 / INV-009 /
 * RGN-013 / CTN-017).
 *
 * A ordem vem de `retention_policies.execution_order`, sincronizada a partir
 * de `config/privacy.php`. Processar `mail_outbox` antes de
 * `certificate_requests` e ambos antes de `users`/`audit_logs` evita qualquer
 * violação das FKs `restrictOnDelete`. Linhas de identidade nunca são
 * apagadas: são anonimizadas in-place, preservando agregados e referências.
 */
class PurgeExpiredPersonalData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * Agregados gravados nesta execução, para evidência no evento de expurgo.
     *
     * @var array<string, array{table: string, scope_type: string, scope_id: int, metric: string}>
     */
    private array $retainedAggregateKeys = [];

    /**
     * @return array<string, int> quantidade tratada por tabela
     */
    public function handle(
        PiiAnonymizer $anonymizer,
        MailOutboxService $outbox,
        AuditLogger $audit
    ): array {
        RetentionPolicy::syncFromConfig();

        $summary = [];

        foreach (RetentionPolicy::ordered() as $policy) {
            $cutoff = $policy->cutoff();

            $summary[$policy->table_name] = match ($policy->table_name) {
                'mail_outbox' => $outbox->purgeExpired($cutoff),
                'certificate_requests' => $this->anonymizeCertificateRequests($cutoff, $anonymizer),
                'audit_logs' => $audit->anonymizeExpired($cutoff, $anonymizer),
                'school_records' => $this->purgeSchoolRecords($cutoff, $anonymizer),
                'users' => $this->anonymizeUsers($cutoff, $anonymizer),
                'students' => $this->anonymizeStudents($cutoff, $anonymizer),
                'instructors' => $this->anonymizeInstructors($cutoff, $anonymizer),
                'frequencies' => $this->purgeFrequencies($cutoff),
                'courses' => $this->purgeCourses($cutoff),
                'selections' => $this->anonymizeSelections($cutoff),
                default => 0,
            };
        }

        // Evidência do expurgo. Gravada depois da anonimização da trilha para
        // não ser mascarada na mesma execução; o evento fica preservado.
        // `aggregates` registra o agregado institucional retido das linhas
        // folha (frequências e cursos) antes da eliminação do vínculo pessoal.
        $audit->record(
            AuditLogger::PRIVACY_PURGED,
            RetentionPolicy::class,
            null,
            null,
            [
                'tables' => $summary,
                'aggregates' => $this->retainedAggregateSnapshot(),
                'executed_at' => now()->toIso8601String(),
            ],
            null,
            ['actor_id' => null, 'actor_codpes' => 'system']
        );

        return $summary;
    }

    private function anonymizeCertificateRequests(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        $mask = $anonymizer->mask();

        $rows = DB::table('certificate_requests')
            ->where('requested_at', '<', $cutoff)
            ->get([
                'id',
                'requested_by_user_id',
                'requested_codpes',
                'instructor_name_snapshot',
                'instructor_role_snapshot',
            ]);

        $affected = 0;

        foreach ($rows as $row) {
            $updates = [];

            // FK RESTRICT para users: libera a referência antes de o usuário
            // ser anonimizado. O protocolo é retido como prova documental.
            if ($row->requested_by_user_id !== null) {
                $updates['requested_by_user_id'] = null;
            }

            foreach (['requested_codpes', 'instructor_name_snapshot', 'instructor_role_snapshot'] as $column) {
                if ($row->{$column} !== $mask) {
                    $updates[$column] = $mask;
                }
            }

            if ($updates === []) {
                continue;
            }

            $updates['updated_at'] = now();

            DB::table('certificate_requests')->where('id', $row->id)->update($updates);
            $affected++;
        }

        return $affected;
    }

    private function purgeSchoolRecords(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        $rows = DB::table('school_records')
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'file_path']);

        $affected = 0;

        foreach ($rows as $row) {
            $updates = [];

            if (! $anonymizer->isAnonymizedFilePath($row->file_path)) {
                if (is_string($row->file_path) && $row->file_path !== '' && Storage::exists($row->file_path)) {
                    Storage::delete($row->file_path);
                }

                $updates['file_path'] = $anonymizer->anonymizedFilePath($row->id);
            }

            if (Schema::hasColumn('school_records', 'observacoes')) {
                $updates['observacoes'] = null;
            }

            if ($updates === []) {
                continue;
            }

            $updates['updated_at'] = now();

            DB::table('school_records')->where('id', $row->id)->update($updates);
            $affected++;
        }

        return $affected;
    }

    private function anonymizeUsers(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        $rows = DB::table('users')
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'name', 'email', 'codpes', 'nome_social']);

        $affected = 0;

        foreach ($rows as $row) {
            $updates = [];

            if ($row->name !== $anonymizer->anonymizedName()) {
                $updates['name'] = $anonymizer->anonymizedName();
            }

            $email = $anonymizer->anonymizedEmail($row->id);

            if ($row->email !== $email) {
                $updates['email'] = $email;
            }

            if ($row->codpes !== null && ! $anonymizer->isAnonymizedUserCodpes($row->codpes)) {
                $updates['codpes'] = $anonymizer->syntheticUserCodpes($row->id);
            }

            if ($row->nome_social !== null) {
                $updates['nome_social'] = null;
            }

            if ($updates === []) {
                continue;
            }

            $updates += [
                'email_verified_at' => null,
                'remember_token' => null,
                'password' => null,
                'updated_at' => now(),
            ];

            DB::table('users')->where('id', $row->id)->update($updates);
            $affected++;
        }

        return $affected;
    }

    private function anonymizeStudents(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        return $this->anonymizeIdentityTable('students', 'nompes', $cutoff, $anonymizer);
    }

    private function anonymizeInstructors(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        return $this->anonymizeIdentityTable('instructors', 'nompes', $cutoff, $anonymizer);
    }

    private function anonymizeIdentityTable(
        string $table,
        string $nameColumn,
        Carbon $cutoff,
        PiiAnonymizer $anonymizer
    ): int {
        $rows = DB::table($table)
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'codpes', $nameColumn, 'nome_social', 'codema']);

        $affected = 0;

        foreach ($rows as $row) {
            $updates = [];

            if (! $anonymizer->isAnonymizedCodpes($row->codpes)) {
                $updates['codpes'] = $anonymizer->syntheticCodpes($row->id);
            }

            if ($row->{$nameColumn} !== $anonymizer->anonymizedName()) {
                $updates[$nameColumn] = $anonymizer->anonymizedName();
            }

            if ($row->nome_social !== null) {
                $updates['nome_social'] = null;
            }

            $email = $anonymizer->anonymizedEmail($row->id);

            if ($row->codema !== $email) {
                $updates['codema'] = $email;
            }

            if ($updates === []) {
                continue;
            }

            $updates['updated_at'] = now();

            DB::table($table)->where('id', $row->id)->update($updates);
            $affected++;
        }

        return $affected;
    }

    /**
     * Elimina as frequências expiradas retendo, por seleção/turma e por
     * período letivo, a contagem total e a de presenças registradas. O
     * agregado sobrevive ao expurgo em `retention_aggregates` (CTN-017).
     */
    private function purgeFrequencies(Carbon $cutoff): int
    {
        return DB::transaction(function () use ($cutoff): int {
            $rows = DB::table('frequencies')
                ->where('created_at', '<', $cutoff)
                ->get(['id', 'selection_id', 'school_term_id', 'registered']);

            if ($rows->isEmpty()) {
                return 0;
            }

            foreach ($rows->groupBy(fn ($row) => (int) ($row->selection_id ?? 0)) as $selectionId => $group) {
                if ((int) $selectionId <= 0) {
                    continue;
                }

                $this->rememberAggregate(
                    'frequencies',
                    RetentionAggregate::SCOPE_SELECTION,
                    $selectionId,
                    RetentionAggregate::METRIC_ROWS,
                    $group->count()
                );
                $this->rememberAggregate(
                    'frequencies',
                    RetentionAggregate::SCOPE_SELECTION,
                    $selectionId,
                    RetentionAggregate::METRIC_REGISTERED,
                    $group->filter(fn ($row) => (bool) $row->registered)->count()
                );
            }

            foreach ($rows->groupBy(fn ($row) => (int) ($row->school_term_id ?? 0)) as $termId => $group) {
                if ((int) $termId <= 0) {
                    continue;
                }

                $this->rememberAggregate(
                    'frequencies',
                    RetentionAggregate::SCOPE_SCHOOL_TERM,
                    $termId,
                    RetentionAggregate::METRIC_ROWS,
                    $group->count()
                );
                $this->rememberAggregate(
                    'frequencies',
                    RetentionAggregate::SCOPE_SCHOOL_TERM,
                    $termId,
                    RetentionAggregate::METRIC_REGISTERED,
                    $group->filter(fn ($row) => (bool) $row->registered)->count()
                );
            }

            return DB::table('frequencies')
                ->whereIn('id', $rows->pluck('id')->all())
                ->delete();
        });
    }

    /**
     * Elimina os cursos expirados retendo a contagem por período letivo. O
     * vínculo pessoal (`student_id`) some, mas o agregado institucional
     * permanece consultável em `retention_aggregates` (CTN-017).
     */
    private function purgeCourses(Carbon $cutoff): int
    {
        return DB::transaction(function () use ($cutoff): int {
            $rows = DB::table('courses')
                ->where('created_at', '<', $cutoff)
                ->get(['id', 'schoolterm_id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            foreach ($rows->groupBy(fn ($row) => (int) ($row->schoolterm_id ?? 0)) as $termId => $group) {
                if ((int) $termId <= 0) {
                    continue;
                }

                $this->rememberAggregate(
                    'courses',
                    RetentionAggregate::SCOPE_SCHOOL_TERM,
                    $termId,
                    RetentionAggregate::METRIC_ROWS,
                    $group->count()
                );
            }

            return DB::table('courses')
                ->whereIn('id', $rows->pluck('id')->all())
                ->delete();
        });
    }

    /**
     * Grava o agregado e o registra para a evidência do evento de expurgo.
     */
    private function rememberAggregate(
        string $table,
        string $scopeType,
        int|string $scopeId,
        string $metric,
        int $amount
    ): void {
        if (! RetentionAggregate::add($table, $scopeType, $scopeId, $metric, $amount)) {
            return;
        }

        $key = implode('|', [$table, $scopeType, (int) $scopeId, $metric]);

        $this->retainedAggregateKeys[$key] = [
            'table' => $table,
            'scope_type' => $scopeType,
            'scope_id' => (int) $scopeId,
            'metric' => $metric,
        ];
    }

    /**
     * @return array<int, array{table: string, scope_type: string, scope_id: int, metric: string, value: int}>
     */
    private function retainedAggregateSnapshot(): array
    {
        $snapshot = [];

        foreach ($this->retainedAggregateKeys as $key) {
            $snapshot[] = $key + [
                'value' => RetentionAggregate::value(
                    $key['table'],
                    $key['scope_type'],
                    $key['scope_id'],
                    $key['metric']
                ),
            ];
        }

        return $snapshot;
    }

    private function anonymizeSelections(Carbon $cutoff): int
    {
        $expired = DB::table('selections')
            ->where('created_at', '<', $cutoff)
            ->pluck('id');

        if ($expired->isEmpty()) {
            return 0;
        }

        $pending = DB::table('selections')
            ->whereIn('id', $expired)
            ->where(function ($query) {
                $query->where('codpescad', '!=', 0)
                    ->orWhereNotNull('motdes')
                    ->orWhereNotNull('motivo_sem_inscricao');
            })
            ->pluck('id');

        $affected = 0;

        if ($pending->isNotEmpty()) {
            $affected = DB::table('selections')->whereIn('id', $pending)->update([
                'codpescad' => 0,
                'motdes' => null,
                'motivo_sem_inscricao' => null,
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('model_has_scholarships')) {
            DB::table('model_has_scholarships')
                ->where('model_type', Selection::class)
                ->whereIn('model_id', $expired)
                ->delete();
        }

        return $affected;
    }
}
