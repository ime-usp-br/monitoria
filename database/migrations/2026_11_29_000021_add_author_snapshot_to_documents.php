<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Docente responsável e snapshot de autoria em avaliação e atestado
 * (DOS-008 / INV-008 / RGN-008 / CTN-010).
 *
 * - `selections.instructor_id` congela o docente principal designado na
 *   eleição. Ele é preenchido a partir da solicitação no momento da criação
 *   (model `Selection`) e não é reescrito quando a solicitação é transferida.
 * - `instructor_evaluations` e `certificate_requests` recebem
 *   `instructor_id`, `instructor_name_snapshot` e `instructor_role_snapshot`,
 *   gravados no ato do registro e preservados após transferência.
 *
 * Política de nulidade/backfill (R2-008): as colunas são anuláveis para
 * documentos históricos. O backfill procura o docente da solicitação no
 * instante do registro usando `audit_logs` (`requisition.changed`); quando não
 * há trilha rastreável, usa o docente atual da solicitação (melhor evidência
 * disponível). Documentos sem docente algum recebem explicitamente o marcador
 * `author_unknown` em nome/cargo. Emissões novas falham fechadas quando não há
 * responsável identificado, de modo que nenhum documento oficial novo nasce
 * sem autoria.
 */
class AddAuthorSnapshotToDocuments extends Migration
{
    public const AUTHOR_UNKNOWN = 'author_unknown';

    public function up(): void
    {
        $this->addSelectionInstructor();
        $this->addSnapshotColumns('instructor_evaluations');
        $this->addSnapshotColumns('certificate_requests');

        $this->backfillSelections();
        $this->backfillDocuments('instructor_evaluations', 'created_at');
        $this->backfillDocuments('certificate_requests', 'requested_at');

        $this->addInstructorForeignKey('selections');
        $this->addInstructorForeignKey('instructor_evaluations');
        $this->addInstructorForeignKey('certificate_requests');
    }

    public function down(): void
    {
        foreach (['certificate_requests', 'instructor_evaluations', 'selections'] as $table) {
            $this->dropInstructorForeignKey($table);
        }

        foreach (['instructor_evaluations', 'certificate_requests'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $columns = array_values(array_filter(
                ['instructor_name_snapshot', 'instructor_role_snapshot', 'instructor_id'],
                static fn (string $column): bool => Schema::hasColumn($table, $column)
            ));

            if ($columns !== []) {
                Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                    $blueprint->dropColumn($columns);
                });
            }
        }

