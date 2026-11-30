<?php

namespace Tests\Feature\Scenario;

use App\Mail\NotifyCertificateRequest;
use App\Models\AuditLog;
use App\Models\CertificateRequest;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Services\AuditLogger;
use App\Services\MailOutboxService;
use Illuminate\Support\Facades\Mail;

class CertificateProtocolTest extends ScenarioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['certificate.secretaria_email' => 'secretaria@ime.usp.br']);

        MailTemplate::create([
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

    public function test_ctn_011_protocolo_unico_bloqueia_novo_pedido_e_permite_reemissao_apos_erro()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $first = CertificateRequest::where('selection_id', $selection->id)->firstOrFail();

        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $first->status);
        $this->assertMatchesRegularExpression('/^\d{8}-[A-Z0-9]{10}$/', $first->protocol);
        $this->assertSame(1, AuditLog::where('action', AuditLogger::CERTIFICATE_REQUESTED)->count());

        // Enquanto o pedido está pendente/enviado, novo POST não cria outro.
        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $this->assertSessionHasWarningContaining('erro ou cancelamento');
        $this->assertSame(1, CertificateRequest::where('selection_id', $selection->id)->count());

        // Falha real de envio transita pendente -> erro.
        $outbox = MailOutbox::findOrFail((int) $first->outbox_id);
        $this->assertSame(1, app(MailOutboxService::class)->markFailed((int) $outbox->id, 'smtp indisponível'));

        $this->assertSame(CertificateRequest::STATUS_ERRO, $first->fresh()->status);

        // Somente após erro é permitido novo pedido, marcado como reemissão.
        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $requests = CertificateRequest::where('selection_id', $selection->id)->orderBy('id')->get();

        $this->assertCount(2, $requests);
        $this->assertCount(2, $requests->pluck('protocol')->unique());
        $this->assertSame(CertificateRequest::STATUS_ERRO, $requests[0]->status);
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $requests[1]->status);
        $this->assertSame($requests[0]->id, $requests[1]->reissued_from_id);
        $this->assertTrue($requests[1]->isReissue());
        $this->assertSame(2, AuditLog::where('action', AuditLogger::CERTIFICATE_REQUESTED)->count());
    }

    public function test_ctn_011_cancelamento_libera_novo_pedido_marcado_como_reemissao()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $first = CertificateRequest::where('selection_id', $selection->id)->firstOrFail();
        $first->update(['status' => CertificateRequest::STATUS_CANCELADO]);

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $second = CertificateRequest::where('selection_id', $selection->id)->latest('id')->firstOrFail();

        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame($first->protocol, $second->protocol);
        $this->assertSame($first->id, $second->reissued_from_id);
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $second->status);
    }

    public function test_ctn_011_status_enviado_somente_apos_evento_real_da_outbox()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $request = CertificateRequest::where('selection_id', $selection->id)->firstOrFail();

        // Enfileirar não é entregar: o pedido continua pendente.
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->status);

        $this->runQueuedOutboxJobs();
        $this->assertSame(CertificateRequest::STATUS_PENDENTE, $request->fresh()->status);

        $this->dispatchOutboxMessageSent((int) $request->outbox_id);

        $this->assertSame(CertificateRequest::STATUS_ENVIADO, $request->fresh()->status);
        $this->assertSame(MailOutbox::STATUS_SENT, MailOutbox::findOrFail((int) $request->outbox_id)->status);
        $this->runQueuedOutboxJobs();
        Mail::assertQueued(NotifyCertificateRequest::class, 1);
    }

    public function test_aluno_nao_baixa_pdf_direto_e_secretaria_gera()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['aluno'])
            ->post('/certificates/'.$selection->id.'/generate')
            ->assertForbidden();
    }
}
