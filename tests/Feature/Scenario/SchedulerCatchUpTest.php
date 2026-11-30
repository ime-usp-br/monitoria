<?php

namespace Tests\Feature\Scenario;

use App\Console\ScheduledTasks;
use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyTechnicalAlert;
use App\Models\AuditLog;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Models\ScheduledEmailDispatch;
use App\Services\AuditLogger;
use App\Services\HealthCheckService;
use App\Services\SchoolTermClosureService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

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

    /**
     * CTN-039/CTN-038 — o disparo agendado processa em lotes com teto e a
     * reexecução do mesmo disparo não duplica envios.
     */
    public function test_ctn_039_disparo_agendado_respeita_teto_de_lote_e_nao_duplica()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $secondClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0606',
            'instructors' => [$env['instructor']->id],
        ]);
        $secondEnrollment = $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $secondClass->id,
        ]);
        $this->createSelection(['enrollment_id' => $secondEnrollment->id]);

        $template = MailTemplate::create([
            'name' => 'Agendado CTN-039',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Única',
            'sending_date' => now()->format('d/m/Y'),
            'sending_hour' => now()->format('H:i'),
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        config(['queue.batch.max_per_dispatch' => 1]);

        $tasks = app(ScheduledTasks::class);
        $tasks->sendEmail($template);

        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());

        // Com teto maior, a segunda execução completa o lote sem reenviar o
        // destinatário já enfileirado (idempotência por seleção + janela).
        config(['queue.batch.max_per_dispatch' => 10]);
        $tasks->sendEmail($template);

        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
    }

    /**
     * FIS-002 — um disparo agendado truncado no teto é retomado nas execuções
     * seguintes dentro da mesma janela de idempotência, sem perder
     * destinatários nem duplicar envios.
     */
    public function test_fis_002_disparo_agendado_truncado_e_retomado_na_mesma_janela()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $secondClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0707',
            'instructors' => [$env['instructor']->id],
        ]);
        $secondEnrollment = $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $secondClass->id,
        ]);
        $this->createSelection(['enrollment_id' => $secondEnrollment->id]);

        MailTemplate::create([
            'name' => 'Agendado FIS-002',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Única',
            'sending_date' => now()->format('d/m/Y'),
            'sending_hour' => now()->format('H:i'),
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        config(['queue.batch.max_per_dispatch' => 1]);

        $tasks = app(ScheduledTasks::class);

        // Primeira execução trunca no teto (1 destinatário e pendência marcada).
        $tasks->runScheduledEmails();
        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());

        // Mesma janela: o scheduler continua e entrega o destino restante.
        $tasks->runScheduledEmails();
        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->count());

        // Sem restantes, a pendência é limpa e nada é duplicado.
        $tasks->runScheduledEmails();
        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
    }

    /**
     * FIS-001/FIS-002 — um disparo `Mensal` truncado no dia 31 é retomado
     * depois da virada do mês; a janela de idempotência vem do período do
     * disparo (não de `now()`), então os destinatários já enfileirados não
     * são duplicados na retomada.
     */
    public function test_fis_001_retomada_mensal_cruza_virada_de_mes_sem_duplicar()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $secondClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0808',
            'instructors' => [$env['instructor']->id],
        ]);
        $secondEnrollment = $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $secondClass->id,
        ]);
        $this->createSelection(['enrollment_id' => $secondEnrollment->id]);

        MailTemplate::create([
            'name' => 'Agendado FIS-001 mensal',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Mensal',
            'sending_date' => '31',
            'sending_hour' => '23:59',
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        $tasks = app(ScheduledTasks::class);

        // Disparo truncado às 23:59 do dia 31/12 (1 de 2 destinatários).
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 59, 0, config('app.timezone')));
        config(['queue.batch.max_per_dispatch' => 1]);
        $tasks->runScheduledEmails();

        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertDatabaseHas('scheduled_email_dispatches', [
            'period_key' => 'monthly:2026-12',
            'status' => ScheduledEmailDispatch::STATUS_PENDING,
        ]);

        // Retomada já no mês seguinte: apenas o destinatário restante entra.
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 5, 0, config('app.timezone')));
        config(['queue.batch.max_per_dispatch' => 10]);
        $tasks->runScheduledEmails();

        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->distinct('idempotency_key')->count('idempotency_key'));
        $this->assertDatabaseHas('scheduled_email_dispatches', [
            'period_key' => 'monthly:2026-12',
            'status' => ScheduledEmailDispatch::STATUS_COMPLETED,
        ]);
    }

    /**
     * FIS-001/FIS-002 — a mesma regressão para a frequência por período de
     * avaliação (janela `Y-m-d`): truncamento antes da meia-noite e retomada
     * no dia seguinte sem recriar linhas na outbox.
     */
    public function test_fis_001_retomada_por_periodo_de_avaliacao_cruza_virada_de_dia_sem_duplicar()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $secondClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0909',
            'instructors' => [$env['instructor']->id],
        ]);
        $secondEnrollment = $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $secondClass->id,
        ]);
        $this->createSelection(['enrollment_id' => $secondEnrollment->id]);

        // Ocorrência nominal: 1 dia após o início da avaliação (30/12) às 23:59.
        $env['term']->start_date_evaluations = '30/12/2026';
        $env['term']->save();

        MailTemplate::create([
            'name' => 'Agendado FIS-001 avaliação',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Inicio do período de avaliação',
            'sending_date' => '1',
            'sending_hour' => '23:59',
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        $tasks = app(ScheduledTasks::class);

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 59, 0, config('app.timezone')));
        config(['queue.batch.max_per_dispatch' => 1]);
        $tasks->runScheduledEmails();

        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertDatabaseHas('scheduled_email_dispatches', [
            'period_key' => '2026-12-31',
            'status' => ScheduledEmailDispatch::STATUS_PENDING,
        ]);

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 5, 0, config('app.timezone')));
        config(['queue.batch.max_per_dispatch' => 10]);
        $tasks->runScheduledEmails();

        $this->assertSame(2, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertDatabaseHas('scheduled_email_dispatches', [
            'period_key' => '2026-12-31',
            'status' => ScheduledEmailDispatch::STATUS_COMPLETED,
        ]);
    }

    /**
     * FIS-003 — uma execução já persistida para o mesmo template/período
     * (estado após a corrida entre dois escritores) é reaproveitada: o disparo
     * não duplica a execução nem aborta.
     */
    public function test_fis_003_execucao_concorrente_existente_e_reaproveitada()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $template = MailTemplate::create([
            'name' => 'Agendado FIS-003',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Única',
            'sending_date' => now()->format('d/m/Y'),
            'sending_hour' => now()->format('H:i'),
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        // Linha que o escritor vencedor da corrida já persistiu.
        ScheduledEmailDispatch::create([
            'mail_template_id' => $template->id,
            'period_key' => 'once',
            'status' => ScheduledEmailDispatch::STATUS_PENDING,
            'scheduled_for' => now(),
            'queued_count' => 0,
        ]);

        $tasks = app(ScheduledTasks::class);
        $tasks->sendEmail($template);

        $this->assertSame(1, ScheduledEmailDispatch::where('mail_template_id', $template->id)->count());
        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
    }

    /**
     * CTN-039/DTC-007 — ocorrência perdida durante a parada do scheduler é
     * recuperada na execução seguinte, uma única vez, e a conclusão fica
     * persistida mesmo após reinício.
     */
    public function test_ctn_039_email_perdido_e_recuperado_sem_duplicar()
    {
        Mail::fake();

        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $template = MailTemplate::create([
            'name' => 'Agendado catch-up',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Única',
            'sending_date' => '10/12/2026',
            'sending_hour' => '12:00',
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        // O minuto exato do disparo (12:00) passou sem execução do scheduler.
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 2, 0, config('app.timezone')));

        $tasks = app(ScheduledTasks::class);
        $tasks->runScheduledEmails();

        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertDatabaseHas('scheduled_email_dispatches', [
            'mail_template_id' => $template->id,
            'period_key' => 'once',
            'status' => ScheduledEmailDispatch::STATUS_COMPLETED,
        ]);

        // Nova execução (equivalente a restart do container) não duplica.
        $tasks->runScheduledEmails();

        $this->assertSame(1, MailOutbox::where('mailable', NotifySelectStudent::class)->count());
        $this->assertSame(1, ScheduledEmailDispatch::where('mail_template_id', $template->id)->count());
    }

    /**
     * CTN-039/DTC-007 — o agente externo detecta o scheduler parado na
     * primeira execução perdida, e o alerta não é agendado pelo próprio
     * scheduler.
     */
    public function test_ctn_039_scheduler_parado_e_detectado_no_primeiro_minuto_por_agente_externo()
    {
        $this->assertLessThanOrEqual(
            120,
            (int) config('monitoria.health.alerts_scheduler_max_age_seconds'),
            'O limiar do dead-man\'s switch deve ser de minutos, não de horas.'
        );

        $path = HealthCheckService::heartbeatPath();
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, now()->toIso8601String());
        touch($path, time() - 95);

        try {
            $this->artisan('monitoria:alerts', [
                '--scheduler-only' => true,
                '--dry-run' => true,
            ])
                ->expectsOutputToContain('heartbeat há')
                ->assertExitCode(1);
        } finally {
            @unlink($path);
        }

        $this->artisan('schedule:list')
            ->doesntExpectOutputToContain('monitoria:alerts')
            ->assertExitCode(0);
    }
}
