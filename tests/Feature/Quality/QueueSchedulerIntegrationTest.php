<?php

namespace Tests\Feature\Quality;

use App\Enums\SchoolTermStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Scenario\ScenarioTestCase;
use Tests\Support\QueueProbeJob;

class QueueSchedulerIntegrationTest extends ScenarioTestCase
{
    public function test_fila_database_executa_job_real_com_queue_work_once(): void
    {
        config(['queue.default' => 'database']);
        QueueProbeJob::$executions = 0;

        QueueProbeJob::dispatch();

        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])
            ->assertExitCode(0);

        $this->assertSame(1, QueueProbeJob::$executions);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_schedule_run_executa_fechamento_e_heartbeat_reais(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 15, 12, 0));

        try {
            $term = $this->createOpenTerm([
                'finished_at' => now()->subDay()->format('d/m/Y'),
            ]);

            $this->artisan('schedule:run')->assertExitCode(0);

            $this->assertSame(SchoolTermStatus::Encerrado->value, $term->fresh()->status);
            $this->assertFileExists(storage_path('framework/scheduler.last-run'));

            $this->artisan('monitoria:health --scheduler-only')->assertExitCode(0);
        } finally {
            Carbon::setTestNow();
            Queue::clearResolvedInstances();
        }
    }
}
