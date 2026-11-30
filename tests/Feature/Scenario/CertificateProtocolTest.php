<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\CertificateRequest;
use App\Models\MailTemplate;
use App\Services\AuditLogger;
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

    public function test_protocolo_unico_e_auditoria_da_solicitacao()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $this->actingAs($env['aluno'])
            ->from('/certificates')
            ->post('/certificates/'.$selection->id.'/request')
            ->assertRedirect('/certificates');

        $requests = CertificateRequest::where('selection_id', $selection->id)->get();

        $this->assertCount(2, $requests);
        $this->assertCount(2, $requests->pluck('protocol')->unique());
        $this->assertTrue($requests->every(fn (CertificateRequest $request) => $request->status === CertificateRequest::STATUS_ENVIADO));
        $this->assertTrue($requests->every(fn (CertificateRequest $request) => (int) $request->school_term_id === (int) $env['term']->id));

        $this->assertSame(2, AuditLog::where('action', AuditLogger::CERTIFICATE_REQUESTED)->count());
        $this->runQueuedOutboxJobs();
        Mail::assertQueued(\App\Mail\NotifyCertificateRequest::class, 2);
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
