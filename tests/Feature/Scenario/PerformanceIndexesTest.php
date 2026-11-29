<?php

namespace Tests\Feature\Scenario;

use Illuminate\Support\Facades\DB;

class PerformanceIndexesTest extends ScenarioTestCase
{
    public function test_indices_de_performance_existem_sem_duplicar_uniques(): void
    {
        $expected = [
            ['students', ['nompes']],
            ['school_classes', ['school_term_id', 'department_id']],
            ['selections', ['school_term_id', 'sitatl']],
            ['selections', ['school_class_id', 'sitatl']],
            ['selections', ['requisition_id']],
            ['enrollments', ['student_id']],
            ['frequencies', ['school_term_id', 'month', 'registered']],
            ['frequencies', ['school_class_id', 'student_id', 'month']],
            ['instructor_school_class', ['school_class_id', 'instructor_id']],
            ['class_schedule_school_class', ['school_class_id', 'class_schedule_id']],
            ['queue_monitor', ['name']],
            ['queue_monitor', ['progress']],
            ['courses', ['schoolterm_id']],
            ['users', ['name']],
        ];

        foreach ($expected as [$table, $columns]) {
            $this->assertGreaterThanOrEqual(
                1,
                $this->countIndexes($table, $columns),
                'Índice ausente em '.$table.'('.implode(', ', $columns).').'
            );
        }

        // Uniques criados por P0-C05/P1-C03 não podem ter sido duplicados.
        $this->assertSame(1, $this->countIndexes('self_evaluations', ['selection_id']));
        $this->assertSame(1, $this->countIndexes('instructor_evaluations', ['selection_id']));
        $this->assertSame(1, $this->countIndexes('courses', ['student_id', 'schoolterm_id']));
        $this->assertSame(1, $this->countIndexes('users', ['codpes']));
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }

    private function countIndexes(string $table, array $columns): int
    {
        $rows = DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->orderBy('index_name')
            ->orderBy('seq_in_index')
            ->get(['index_name', 'column_name'])
            ->groupBy('index_name')
            ->map(fn ($index) => $index->pluck('column_name')->values()->all());

        return $rows->filter(fn ($existing) => $existing === $columns)->count();
    }
}
