<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Torna codpes único em users/students/instructors (DEC-12/TEC-10).
 *
 * Antes de excluir qualquer duplicata, reatribui TODAS as FKs para o registro
 * mantido (o de maior id) e copia para schema_rejects cada linha-filha que
 * colidiria com índices únicos existentes. Nenhuma linha é removida sem um
 * rejeitado correspondente.
 */
class UniqueCodpesAndDedupe extends Migration
{
    public function up()
    {
        $this->dedupeUsers();
        $this->dedupeStudents();
        $this->dedupeInstructors();

        $this->addUnique('users', 'users_codpes_unique');
        $this->addUnique('students', 'students_codpes_unique');
        $this->addUnique('instructors', 'instructors_codpes_unique');

        foreach (['users', 'students', 'instructors'] as $table) {
            $remaining = $this->duplicateGroups($table);
            if ($remaining !== []) {
                throw new RuntimeException("Ainda existem codpes duplicados em {$table}: ".implode(', ', $remaining));
            }
        }
    }

    public function down()
    {
        foreach ([
            ['users', 'users_codpes_unique'],
            ['students', 'students_codpes_unique'],
            ['instructors', 'instructors_codpes_unique'],
        ] as [$table, $index]) {
            if (Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($index));
            }
        }
    }

    private function dedupeUsers(): void
    {
        foreach ($this->duplicateGroups('users') as $codpes) {
            $keep = $this->keepId('users', $codpes);
            $duplicates = $this->otherIds('users', $codpes, $keep);

            SchemaQuarantine::record(self::class, 'users', $keep, 'duplicate_codpes', [
                'codpes' => $codpes,
                'keep_id' => $keep,
                'duplicate_ids' => $duplicates,
            ]);

            foreach ($duplicates as $duplicate) {
                DB::transaction(function () use ($keep, $duplicate) {
                    DB::table('audit_logs')->where('actor_id', $duplicate)->update(['actor_id' => $keep]);
                    DB::table('certificate_requests')->where('requested_by_user_id', $duplicate)->update(['requested_by_user_id' => $keep]);

                    foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
                        $rows = DB::table($pivot)->where('model_type', 'App\\Models\\User')->where('model_id', $duplicate)->get();
                        foreach ($rows as $row) {
                            $values = (array) $row;
                            if (! $this->pivotExists($pivot, $values, $keep)) {
                                unset($values['id']);
                                $values['model_id'] = $keep;
                                DB::table($pivot)->insert($values);
                                continue;
                            }

                            SchemaQuarantine::record(self::class, $pivot, (int) $row->id, 'duplicate_codpes_pivot', [
                                'codpes' => $codpes,
                                'keep_id' => $keep,
                                'duplicate_id' => $duplicate,
                            ]);
                            SchemaQuarantine::reject(self::class, $pivot, (int) $row->id, 'duplicate_codpes_pivot', (array) $row);
                        }
                        DB::table($pivot)->where('model_type', 'App\\Models\\User')->where('model_id', $duplicate)->delete();
                    }

                    $user = DB::table('users')->where('id', $duplicate)->first();
                    if ($user !== null) {
                        SchemaQuarantine::reject(self::class, 'users', (int) $duplicate, 'duplicate_codpes', (array) $user);
                    }

                    DB::table('users')->where('id', $duplicate)->delete();
                });
            }
        }
    }

    private function dedupeStudents(): void
    {
        $children = [
            'enrollments' => ['school_class_id'],
            'school_records' => ['schoolterm_id'],
            'recommendations' => ['requisition_id'],
            'frequencies' => ['school_class_id', 'month'],
            'courses' => ['schoolterm_id'],
            'selections' => [],
        ];

        foreach ($this->duplicateGroups('students') as $codpes) {
            $keep = $this->keepId('students', $codpes);
            $duplicates = $this->otherIds('students', $codpes, $keep);

            SchemaQuarantine::record(self::class, 'students', $keep, 'duplicate_codpes', [
                'codpes' => $codpes,
                'keep_id' => $keep,
                'duplicate_ids' => $duplicates,
            ]);

            foreach ($duplicates as $duplicate) {
                DB::transaction(function () use ($children, $keep, $duplicate, $codpes) {
                    foreach ($children as $table => $uniqueWith) {
                        $this->reassignChild($table, 'student_id', $duplicate, $keep, $uniqueWith, $codpes);
                    }

                    $student = DB::table('students')->where('id', $duplicate)->first();
                    if ($student !== null) {
                        SchemaQuarantine::reject(self::class, 'students', (int) $duplicate, 'duplicate_codpes', (array) $student);
                    }

                    DB::table('students')->where('id', $duplicate)->delete();
                });
            }
        }
    }

    private function dedupeInstructors(): void
    {
        foreach ($this->duplicateGroups('instructors') as $codpes) {
            $keep = $this->keepId('instructors', $codpes);
            $duplicates = $this->otherIds('instructors', $codpes, $keep);

            SchemaQuarantine::record(self::class, 'instructors', $keep, 'duplicate_codpes', [
                'codpes' => $codpes,
                'keep_id' => $keep,
                'duplicate_ids' => $duplicates,
            ]);

            foreach ($duplicates as $duplicate) {
                DB::transaction(function () use ($keep, $duplicate, $codpes) {
                    $this->reassignChild('requisitions', 'instructor_id', $duplicate, $keep, ['school_class_id'], $codpes);
                    $this->reassignChild('instructor_school_class', 'instructor_id', $duplicate, $keep, ['school_class_id'], $codpes);

                    $instructor = DB::table('instructors')->where('id', $duplicate)->first();
                    if ($instructor !== null) {
                        SchemaQuarantine::reject(self::class, 'instructors', (int) $duplicate, 'duplicate_codpes', (array) $instructor);
                    }

                    DB::table('instructors')->where('id', $duplicate)->delete();
                });
            }
        }
    }

    /**
     * Reatribui uma coluna FK. Quando há índice único composto, remove antes
     * as linhas da duplicata que colidiriam com linhas já existentes no mantido,
     * copiando-as para schema_rejects.
     *
     * @param  array<int, string>  $uniqueWith
     */
    public function reassignChild(string $table, string $column, int $fromId, int $toId, array $uniqueWith, string $codpes): void
    {
        $rows = DB::table($table)->where($column, $fromId)->get();

        foreach ($rows as $row) {
            if ($uniqueWith !== []) {
                $query = DB::table($table)->where($column, $toId);
                foreach ($uniqueWith as $other) {
                    $query->where($other, $row->{$other});
                }
                if ($query->exists()) {
                    $this->rejectChild($table, $row, 'duplicate_codpes_child', $codpes, $toId);
                    continue;
                }
            }

            try {
                DB::table($table)->where('id', $row->id)->update([$column => $toId]);
            } catch (QueryException $exception) {
                Log::warning('Deduplicação codpes removeu linha-filha conflitante.', [
                    'table' => $table,
                    'row' => $row->id,
                    'error' => $exception->getMessage(),
                ]);
                $this->rejectChild($table, $row, 'duplicate_codpes_child_conflict', $codpes, $toId);
            }
        }
    }

    private function rejectChild(string $table, object $row, string $reason, string $codpes, int $keepId): void
    {
        SchemaQuarantine::record(self::class, $table, (int) $row->id, $reason, [
            'codpes' => $codpes,
            'keep_id' => $keepId,
        ]);

        SchemaQuarantine::reject(self::class, $table, (int) $row->id, $reason, (array) $row);

        DB::table($table)->where('id', $row->id)->delete();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function pivotExists(string $pivot, array $values, int $keepId): bool
    {
        $query = DB::table($pivot)
            ->where('model_type', 'App\\Models\\User')
            ->where('model_id', $keepId);

        if (array_key_exists('role_id', $values)) {
            $query->where('role_id', $values['role_id']);
        }

        if (array_key_exists('permission_id', $values)) {
            $query->where('permission_id', $values['permission_id']);
        }

        return $query->exists();
    }

    /**
     * @return array<int, string>
     */
    private function duplicateGroups(string $table): array
    {
        return DB::table($table)
            ->select('codpes')
            ->whereNotNull('codpes')
            ->where('codpes', '!=', '')
            ->groupBy('codpes')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('codpes')
            ->pluck('codpes')
            ->map(fn ($codpes) => (string) $codpes)
            ->all();
    }

    private function keepId(string $table, string $codpes): int
    {
        return (int) DB::table($table)->where('codpes', $codpes)->max('id');
    }

    /**
     * @return array<int, int>
     */
    private function otherIds(string $table, string $codpes, int $keep): array
    {
        return DB::table($table)
            ->where('codpes', $codpes)
            ->where('id', '!=', $keep)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function addUnique(string $table, string $index): void
    {
        if (! Schema::hasIndex($table, $index)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique('codpes', $index));
        }
    }
}
