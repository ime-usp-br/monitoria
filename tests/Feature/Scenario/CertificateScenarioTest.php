<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\CertificateRequest;
use App\Models\Frequency;
use App\Models\Selection;
use App\Models\Student;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Mail\NotifyCertificateRequest;
use App\Services\AuditLogger;
use App\Services\MailOutboxService;
use Illuminate\Support\Facades\Mail;
use Mockery;

class CertificateScenarioTest extends ScenarioTestCase
{
    protected function envWithSelections(): array
    {
        $env = $this->seedEnvironment();
        $activeSelection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $concludedSelection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Concluido']);
        $desligadoSelection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Desligado']);

        $this->createFrequency([
            'selection_id' => $concludedSelection->id,
            'month' => 6,
            'registered' => true,
        ]);

        return compact('env', 'activeSelection', 'concludedSelection', 'desligadoSelection');
    }

    public function test_cen_certificate_001_index_secretaria_admin_lista_todas_as_selecoes_nao_desligado()
    {
        $fixture = $this->envWithSelections();
        $env = $fixture['env'];

        foreach (['secretaria', 'admin'] as $role) {
            $resp = $this->actingAs($env[$role])->get('/certificates');
            $resp->assertOk();
            $ids = $resp->viewData('selections')->pluck('id')->all();
            $this->assertContains($fixture['activeSelection']->id, $ids);
            $this->assertContains($fixture['concludedSelection']->id, $ids);
            $this->assertNotContains($fixture['desligadoSelection']->id, $ids);
        }
    }

