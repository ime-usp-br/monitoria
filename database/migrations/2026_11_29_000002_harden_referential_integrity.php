<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HardenReferentialIntegrity extends Migration
{
    /**
     * FKs de histórico que deixam de apagar em cascata.
     *
     * @var array<string, array<int, string>>
     */
    private const RESTRICT_FKS = [
        'school_classes' => ['school_term_id', 'department_id'],
        'instructors' => ['department_id'],
        'requisitions' => ['instructor_id', 'school_class_id'],
        'enrollments' => ['student_id', 'school_class_id'],
        'school_records' => ['student_id', 'schoolterm_id'],
        'selections' => ['student_id', 'school_class_id', 'enrollment_id', 'requisition_id'],
        'frequencies' => ['student_id', 'school_class_id'],
    ];

    /**
     * Relações verificadas pelo diagnóstico database/diagnostics/orphans.sql.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const ORPHAN_RELATIONS = [
        'school_classes.school_term_id' => ['school_classes', 'school_term_id', 'school_terms'],
        'school_classes.department_id' => ['school_classes', 'department_id', 'departments'],
        'instructors.department_id' => ['instructors', 'department_id', 'departments'],
        'requisitions.instructor_id' => ['requisitions', 'instructor_id', 'instructors'],
        'requisitions.school_class_id' => ['requisitions', 'school_class_id', 'school_classes'],
        'enrollments.student_id' => ['enrollments', 'student_id', 'students'],
        'enrollments.school_class_id' => ['enrollments', 'school_class_id', 'school_classes'],
        'school_records.student_id' => ['school_records', 'student_id', 'students'],
        'school_records.schoolterm_id' => ['school_records', 'schoolterm_id', 'school_terms'],
        'selections.student_id' => ['selections', 'student_id', 'students'],
        'selections.school_class_id' => ['selections', 'school_class_id', 'school_classes'],
        'selections.enrollment_id' => ['selections', 'enrollment_id', 'enrollments'],
        'selections.requisition_id' => ['selections', 'requisition_id', 'requisitions'],
        'frequencies.student_id' => ['frequencies', 'student_id', 'students'],
        'frequencies.school_class_id' => ['frequencies', 'school_class_id', 'school_classes'],
        'self_evaluations.selection_id' => ['self_evaluations', 'selection_id', 'selections'],
        'instructor_evaluations.selection_id' => ['instructor_evaluations', 'selection_id', 'selections'],
        'courses.student_id' => ['courses', 'student_id', 'students'],
        'courses.schoolterm_id' => ['courses', 'schoolterm_id', 'school_terms'],
    ];

    /**
     * Filhos que o banco legado apaga em cascata. Antes de remover um pai
     * inválido, o saneamento copia recursivamente cada filho para
     * schema_rejects, garantindo que nenhuma linha desapareça em silêncio.
     *
     * @var array<string, array<string, string>>
     */
    private const CASCADE_CHILDREN = [
        'departments' => [
            'school_classes' => 'department_id',
            'instructors' => 'department_id',
        ],
        'school_terms' => [
            'school_classes' => 'school_term_id',
            'school_records' => 'schoolterm_id',
            'courses' => 'schoolterm_id',
        ],
        'students' => [
            'enrollments' => 'student_id',
            'school_records' => 'student_id',
            'recommendations' => 'student_id',
            'frequencies' => 'student_id',
            'courses' => 'student_id',
            'selections' => 'student_id',
        ],
        'instructors' => [
            'requisitions' => 'instructor_id',
        ],
        'school_classes' => [
            'requisitions' => 'school_class_id',
            'enrollments' => 'school_class_id',
            'selections' => 'school_class_id',
            'frequencies' => 'school_class_id',
        ],
        'enrollments' => [
            'selections' => 'enrollment_id',
        ],
        'requisitions' => [
            'recommendations' => 'requisition_id',
            'selections' => 'requisition_id',
        ],
        'selections' => [
            'self_evaluations' => 'selection_id',
            'instructor_evaluations' => 'selection_id',
        ],
    ];

    public function up()
    {
        $this->sanitize();

        foreach (self::RESTRICT_FKS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->dropForeign([$column]);
                }
            });

            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->foreign($column)->references('id')->on($this->referencedTable($column))->restrictOnDelete();
                }
            });
        }

        Schema::table('self_evaluations', function (Blueprint $table) {
            $table->foreign('selection_id')->references('id')->on('selections')->restrictOnDelete();
            $table->unique('selection_id');
        });

        Schema::table('instructor_evaluations', function (Blueprint $table) {
            $table->foreign('selection_id')->references('id')->on('selections')->restrictOnDelete();
            $table->unique('selection_id');
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->foreign('student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreign('schoolterm_id')->references('id')->on('school_terms')->restrictOnDelete();
            $table->unique(['student_id', 'schoolterm_id']);
        });
    }

    public function down()
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropForeign(['student_id']);
            $table->dropForeign(['schoolterm_id']);
            $table->dropUnique(['student_id', 'schoolterm_id']);
        });

        Schema::table('instructor_evaluations', function (Blueprint $table) {
            $table->dropForeign(['selection_id']);
            $table->dropUnique(['selection_id']);
        });

        Schema::table('self_evaluations', function (Blueprint $table) {
            $table->dropForeign(['selection_id']);
            $table->dropUnique(['selection_id']);
        });

        foreach (self::RESTRICT_FKS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->dropForeign([$column]);
                }
            });

            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->foreign($column)->references('id')->on($this->referencedTable($column))->onDelete('cascade');
                }
            });
        }
    }

    /**
     * Saneamento idempotente: reconcilia o que tem pai determinístico,
     * quarentena o que não tem e registra todo rejeitado antes de excluir.
     */
    public function sanitize(): void
    {
        $this->quarantineOrphans();
        $this->quarantineDuplicateRows('self_evaluations', ['selection_id'], 'duplicate_self_evaluation_selection_id');
        $this->quarantineDuplicateRows('instructor_evaluations', ['selection_id'], 'duplicate_instructor_evaluation_selection_id');
        $this->quarantineDuplicateRows('courses', ['student_id', 'schoolterm_id'], 'duplicate_course_student_term');
    }

    private function referencedTable(string $column): string
    {
        return match ($column) {
            'school_term_id', 'schoolterm_id' => 'school_terms',
            'department_id' => 'departments',
            'instructor_id' => 'instructors',
            'school_class_id' => 'school_classes',
            'student_id' => 'students',
            'enrollment_id' => 'enrollments',
            'requisition_id' => 'requisitions',
            default => throw new RuntimeException("Coluna sem tabela de referência mapeada: {$column}"),
        };
    }

    private function quarantineOrphans(): void
    {
        foreach (self::ORPHAN_RELATIONS as $label => [$table, $column, $parent]) {
            $rows = DB::table($table)
                ->leftJoin($parent, "{$parent}.id", '=', "{$table}.{$column}")
                ->whereNotNull("{$table}.{$column}")
                ->whereNull("{$parent}.id")
                ->select("{$table}.*")
                ->get();

            foreach ($rows as $row) {
                if ($this->reconcileOrphan($table, $column, $row)) {
                    SchemaQuarantine::record(self::class, $table, (int) $row->id, 'orphan_reconciled', [
                        'relation' => $label,
                        'column' => $column,
                        'original_value' => $row->{$column},
                    ]);

                    continue;
                }

                SchemaQuarantine::record(self::class, $table, (int) $row->id, 'orphan_unreconciled', [
                    'relation' => $label,
                    'column' => $column,
                    'parent_table' => $parent,
                ]);

                $this->deleteWithRejects($table, $row, 'orphan_'.$column);
            }
        }
    }

    /**
     * Tenta reconstruir o vínculo quando existe um único pai determinístico.
     * Quando não é possível decidir, o chamador quarentena e remove.
     */
    private function reconcileOrphan(string $table, string $column, object $row): bool
    {
        if ($table === 'selections' && $column === 'enrollment_id') {
            $candidates = DB::table('enrollments')
                ->where('student_id', $row->student_id)
                ->where('school_class_id', $row->school_class_id)
                ->pluck('id');

            if ($candidates->count() === 1) {
                DB::table('selections')->where('id', $row->id)->update(['enrollment_id' => $candidates->first()]);

                return true;
            }
        }

        if ($table === 'selections' && $column === 'requisition_id') {
            $candidates = DB::table('requisitions')
                ->where('school_class_id', $row->school_class_id)
                ->pluck('id');

            if ($candidates->count() === 1) {
                DB::table('selections')->where('id', $row->id)->update(['requisition_id' => $candidates->first()]);

                return true;
            }
        }

        return false;
    }

    /**
     * Copia o descendente inteiro para schema_rejects antes de remover o pai.
     *
     * @param  array<string, bool>  $visited
     */
    private function deleteWithRejects(string $table, object $row, string $reason, array $visited = []): void
    {
        $key = $table.':'.$row->id;

        if (isset($visited[$key])) {
            return;
        }

        $visited[$key] = true;

        foreach (self::CASCADE_CHILDREN[$table] ?? [] as $childTable => $childColumn) {
            if (! Schema::hasTable($childTable)) {
                continue;
            }

            $children = DB::table($childTable)->where($childColumn, $row->id)->get();

            foreach ($children as $child) {
                $this->deleteWithRejects($childTable, $child, 'cascade_of_'.$table.'_'.$row->id, $visited);
            }
        }

        SchemaQuarantine::reject(self::class, $table, (int) $row->id, $reason, (array) $row);

        DB::table($table)->where('id', $row->id)->delete();
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function quarantineDuplicateRows(string $table, array $columns, string $reason): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $groups = DB::table($table)
            ->select($columns)
            ->selectRaw('MIN(id) as keep_id')
            ->selectRaw('COUNT(*) as total')
            ->whereNotNull($columns[0])
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->where($column, $group->{$column});
            }

            $rows = $query->orderBy('id')->get();
            $keep = (int) $group->keep_id;

            SchemaQuarantine::record(self::class, $table, null, $reason, [
                'columns' => $columns,
                'values' => $this->valuesFor($group, $columns),
                'keep_id' => $keep,
                'duplicate_ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ]);

            foreach ($rows as $row) {
                if ((int) $row->id === $keep) {
                    continue;
                }

                SchemaQuarantine::reject(self::class, $table, (int) $row->id, $reason, (array) $row);
                DB::table($table)->where('id', $row->id)->delete();
            }
        }
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<string, mixed>
     */
    private function valuesFor(object $group, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $group->{$column};
        }

        return $values;
    }
}
