<?php

namespace Tests\Feature\Scenario;

use App\Console\Commands\PruneOperationalDataCommand;
use App\Http\Controllers\MonitorController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
            ['queue_monitor', ['started_at']],
            ['mail_outbox', ['status', 'created_at']],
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

        // Uniques de integridade dos pivôs e da chave lógica de seleção.
        $this->assertSame(1, $this->countIndexes('instructor_school_class', ['instructor_id', 'school_class_id']));
        $this->assertSame(1, $this->countIndexes('class_schedule_school_class', ['class_schedule_id', 'school_class_id']));
        $this->assertSame(1, $this->countIndexes('activity_requisition', ['activity_id', 'requisition_id']));
        $this->assertSame(
            1,
            $this->countIndexes('selections', ['student_id', 'school_class_id', 'school_term_id', 'vigente'])
        );
        $this->assertTrue($this->indexExists('selections', 'selections_student_class_term_unique'));
    }

    public function test_tabela_personal_access_tokens_foi_removida(): void
    {
        // Sem rotas de API/Sanctum, a tabela não tem dono e é removida (ETP-049).
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
    }

    public function test_uniques_compostas_redundantes_foram_removidas(): void
    {
        foreach ([
            ['students', 'students_codpes_nompes_unique', 'students_codpes_unique'],
            ['instructors', 'instructors_codpes_nompes_unique', 'instructors_codpes_unique'],
        ] as [$table, $redundant, $canonical]) {
            $this->assertTrue(
                $this->indexExists($table, $canonical),
                "A unique canônica {$canonical} deveria permanecer em {$table}."
            );
            $this->assertFalse(
                $this->indexExists($table, $redundant),
                "A unique redundante {$redundant} deveria ter sido removida."
            );
            $this->assertSame(
                0,
                $this->countIndexes($table, ['codpes', 'nompes']),
                "{$table} não deve manter índice em (codpes, nompes)."
            );
        }
    }

    public function test_queue_monitor_mantem_dono_explicito_e_retencao(): void
    {
        $this->assertTrue(Schema::hasTable('queue_monitor'));
        $this->assertSame('queue_monitor', config('queue-monitor.table'));
        $this->assertGreaterThan(0, (int) config('queue-monitor.retention_days'));
        $this->assertTrue(class_exists(MonitorController::class));
        $this->assertTrue(class_exists(PruneOperationalDataCommand::class));
    }

    public function test_contrato_de_payload_esta_gravado_no_schema(): void
    {
        foreach ([
            ['audit_logs', 'before'],
            ['audit_logs', 'after'],
            ['mail_outbox', 'payload'],
        ] as [$table, $column]) {
            $comment = (string) DB::table('information_schema.columns')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $table)
                ->where('column_name', $column)
                ->value('column_comment');

            $this->assertStringContainsString(
                'Contrato',
                $comment,
                "A coluna {$table}.{$column} deve carregar o contrato de payload."
            );
        }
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