    public function test_cen_certificate_002_index_aluno_lista_apenas_as_proprias_selecoes()
    {
        $env = $this->seedEnvironment();

        $mySelection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $otherStudent = $this->createStudent(['nompes' => 'Outro Aluno']);
        $otherClass = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $otherClass->id]);
        $otherEnrollment = $this->createEnrollment(['student_id' => $otherStudent->id, 'school_class_id' => $otherClass->id]);
        $this->createSelection(['enrollment_id' => $otherEnrollment->id]);

        $resp = $this->actingAs($env['aluno'])->get('/certificates');
        $resp->assertOk();
        $ids = $resp->viewData('selections')->pluck('id')->all();
        $this->assertContains($mySelection->id, $ids);
        $this->assertNotContains(Selection::where('student_id', $otherStudent->id)->first()->id, $ids);
    }

    public function test_cen_certificate_003_index_exige_papel_aluno_ou_historico_de_selecao()
    {
        $this->createOpenTerm();
        $semSelecao = $this->createUser('');

        $this->actingAs($semSelecao)->get('/certificates')->assertForbidden();
    }

    public function test_cen_certificate_004_index_vazio_exibe_aviso_de_nenhuma_monitoria()
    {
        $this->createOpenTerm();
        $alunoSemMonitoria = $this->aluno();

        $this->from('/')->actingAs($alunoSemMonitoria)->get('/certificates')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('nenhuma monitoria');
    }

    public function test_cen_certificate_005_request_exige_propriedade_e_generate_exige_secretaria()
    {
        $fixture = $this->envWithSelections();

        $otherStudent = $this->createStudent(['nompes' => 'Outro Aluno']);
        $otherClass = $this->createSchoolClass(['school_term_id' => $fixture['env']['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $fixture['env']['instructor']->id, 'school_class_id' => $otherClass->id]);
        $otherEnrollment = $this->createEnrollment(['student_id' => $otherStudent->id, 'school_class_id' => $otherClass->id]);
        $otherSelection = $this->createSelection(['enrollment_id' => $otherEnrollment->id]);

        $this->makeCertificateTemplate();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$otherSelection->id.'/request')
            ->assertForbidden();

        $this->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$otherSelection->id.'/generate')
            ->assertForbidden();

        $this->mockLaraTeX();
        $this->actingAs($fixture['env']['secretaria'])
            ->post('/certificates/'.$otherSelection->id.'/generate')
            ->assertOk();
    }

    public function test_cen_certificate_006_generate_para_selecao_concluido_renderiza_atestado()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        $this->mockLaraTeX();

        $resp = $this->actingAs($fixture['env']['secretaria'])->post('/certificates/'.$concluded->id.'/generate');
        $resp->assertOk();
    }

    public function test_cen_certificate_007_generate_para_selecao_ativo_renderiza_atestado()
    {
        $fixture = $this->envWithSelections();
        $active = $fixture['activeSelection'];

        $this->mockLaraTeX();

        $resp = $this->actingAs($fixture['env']['secretaria'])->post('/certificates/'.$active->id.'/generate');
        $resp->assertOk();
    }

    public function test_cen_certificate_008_aluno_solicita_atestado_e_notifica_secretaria_com_protocolo()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        $this->makeCertificateTemplate();

        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $resp = $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request');

        $resp->assertRedirect('/certificates');
        $this->assertStringContainsString('Atestado de Monitoria', (string) $this->app['session']->get('alert-info'));

        $request = CertificateRequest::where('selection_id', $concluded->id)->firstOrFail();
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->status);

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifyCertificateRequest::class, 1);

        // O status só vira `enviado` quando o evento real de envio fecha a
        // outbox (RGN-009 / CTN-011).
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->fresh()->status);
        $this->dispatchOutboxMessageSent((int) $request->outbox_id);

        $request->refresh();
        $this->assertSame(CertificateRequest::STATUS_ENVIADO, $request->status);
        $this->assertMatchesRegularExpression('/^\d{8}-[A-Z0-9]{10}$/', $request->protocol);
    }

    public function test_ctn_011_falha_de_envio_nao_deixa_pedido_enviado_e_libera_reemissao()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        $this->makeCertificateTemplate();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request')
            ->assertRedirect('/certificates');

        $request = CertificateRequest::where('selection_id', $concluded->id)->firstOrFail();
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->status);

        $outbox = MailOutbox::findOrFail((int) $request->outbox_id);
        app(MailOutboxService::class)->markFailed((int) $outbox->id, 'smtp indisponível');

        $request->refresh();
        $this->assertSame(CertificateRequest::STATUS_ERRO, $request->status);
        $this->assertNotSame(CertificateRequest::STATUS_ENVIADO, $request->status);

        $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request')
            ->assertRedirect('/certificates');

        $reissue = CertificateRequest::where('selection_id', $concluded->id)->latest('id')->firstOrFail();

        $this->assertSame(2, CertificateRequest::where('selection_id', $concluded->id)->count());
        $this->assertSame($request->id, $reissue->reissued_from_id);
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $reissue->status);
    }

    public function test_cen_certificate_009_email_de_secretaria_vazio_falha_explicitamente()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        $this->makeCertificateTemplate();

        config(['certificate.secretaria_email' => '']);
        Mail::fake();

        $resp = $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request');

        $resp->assertRedirect('/certificates');
        $this->assertSessionHasWarningContaining('CERTIFICATE_SECRETARIA_EMAIL');
        Mail::assertNothingQueued();
        $this->assertSame(0, CertificateRequest::count());
    }

    public function test_cen_certificate_010_sem_template_ativo_nao_envia_e_avisa()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request')
            ->assertRedirect('/certificates');
        $this->assertSessionHasWarningContaining('modelo de e-mail ativo');
        Mail::assertNothingQueued();
        $this->assertSame(0, CertificateRequest::count());
    }

    public function test_cen_certificate_011_concluido_sem_frequencia_registrada_nao_emite()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Concluido',
        ]);

        $this->makeCertificateTemplate();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->from('/certificates')->actingAs($env['aluno'])
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $this->assertSessionHasWarningContaining('frequência');
        Mail::assertNothingQueued();
        $this->assertSame(0, CertificateRequest::where('selection_id', $selection->id)->count());
    }

    public function test_cen_certificate_012_estados_inelegiveis_retornam_motivo_claro()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Desligado',
        ]);

        $this->mockLaraTeX();

        $this->from('/certificates')->actingAs($env['secretaria'])
            ->post('/certificates/'.$selection->id.'/generate')
            ->assertRedirect('/certificates');

        $this->assertSessionHasWarningContaining('Desligado');
    }

    public function test_ctn_010_pedido_de_atestado_congela_docente_e_snapshot_apos_transferencia()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];
        $original = $fixture['env']['instructor'];

        $this->makeCertificateTemplate();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request')
            ->assertRedirect('/certificates');

        $request = CertificateRequest::where('selection_id', $concluded->id)->firstOrFail();

        $this->assertSame((int) $original->id, (int) $request->instructor_id);
        $this->assertSame($original->nome_exibicao, $request->instructor_name_snapshot);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $request->instructor_role_snapshot);

        $audit = AuditLog::where('action', AuditLogger::CERTIFICATE_REQUESTED)
            ->where('entity_id', $request->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame((int) $original->id, (int) $audit->after['instructor_id']);
        $this->assertSame($original->nome_exibicao, $audit->after['instructor_name_snapshot']);

        $newInstructor = $this->createInstructor([
            'department_id' => $fixture['env']['department_mac']->id,
            'nompes' => 'Novo Professor',
        ]);

        $this->actingAs($fixture['env']['secretaria'])
            ->patch('/requisitions/'.$concluded->requisition_id.'/transfer', ['instructor_id' => $newInstructor->id])
            ->assertRedirect();

        $request->refresh();
        $this->assertSame((int) $original->id, (int) $request->instructor_id);
        $this->assertSame($original->nome_exibicao, $request->instructor_name_snapshot);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $request->instructor_role_snapshot);
        $this->assertSame((int) $original->id, (int) $concluded->fresh()->instructor_id);

        $audit->refresh();
        $this->assertSame((int) $original->id, $audit->after['instructor_id']);
    }

    public function test_fis_001_pedido_de_atestado_sem_docente_responsavel_falha_fechado()
    {
        $fixture = $this->envWithSelections();
        $concluded = $fixture['concludedSelection'];

        $this->clearResponsibleInstructor($concluded);

        $this->makeCertificateTemplate();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);
        Mail::fake();

        $this->from('/certificates')->actingAs($fixture['env']['aluno'])
            ->post('/certificates/'.$concluded->id.'/request')
            ->assertRedirect('/certificates');

        $this->assertSessionHasWarningContaining('docente responsável');
        $this->assertSame(0, CertificateRequest::where('selection_id', $concluded->id)->count());
        Mail::assertNothingQueued();
    }


    protected function makeCertificateTemplate(): MailTemplate
    {
        return MailTemplate::create([
            'name' => 'Template NotifyCertificateRequest',
            'description' => 'desc',
            'mail_class' => 'NotifyCertificateRequest',
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Solicitação de Atestado - {{ student.nompes }}',
            'body' => '<p>Corpo do atestado</p>',
        ]);
    }

    protected function mockLaraTeX(): void
    {
        $laratex = Mockery::mock('overload:Ismaelw\LaraTeX\LaraTeX');
        $laratex->shouldReceive('with')->andReturnSelf();
        $laratex->shouldReceive('savePdf')->andReturnUsing(function (string $path): bool {
            file_put_contents($path, '%PDF-1.4 atestado-fake');

            return true;
        });
        $laratex->shouldReceive('download')->andReturn(response('atestado-pdf-fake'));
    }
}
