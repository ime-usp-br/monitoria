<?php

namespace Tests\Feature\Scenario;

use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyStudentAboutSelectionConfirmation;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifyCertificateRequest;
use App\Jobs\SendMailOutboxMessage;
use App\Models\CertificateRequest;
use App\Models\Frequency;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Models\Selection;
use App\Services\MailOutboxService;
use App\Support\CorrelationId;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;
use Tests\TestHelpers\ReplicadoStubs;

class MailOutboxScenarioTest extends ScenarioTestCase
{
    private function template(string $mailClass, array $attributes = []): MailTemplate
    {
        return MailTemplate::create(array_merge([
            'name' => 'T '.$mailClass.' '.mt_rand(1000, 9999),
            'description' => 'Teste',
            'mail_class' => $mailClass,
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Assunto {{ $student->nompes ?? "aluno" }}',
            'body' => '<p>Corpo {{ $student->nompes ?? "aluno" }}</p>',
        ], $attributes));
    }

    public function test_todos_os_mailables_sao_enfileirados(): void
    {
        foreach ([
            NotifyInstructorAboutAttendanceRecord::class,
            NotifyInstructorAboutEvaluation::class,
            NotifySelectStudent::class,
            NotifyStudentAboutSelectionConfirmation::class,
            NotifyStudentAboutSelfEvaluation::class,
            NotifyInstructorAboutSelectAssistant::class,
            NotifyCertificateRequest::class,
        ] as $class) {
            $this->assertTrue(is_subclass_of($class, ShouldQueue::class), "{$class} não implementa ShouldQueue");
        }
    }

