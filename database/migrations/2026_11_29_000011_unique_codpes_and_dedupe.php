<?php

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
 * mantido (o de maior id) e remove apenas linhas-filhas que colidiriam com
 * índices únicos existentes. Tudo em transação por tabela.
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

            foreach ($this->otherIds('users', $codpes, $keep) as $duplicate) {
                DB::transaction(function () use ($keep, $duplicate) {
                    DB::table('audit_logs')->where('actor_id', $duplicate)->update(['actor_id' => $keep]);
                    DB::table('certificate_requests')->where('requested_by_user_id', $duplicate)->update(['requested_by_user_id' => $keep]);

                    foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
                        $rows = DB::table($pivot)->where('model_type', 'App\\Models\\User')->where('model_id', $duplicate)->get();
                        foreach ($rows as $row) {
                            $values = (array) $row;
                            $values['model_id'] = $keep;
                            DB::table($pivot)->insertOrIgnore($values);
                        }
                        DB::table($pivot)->where('model_type', 'App\\Models\\User')->where('model_id', $duplicate)->delete();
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

            foreach ($this->otherIds('students', $codpes, $keep) as $duplicate) {
                DB::transaction(function () use ($children, $keep, $duplicate) {
                    foreach ($children as $table => $uniqueWith) {
                        $this->reassignChild($table, 'student_id', $duplicate, $keep, $uniqueWith);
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

            foreach ($this->otherIds('instructors', $codpes, $keep) as $duplicate) {
                DB::transaction(function () use ($keep, $duplicate) {
                    $this->reassignChild('requisitions', 'instructor_id', $duplicate, $keep, ['school_class_id']);
                    $this->reassignChild('instructor_school_class', 'instructor_id', $duplicate, $keep, ['school_class_id']);

                    DB::table('instructors')->where('id', $duplicate)->delete();
                });
            }
        }
    }

    /**
     * Reatribui uma coluna FK. Quando há índice único composto, remove antes
     * as linhas da duplicata que colidiriam com linhas já existentes no mantido.
     *
     * @param  array<int, string>  $uniqueWith
     */
    private function reassignChild(string $table, string $column, int $fromId, int $toId, array $uniqueWith): void
    {
        $rows = DB::table($table)->where($column, $fromId)->get();

        foreach ($rows as $row) {
            if ($uniqueWith !== []) {
                $query = DB::table($table)->where($column, $toId);
                foreach ($uniqueWith as $other) {
                    $query->where($other, $row->{$other});
                }
                if ($query->exists()) {
                    DB::table($table)->where('id', $row->id)->delete();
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
                DB::table($table)->where('id', $row->id)->delete();
            }
        }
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