        if (Schema::hasTable('selections') && Schema::hasColumn('selections', 'instructor_id')) {
            Schema::table('selections', function (Blueprint $table) {
                $table->dropColumn('instructor_id');
            });
        }
    }

    private function addSelectionInstructor(): void
    {
        if (! Schema::hasTable('selections') || Schema::hasColumn('selections', 'instructor_id')) {
            return;
        }

        Schema::table('selections', function (Blueprint $table) {
            $table->unsignedBigInteger('instructor_id')->nullable()->after('requisition_id');
        });
    }

    private function addSnapshotColumns(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            if (! Schema::hasColumn($table, 'instructor_id')) {
                $blueprint->unsignedBigInteger('instructor_id')->nullable();
            }

            if (! Schema::hasColumn($table, 'instructor_name_snapshot')) {
                $blueprint->string('instructor_name_snapshot')->nullable();
            }

            if (! Schema::hasColumn($table, 'instructor_role_snapshot')) {
                $blueprint->string('instructor_role_snapshot', 30)->nullable();
            }
        });
    }

    private function backfillSelections(): void
    {
        if (! Schema::hasTable('selections')
            || ! Schema::hasColumn('selections', 'instructor_id')
            || ! Schema::hasTable('requisitions')) {
            return;
        }

        $rows = DB::table('selections')
            ->whereNull('instructor_id')
            ->whereNotNull('requisition_id')
            ->get(['id', 'requisition_id']);

        foreach ($rows as $row) {
            $instructorId = DB::table('requisitions')
                ->where('id', $row->requisition_id)
                ->value('instructor_id');

            if ($instructorId !== null) {
                DB::table('selections')->where('id', $row->id)->update([
                    'instructor_id' => $instructorId,
                ]);
            }
        }
    }

    private function backfillDocuments(string $table, string $timestampColumn): void
    {
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, 'instructor_id')
            || ! Schema::hasTable('selections')) {
            return;
        }

        $rows = DB::table($table)
            ->where(function ($query) {
                $query->whereNull('instructor_id')
                    ->orWhereNull('instructor_name_snapshot')
                    ->orWhereNull('instructor_role_snapshot');
            })
            ->get(['id', 'selection_id', $timestampColumn]);

        foreach ($rows as $row) {
            $selection = DB::table('selections')
                ->where('id', $row->selection_id)
                ->first(['requisition_id', 'instructor_id']);

            if ($selection === null) {
                $this->markAuthorUnknown($table, $row->id);

                continue;
            }

            $instructorId = $this->instructorAtRegistration(
                $selection->requisition_id,
                $row->{$timestampColumn}
            ) ?? $selection->instructor_id;

            if ($instructorId === null && $selection->requisition_id !== null) {
                $instructorId = DB::table('requisitions')
                    ->where('id', $selection->requisition_id)
                    ->value('instructor_id');
            }

            $instructor = $instructorId !== null
                ? DB::table('instructors')->where('id', $instructorId)->first(['nompes', 'nome_social'])
                : null;

            if (! $instructor) {
                $this->markAuthorUnknown($table, $row->id);

                continue;
            }

            DB::table($table)->where('id', $row->id)->update([
                'instructor_id' => $instructorId,
                'instructor_name_snapshot' => $instructor->nome_social ?: $instructor->nompes,
                'instructor_role_snapshot' => 'Docente',
            ]);
        }
    }

    /**
     * Reconstrói o docente da solicitação no instante do registro a partir da
     * trilha de auditoria de transferências/edições (`requisition.changed`).
     */
    private function instructorAtRegistration(?int $requisitionId, mixed $timestamp): ?int
    {
        if ($requisitionId === null || $timestamp === null || ! Schema::hasTable('audit_logs')) {
            return null;
        }

        $log = DB::table('audit_logs')
            ->where('action', 'requisition.changed')
            ->where('entity_type', 'App\\Models\\Requisition')
            ->where('entity_id', $requisitionId)
            ->where('created_at', '<=', $timestamp)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['after']);

        if ($log === null || $log->after === null) {
            return null;
        }

        $after = is_array($log->after) ? $log->after : json_decode((string) $log->after, true);

        if (! is_array($after) || ! isset($after['instructor_id'])) {
            return null;
        }

        return (int) $after['instructor_id'];
    }

    private function markAuthorUnknown(string $table, int|string $id): void
    {
        DB::table($table)->where('id', $id)->update([
            'instructor_name_snapshot' => self::AUTHOR_UNKNOWN,
            'instructor_role_snapshot' => self::AUTHOR_UNKNOWN,
        ]);
    }

    private function addInstructorForeignKey(string $table): void
    {
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, 'instructor_id')
            || $this->hasInstructorForeignKey($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            $blueprint->index('instructor_id');
            $blueprint->foreign('instructor_id')->references('id')->on('instructors')->restrictOnDelete();
        });
    }

    private function dropInstructorForeignKey(string $table): void
    {
        if (! Schema::hasTable($table) || ! $this->hasInstructorForeignKey($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->dropForeign(['instructor_id']);
        });

        if ($this->hasInstructorIndex($table)) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropIndex(['instructor_id']);
            });
        }
    }

    private function hasInstructorForeignKey(string $table): bool
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'instructor_id')) {
            return false;
        }

        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', 'instructor_id')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
    }

    private function hasInstructorIndex(string $table): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', 'instructor_id')
            ->exists();
    }
}
