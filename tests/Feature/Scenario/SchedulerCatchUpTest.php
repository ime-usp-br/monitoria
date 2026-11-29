<?php

namespace Tests\Feature\Scenario;

use App\Console\ScheduledTasks;
use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Services\SchoolTermClosureService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class SchedulerCatchUpTest extends ScenarioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_termo_vencido_ha_dias_e_encerrado_no_proximo_run()
    {
        $env = $this->seedEnvironment();
        $ativo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $otherClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0999',
            'instructors' => [$env['instructor']->id],
        ]);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $otherClass->id]);
        $otherEnrollment = $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $otherClass->id]);
        $desligado = $this->createSelection(['enrollment_id' => $otherEnrollment->id, 'sitatl' => SelectionStatus::Desligado->value]);

        $env['term']->finished_at = now()->subDays(5)->format('d/m/Y');
        $env['term']->save();

        $closed = app(SchoolTermClosureService::class)->closeFinishedTerms();

        $this->assertContains($env['term']->id, $closed);
        $this->assertSame(SchoolTermStatus::Encerrado->value, $env['term']->fresh()->status);
        $this->assertSame(SelectionStatus::Concluido->value, $ativo->fresh()->sitatl);
        $this->assertSame(SelectionStatus::Desligado->value, $desligado->fresh()->sitatl);

        $this->assertSame(1, AuditLog::where('action', AuditLogger::SCHOOL_TERM_UPDATED)->count());
        $this->assertSame(1, AuditLog::where('action', AuditLogger::SELECTION_CONCLUDED)->count());
    }

    public function test_termo_ja_encerrado_nao_e_reprocessado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $env['term']->finished_at = now()->subDay()->format('d/m/Y');
        $env['term']->save();

        app(SchoolTermClosureService::class)->closeFinishedTerms();
        $auditCount = AuditLog::count();

        $closed = app(SchoolTermClosureService::class)->closeFinishedTerms();

        $this->assertSame([], $closed);
        $this->assertSame($auditCount, AuditLog::count());
        $this->assertSame(SelectionStatus::Concluido->value, $selection->fresh()->sitatl);
    }

    public function test_lock_impede_execucao_duplicada_do_agendador()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $env['term']->finished_at = now()->subDay()->format('d/m/Y');
        $env['term']->save();

        $lock = Cache::lock(ScheduledTasks::CLOSE_TERMS_LOCK, 300);
        $this->assertTrue($lock->get());

        try {
            app(ScheduledTasks::class)->closeFinishedTerms();

            $this->assertSame(SchoolTermStatus::EmAndamento->value, $env['term']->fresh()->status);
            $this->assertSame(SelectionStatus::Ativo->value, $selection->fresh()->sitatl);
        } finally {
            $lock->release();
        }

        app(ScheduledTasks::class)->closeFinishedTerms();

        $this->assertSame(SchoolTermStatus::Encerrado->value, $env['term']->fresh()->status);
        $this->assertSame(SelectionStatus::Concluido->value, $selection->fresh()->sitatl);
    }

    public function test_heartbeat_e_gravado_apos_execucao()
    {
        $this->seedEnvironment();

        @unlink(storage_path('framework/scheduler.last-run'));

        app(ScheduledTasks::class)->closeFinishedTerms();

        $this->assertFileExists(storage_path('framework/scheduler.last-run'));
    }
}