    public function test_queue_registra_caixa_de_saida_e_reenvio_apenas_falhas(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $template = $this->template('NotifySelectStudent');

        Mail::fake();

        $service = app(MailOutboxService::class);
        $queued = $service->queue(new NotifySelectStudent($selection->student, $selection->schoolclass, $template), 'a@ime.usp.br');
        $failed = MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'b@ime.usp.br',
            'payload' => base64_encode(serialize(new NotifySelectStudent($selection->student, $selection->schoolclass, $template))),
            'status' => MailOutbox::STATUS_FAILED,
            'attempts' => 1,
            'error' => 'smtp down',
        ]);

        $this->assertSame(MailOutbox::STATUS_SENDING, $queued->fresh()->status);
        $this->assertSame(2, MailOutbox::count());

        $this->assertSame(1, $service->retryFailed());

        $this->assertSame(MailOutbox::STATUS_SENDING, $failed->fresh()->status);
        $this->assertSame(2, $failed->fresh()->attempts);
        $this->assertNull($failed->fresh()->error);
        $this->assertSame(MailOutbox::STATUS_SENDING, $queued->fresh()->status);

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifySelectStudent::class, 2);
    }

    public function test_reenvio_de_envio_nao_falho_e_rejeitado(): void
    {
        $outbox = MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'c@ime.usp.br',
            'status' => MailOutbox::STATUS_QUEUED,
            'attempts' => 0,
        ]);

        $this->expectException(\InvalidArgumentException::class);
        app(MailOutboxService::class)->retry($outbox);
    }

    public function test_atestado_preenche_outbox_id_e_vinculo_na_caixa_de_saida(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Ativo']);
        $this->template('NotifyCertificateRequest');

        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $request = app(\App\Services\CertificateService::class)->request($selection, $env['secretaria']);

        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->fresh()->status);
        $this->assertNotNull($request->fresh()->outbox_id);

        $outbox = MailOutbox::findOrFail((int) $request->fresh()->outbox_id);
        $this->assertSame($request->id, (int) $outbox->certificate_request_id);
        $this->assertSame(NotifyCertificateRequest::class, $outbox->mailable);

        $this->runQueuedOutboxJobs();
        $this->dispatchOutboxMessageSent((int) $outbox->id);

        $this->assertSame(CertificateRequest::STATUS_ENVIADO, $request->fresh()->status);
        $this->assertSame(MailOutbox::STATUS_SENT, $outbox->fresh()->status);
    }

    public function test_ctn_011_falha_da_outbox_propaga_erro_ao_pedido_de_atestado(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Ativo']);
        $this->template('NotifyCertificateRequest');

        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $request = app(\App\Services\CertificateService::class)->request($selection, $env['secretaria']);
        $outbox = MailOutbox::findOrFail((int) $request->fresh()->outbox_id);

        // Payload inválido em uma linha ainda na fila força a falha real do
        // worker da outbox.
        $outbox->update([
            'payload' => 'payload-invalido',
            'payload_version' => MailOutbox::PAYLOAD_VERSION,
            'status' => MailOutbox::STATUS_QUEUED,
        ]);

        $failed = false;

        try {
            (new SendMailOutboxMessage((int) $outbox->id))->handle(app(MailOutboxService::class));
        } catch (\InvalidArgumentException $exception) {
            $failed = true;
        }

        $this->assertTrue($failed);
        $this->assertSame(MailOutbox::STATUS_FAILED, $outbox->fresh()->status);
        $this->assertSame(CertificateRequest::STATUS_ERRO, $request->fresh()->status);
        $this->assertNotSame(CertificateRequest::STATUS_ENVIADO, $request->fresh()->status);
    }

    public function test_frequencia_e_avaliacao_vai_a_todos_docentes_atuais_somente_com_monitoria_ativa(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $second = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $env['class']->instructors()->attach($second->id);

        $freq = Frequency::create([
            'school_class_id' => $env['class']->id,
            'student_id' => $env['student']->id,
            'month' => 3,
            'registered' => false,
        ]);

        $this->template('NotifyInstructorAboutAttendanceRecord');
        Mail::fake();

        $this->actingAs($env['secretaria'])->from('/emails/attendanceRecords')
            ->post('/emails/triggerAttendanceRecords', ['frequencies_id' => [$freq->id]])
            ->assertRedirect('/emails/attendanceRecords');

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifyInstructorAboutAttendanceRecord::class, 2);

        $selection->update(['sitatl' => 'Desligado']);
        $this->actingAs($env['secretaria'])->from('/emails/attendanceRecords')
            ->post('/emails/triggerAttendanceRecords', ['frequencies_id' => [$freq->id]])
            ->assertRedirect('/emails/attendanceRecords');

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifyInstructorAboutAttendanceRecord::class, 2);
    }

    public function test_avaliacao_do_docente_usa_mailable_correto_no_teste(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $template = $this->template('NotifyInstructorAboutEvaluation', [
            'subject' => 'Avaliação {{ $student->nompes ?? "aluno" }}',
        ]);

        Mail::fake();

        $this->actingAs($this->admin())->from('/mailtemplates')
            ->post('/mailtemplates/test', ['mailtemplate_id' => $template->id, 'email' => 'destino@example.com'])
            ->assertRedirect('/mailtemplates');

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifyInstructorAboutEvaluation::class);
        Mail::assertNotQueued(NotifyStudentAboutSelfEvaluation::class);
    }

    public function test_valida_placeholders_do_catalogo_por_finalidade(): void
    {
        $admin = $this->admin();
        $payload = [
            'name' => 'Template Placeholder',
            'description_and_mail_class' => json_encode(['description' => 'x', 'mail_class' => 'NotifySelectStudent']),
            'subject' => 'Assunto {{ $student->nompes }}',
            'body' => '<p>{{ $student->nompes }}</p>',
            'sending_frequency' => 'Manual',
        ];

        $this->actingAs($admin)->post('/mailtemplates', $payload)->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/mailtemplates', array_merge($payload, [
            'name' => 'Template Invalido',
            'body' => '<p>{{ $foo->bar }}</p>',
        ]))->assertSessionHasErrors('body');
    }

    public function test_dia_31_dispara_no_ultimo_dia_do_mes(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $this->template('NotifySelectStudent', [
            'sending_frequency' => 'Mensal',
            'sending_date' => '31',
            'sending_hour' => '08:00',
            'active' => true,
        ]);

        \Illuminate\Support\Carbon::setTestNow('2026-02-28 08:00:00');
        Mail::fake();

        try {
            app(\App\Console\ScheduledTasks::class)->runScheduledEmails();
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifySelectStudent::class);
    }

    public function test_ctn_039_correlation_id_da_requisicao_chega_ao_job_e_a_outbox(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Ativo']);
        $freq = Frequency::create([
            'school_class_id' => $env['class']->id,
            'student_id' => $env['student']->id,
            'month' => 4,
            'registered' => false,
        ]);
        $this->template('NotifyInstructorAboutAttendanceRecord');

        Mail::fake();

        $correlationId = 'trace-abc12345';

        $this->actingAs($env['secretaria'])
            ->withHeader('X-Request-Id', $correlationId)
            ->from('/emails/attendanceRecords')
            ->post('/emails/triggerAttendanceRecords', ['frequencies_id' => [$freq->id]])
            ->assertRedirect('/emails/attendanceRecords');

        $outbox = MailOutbox::where('correlation_id', $correlationId)->orderBy('id')->first();

        $this->assertNotNull($outbox, 'A linha da outbox deve carregar o correlation_id da requisição.');
        $this->assertSame($correlationId, $outbox->correlation_id);

        // Simula o worker assíncrono relendo a linha persistida: o mesmo
        // correlation_id precisa reaparecer no contexto do job.
        $outbox->update(['status' => MailOutbox::STATUS_QUEUED]);
        CorrelationId::reset();

        (new SendMailOutboxMessage((int) $outbox->id))->handle(app(MailOutboxService::class));

        $this->assertSame(
            $correlationId,
            CorrelationId::current(),
            'O job da outbox deve reaproveitar o correlation_id persistido.'
        );
    }

    public function test_caixa_de_saida_exige_permissao_e_reenvia_somente_falha_pela_interface(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $template = $this->template('NotifySelectStudent');
        $failed = MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'd@ime.usp.br',
            'payload' => base64_encode(serialize(new NotifySelectStudent($selection->student, $selection->schoolclass, $template))),
            'status' => MailOutbox::STATUS_FAILED,
            'attempts' => 1,
        ]);
        $sent = MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'e@ime.usp.br',
            'status' => MailOutbox::STATUS_SENT,
            'attempts' => 1,
            'sent_at' => now(),
        ]);

        $this->actingAs($env['aluno'])->get('/mailoutbox')->assertForbidden();
        $this->actingAs($env['secretaria'])->get('/mailoutbox')->assertOk();

        $this->actingAs($env['secretaria'])
            ->from('/mailoutbox')
            ->patch('/mailoutbox/'.$sent->id.'/retry')
            ->assertRedirect('/mailoutbox');
        $this->assertSessionHasWarningContaining('Somente envios com falha');

        Mail::fake();
        $this->actingAs($env['secretaria'])
            ->from('/mailoutbox')
            ->patch('/mailoutbox/'.$failed->id.'/retry')
            ->assertRedirect('/mailoutbox');

        $this->assertSame(MailOutbox::STATUS_SENDING, $failed->fresh()->status);
        $this->assertSame(MailOutbox::STATUS_SENT, $sent->fresh()->status);
    }

    public function test_payload_da_outbox_nao_executa_classe_arbitraria(): void
    {
        OutboxArbitraryClassProbe::$wokeUp = false;

        $outbox = MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'probe@ime.usp.br',
            'payload' => base64_encode(serialize(new OutboxArbitraryClassProbe())),
            'payload_version' => 0,
            'status' => MailOutbox::STATUS_FAILED,
            'attempts' => 1,
        ]);

        $rejected = false;

        try {
            app(MailOutboxService::class)->restoreMailable($outbox);
        } catch (\InvalidArgumentException) {
            $rejected = true;
        }

        $this->assertTrue($rejected, 'Payload com classe fora da allowlist deve ser rejeitado.');
        $this->assertFalse(OutboxArbitraryClassProbe::$wokeUp, 'A classe arbitrária não pode ser instanciada.');
    }

    public function test_teste_de_modelo_canonicaliza_destinatario_para_o_operador(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $template = $this->template('NotifySelectStudent');
        $operator = $this->admin(['email' => 'operador@example.com']);

        Mail::fake();

        $this->actingAs($operator)->from('/mailtemplates')
            ->post('/mailtemplates/test', [
                'mailtemplate_id' => $template->id,
                'email' => 'atacante@example.com',
            ])
            ->assertRedirect('/mailtemplates');

        $outbox = MailOutbox::latest('id')->firstOrFail();

        $this->assertSame('operador@example.com', $outbox->recipient);
        $this->assertNotSame('atacante@example.com', $outbox->recipient);
    }

    public function test_caixa_de_saida_restringe_detalhe_tecnico_a_perfil_tecnico(): void
    {
        $env = $this->seedEnvironment();
        $operator = $this->createUser('', ['codpes' => '9900001']);
        $operator->givePermissionTo(['Editar E-mails', 'Disparar emails']);

        MailOutbox::create([
            'mailable' => NotifySelectStudent::class,
            'recipient' => 'falha@ime.usp.br',
            'status' => MailOutbox::STATUS_FAILED,
            'attempts' => 1,
            'error' => 'SMTP auth failed https://usuario:senha@smtp.example.test/send?token=segredo',
        ]);

        $this->actingAs($operator)->get('/mailoutbox')
            ->assertOk()
            ->assertSee('Detalhe técnico restrito')
            ->assertDontSee('SMTP auth failed', false)
            ->assertDontSee('token=segredo', false);

        $this->actingAs($env['secretaria'])->get('/mailoutbox')
            ->assertOk()
            ->assertSee('SMTP auth failed', false)
            ->assertDontSee('token=segredo', false)
            ->assertDontSee('usuario:senha@', false);
    }
}

class OutboxArbitraryClassProbe
{
    public static bool $wokeUp = false;

    public function __wakeup(): void
    {
        self::$wokeUp = true;
    }
}
