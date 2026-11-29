<?php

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

    public function up()
    {
        $this->assertNoOrphans();
        $this->assertNoDuplicates();

        foreach (self::RESTRICT_FKS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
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
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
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

    /**
     * Executa o diagnóstico documentado em database/diagnostics/orphans.sql e
     * interrompe a migration quando houver registros órfãos, evitando que a
     * criação das FKs falhe sem um relatório compreensível.
     */
    private function assertNoOrphans(): void
    {
        $orphans = [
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

        $problems = [];

        foreach ($orphans as $label => [$table, $column, $parent]) {
            $count = DB::table($table)
                ->leftJoin($parent, "{$parent}.id", '=', "{$table}.{$column}")
                ->whereNotNull("{$table}.{$column}")
                ->whereNull("{$parent}.id")
                ->count();

            if ($count > 0) {
                $problems[] = "{$label}: {$count} registro(s) órfão(s)";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Integridade referencial violada antes da criação das FKs:\n - "
                . implode("\n - ", $problems)
                . "\nConsulte database/diagnostics/orphans.sql para localizar e corrigir os registros."
            );
        }
    }

    /**
     * Duplicatas impediriam a criação dos índices únicos de avaliação/curso.
     */
    private function assertNoDuplicates(): void
    {
        $duplicates = [
            'self_evaluations.selection_id' => DB::table('self_evaluations')
                ->select('selection_id')
                ->groupBy('selection_id')
                ->havingRaw('COUNT(*) > 1')
                ->count(),
            'instructor_evaluations.selection_id' => DB::table('instructor_evaluations')
                ->select('selection_id')
                ->groupBy('selection_id')
                ->havingRaw('COUNT(*) > 1')
                ->count(),
            'courses.(student_id, schoolterm_id)' => DB::table('courses')
                ->select('student_id', 'schoolterm_id')
                ->groupBy('student_id', 'schoolterm_id')
                ->havingRaw('COUNT(*) > 1')
                ->count(),
        ];

        $problems = [];
        foreach ($duplicates as $label => $count) {
            if ($count > 0) {
                $problems[] = "{$label}: {$count} grupo(s) duplicado(s)";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Duplicatas impedem os índices únicos de avaliações/cursos:\n - "
                . implode("\n - ", $problems)
                . "\nConsulte database/diagnostics/orphans.sql."
            );
        }
    }
}
