<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddPerformanceIndexes extends Migration
{
    /**
     * Índices aditivos para filtros/ordenação das telas paginadas (DEC-18).
     *
     * A migration é idempotente: consulta information_schema antes de criar e
     * não duplica índices/uniques já criados por P0-C05/P1-C03 (FKs e uniques
     * de self_evaluations.selection_id, instructor_evaluations.selection_id,
     * courses(student_id, schoolterm_id) e users.codpes).
     */
    public function up(): void
    {
        $indexes = [
            ['students', 'students_nompes_index', ['nompes']],
            ['school_classes', 'school_classes_term_department_index', ['school_term_id', 'department_id']],
            ['selections', 'selections_term_status_index', ['school_term_id', 'sitatl']],
            ['selections', 'selections_class_status_index', ['school_class_id', 'sitatl']],
            ['selections', 'selections_requisition_index', ['requisition_id']],
            ['enrollments', 'enrollments_student_index', ['student_id']],
            ['frequencies', 'frequencies_term_month_registered_index', ['school_term_id', 'month', 'registered']],
            ['frequencies', 'frequencies_class_student_month_index', ['school_class_id', 'student_id', 'month']],
            ['instructor_school_class', 'instructor_school_class_pair_index', ['school_class_id', 'instructor_id']],
            ['class_schedule_school_class', 'class_schedule_school_class_pair_index', ['school_class_id', 'class_schedule_id']],
            ['queue_monitor', 'queue_monitor_name_index', ['name']],
            ['queue_monitor', 'queue_monitor_progress_index', ['progress']],
            ['courses', 'courses_schoolterm_index', ['schoolterm_id']],
            ['users', 'users_name_index', ['name']],
        ];

        foreach ($indexes as [$table, $name, $columns]) {
            $this->ensureIndex($table, $name, $columns);
        }
    }

    public function down(): void
    {
        $names = [
            ['students', 'students_nompes_index'],
            ['school_classes', 'school_classes_term_department_index'],
            ['selections', 'selections_term_status_index'],
            ['selections', 'selections_class_status_index'],
            ['selections', 'selections_requisition_index'],
            ['enrollments', 'enrollments_student_index'],
            ['frequencies', 'frequencies_class_month_registered_index'],
            ['frequencies', 'frequencies_term_month_registered_index'],
            ['frequencies', 'frequencies_class_student_month_index'],
            ['instructor_school_class', 'instructor_school_class_pair_index'],
            ['class_schedule_school_class', 'class_schedule_school_class_pair_index'],
            ['queue_monitor', 'queue_monitor_name_index'],
            ['queue_monitor', 'queue_monitor_progress_index'],
            ['courses', 'courses_schoolterm_index'],
            ['users', 'users_name_index'],
        ];

        foreach (array_reverse($names) as [$table, $name]) {
            if ($this->indexExists($table, $name)) {
                DB::statement(sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $name));
            }
        }
    }

    private function ensureIndex(string $table, string $name, array $columns): bool
    {
        if ($this->indexExists($table, $name) || $this->equivalentIndexExists($table, $columns)) {
            return false;
        }

        $quoted = implode(', ', array_map(fn ($column) => '`'.$column.'`', $columns));
        DB::statement(sprintf('ALTER TABLE `%s` ADD INDEX `%s` (%s)', $table, $name, $quoted));

        return true;
    }

    private function indexExists(string $table, string $name): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $name)
            ->exists();
    }

    private function equivalentIndexExists(string $table, array $columns): bool
    {
        $rows = DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->orderBy('index_name')
            ->orderBy('seq_in_index')
            ->get(['index_name', 'column_name']);

        $grouped = $rows->groupBy('index_name')->map(
            fn ($index) => $index->pluck('column_name')->values()->all()
        );

        return $grouped->contains(fn ($existing) => $existing === $columns);
    }
}
