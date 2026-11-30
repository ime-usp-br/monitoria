<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\AuditLog;
use App\Models\Instructor;
use App\Models\InstructorEvaluation;
use App\Models\Scholarship;
use App\Models\SelfEvaluation;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\Reports\ReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class PrivacyMinimizationTest extends ScenarioTestCase
{
    public function test_membro_comissao_ve_apenas_inscritos_do_proprio_departamento(): void
    {
        $env = $this->seedEnvironment();
        $otherStudent = $this->createStudent(['nompes' => 'Aluno MAT']);
        $this->createEnrollment([
            'student_id' => $otherStudent->id,
            'school_class_id' => $env['class_mat']->id,
        ]);

        $membro = $this->actingAs($env['membro'])->get('/enrollments/showAll');
        $membro->assertOk();
        $this->assertSame([$env['student']->id], $membro->viewData('alunos')->pluck('id')->values()->all());

        $dual = $this->createStudent(['nompes' => 'Aluno MAC e MAT']);
        $this->createEnrollment(['student_id' => $dual->id, 'school_class_id' => $env['class']->id]);
        $this->createEnrollment(['student_id' => $dual->id, 'school_class_id' => $env['class_mat']->id]);

        $response = $this->actingAs($env['membro'])->get('/enrollments/showAll');
        $response->assertOk();

        $loaded = $response->viewData('alunos')->firstWhere('id', $dual->id);
        $this->assertNotNull($loaded);
        $this->assertSame(
            [$env['class']->id],
            $loaded->enrollments->pluck('school_class_id')->unique()->values()->all()
        );

        foreach ([$env['presidente'], $env['secretaria'], $env['admin']] as $user) {
            $global = $this->actingAs($user)->get('/enrollments/showAll');
            $global->assertOk();
            $this->assertCount(3, $global->viewData('alunos'));
        }
    }

    public function test_membro_comissao_so_baixa_historico_do_proprio_departamento(): void
    {
        $env = $this->seedEnvironment();
        $otherStudent = $this->createStudent(['nompes' => 'Aluno MAT']);
        $this->createEnrollment([
            'student_id' => $otherStudent->id,
            'school_class_id' => $env['class_mat']->id,
        ]);

        $ownRecord = $env['school_record'];
        $otherRecord = $this->createSchoolRecord($otherStudent, $env['term'], 'other.pdf');
        Storage::put($ownRecord->file_path, '%PDF-1.4');
        Storage::put('other.pdf', '%PDF-1.4');

        $this->actingAs($env['membro'])
            ->post('/schoolrecords/download', ['schoolrecord_id' => $ownRecord->id])
            ->assertOk();

        $this->actingAs($env['membro'])
            ->post('/schoolrecords/download', ['schoolrecord_id' => $otherRecord->id])
            ->assertForbidden();

        $this->actingAs($env['secretaria'])
            ->post('/schoolrecords/download', ['schoolrecord_id' => $otherRecord->id])
            ->assertOk();
    }

    public function test_ctn_016_campos_sensiveis_sao_mascarados_para_membro_nao_envolvido(): void
    {
        $env = $this->seedEnvironment();
        $scholarship = Scholarship::first();

        $env['enrollment']->update(['observacoes' => 'Texto livre sensivel do aluno']);
        $env['enrollment']->others_scholarships()->attach($scholarship);

        $env['requisition']->update(['comments' => 'Comentario sensivel do docente']);
        $env['requisition']->others_scholarships()->attach($scholarship);

        $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => SelectionStatus::Desligado->value,
            'motdes' => 'Motivo sensivel de desligamento',
        ]);

        // Membro do mesmo departamento, mas sem vínculo com a turma: need-to-know.
        $masked = $this->actingAs($env['membro'])->get('/selections/'.$env['class']->id.'/enrollments');
        $masked->assertOk();
        $masked->assertDontSee('Texto livre sensivel do aluno');
        $masked->assertDontSee('Comentario sensivel do docente');
        $masked->assertDontSee('Motivo sensivel de desligamento');
        $masked->assertDontSee($scholarship->name);
        $masked->assertSee('***');

        // Membro que é docente responsável pela turma vê o conteúdo.
        $instructorEnvolvido = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $env['class']->instructors()->attach($instructorEnvolvido);
        $membroEnvolvido = $this->createUser('Membro Comissão', ['codpes' => $instructorEnvolvido->codpes]);

        $visible = $this->actingAs($membroEnvolvido)->get('/selections/'.$env['class']->id.'/enrollments');
        $visible->assertOk();
        $visible->assertSee('Texto livre sensivel do aluno');
        $visible->assertSee('Comentario sensivel do docente');
        $visible->assertSee('Motivo sensivel de desligamento');
        $visible->assertSee($scholarship->name);
    }

    public function test_ctn_016_mascaramento_em_inscritos_da_turma_para_membro_nao_envolvido(): void
    {
        $env = $this->seedEnvironment();
        $env['enrollment']->update(['observacoes' => 'Texto livre da inscricao da turma']);

        // Membro do mesmo departamento, mas sem vínculo com a turma: need-to-know.
        $masked = $this->actingAs($env['membro'])
            ->get('/schoolclasses/'.$env['class']->id.'/enrollments');
        $masked->assertOk();
        $masked->assertDontSee('Texto livre da inscricao da turma');
        $masked->assertSee('***');

        // Docente responsável pela turma vê o conteúdo livre.
        $visible = $this->actingAs($env['docente'])
            ->get('/schoolclasses/'.$env['class']->id.'/enrollments');
        $visible->assertOk();
        $visible->assertSee('Texto livre da inscricao da turma');

        // `electedTutors` exige `registrar frequencia`, ausente em Membro:
        // a rota não é superfície de vazamento para não envolvidos.
        $this->actingAs($env['membro'])
            ->get('/schoolclasses/'.$env['class']->id.'/electedTutors')
            ->assertForbidden();
    }

    public function test_ctn_016_bolsas_da_listagem_geral_sao_mascaradas_para_membro_nao_envolvido(): void
    {
        $env = $this->seedEnvironment();
        $scholarship = Scholarship::first();

        $env['enrollment']->others_scholarships()->attach($scholarship);

        $masked = $this->actingAs($env['membro'])->get('/enrollments/showAll?periodoId='.$env['term']->id);
        $masked->assertOk();
        $masked->assertDontSee($scholarship->name);
        $masked->assertSee('***');

        $visible = $this->actingAs($env['secretaria'])->get('/enrollments/showAll?periodoId='.$env['term']->id);
        $visible->assertOk();
        $visible->assertSee($scholarship->name);
    }

    public function test_ctn_015_listagens_de_avaliacoes_respeitam_departamento_do_membro(): void
    {
        $env = $this->seedEnvironment();

        $selectionMac = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $studentMat = $this->createStudent(['nompes' => 'Aluno MAT']);
        $enrollmentMat = $this->createEnrollment([
            'student_id' => $studentMat->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
        $selectionMat = $this->createSelection(['enrollment_id' => $enrollmentMat->id]);

        $selfMac = SelfEvaluation::create([
            'selection_id' => $selectionMac->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'workload' => 1,
        ]);
        $selfMat = SelfEvaluation::create([
            'selection_id' => $selectionMat->id,
            'student_amount' => 2,
            'homework_amount' => 2,
            'workload' => 2,
        ]);

        $ieMac = InstructorEvaluation::create([
            'selection_id' => $selectionMac->id,
            'ease_of_contact' => 0,
            'efficiency' => 0,
            'reliability' => 0,
            'overall' => 0,
        ]);
        $ieMat = InstructorEvaluation::create([
            'selection_id' => $selectionMat->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]);

        $macSelf = $this->actingAs($env['membro'])->get('/selfevaluations');
        $macSelf->assertOk();
        $this->assertSame([$selfMac->id], $macSelf->viewData('ses')->pluck('id')->all());

        $matSelf = $this->actingAs($env['membro_mat'])->get('/selfevaluations');
        $matSelf->assertOk();
        $this->assertSame([$selfMat->id], $matSelf->viewData('ses')->pluck('id')->all());

        $macIe = $this->actingAs($env['membro'])->get('/instructorevaluations');
        $macIe->assertOk();
        $this->assertSame([$ieMac->id], $macIe->viewData('ies')->pluck('id')->all());

        $matIe = $this->actingAs($env['membro_mat'])->get('/instructorevaluations');
        $matIe->assertOk();
        $this->assertSame([$ieMat->id], $matIe->viewData('ies')->pluck('id')->all());
    }

    public function test_dados_sensiveis_foram_removidos_dos_modelos(): void
    {
        $this->assertFalse(method_exists(Student::class, 'getSexo'));
        $this->assertFalse(method_exists(Student::class, 'getTelefonesFromReplicado'));
        $this->assertFalse(method_exists(Instructor::class, 'getSexo'));

        $this->actingAs($this->admin())->get('/')->assertOk();
    }

    public function test_aviso_de_privacidade_aparece_nos_cinco_campos_livres(): void
    {
        $env = $this->seedEnvironment();
        $notice = 'Evite inserir dados médicos';

        $this->actingAs($env['aluno'])
            ->get('/enrollments/create?school_class_id='.$env['class']->id)
            ->assertOk()
            ->assertSee($notice);

        $this->actingAs($env['docente'])
            ->get('/requisitions/create?school_class_id='.$env['class']->id)
            ->assertOk()
            ->assertSee($notice);

        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $self = $this->actingAs($env['aluno'])->get('/selfevaluations/create?selectionID='.$selection->id);
        $self->assertOk();
        $this->assertSame(2, substr_count($self->getContent(), $notice));

        $this->actingAs($env['docente'])
            ->get('/instructorevaluations/create?selectionID='.$selection->id)
            ->assertOk()
            ->assertSee($notice);
    }

    public function test_pagina_de_privacidade_e_canal_do_titular(): void
    {
        $this->get('/privacidade')
            ->assertOk()
            ->assertSee('Aviso de Privacidade')
            ->assertSee('lgpd@usp.br');
    }

    public function test_ctn_018_area_meus_dados_exporta_e_registra_solicitacao(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->get('/meus-dados')
            ->assertOk()
            ->assertSee('Meus Dados');

        $this->actingAs($env['aluno'])
            ->post('/meus-dados/exportacao')
            ->assertOk()
            ->assertHeader('Content-Disposition');

        $this->assertTrue(
            AuditLog::where('action', AuditLogger::PERSONAL_DATA_EXPORTED)->exists()
        );
    }

    public function test_relatorio_interno_nao_expoe_emails(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $data = app(ReportService::class)->forTerm($env['term']);
        $html = view('reports.latex', ['data' => $data])->render();

        $this->assertStringNotContainsString('mailto:', $html);
        $this->assertStringNotContainsString('@monitoria.e2e', $html);
    }

    public function test_headers_de_privacidade_em_respostas_autenticadas(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/');
        $response->assertOk()
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_coordenacao_configuravel_e_sem_assinatura_fixa(): void
    {
        $this->assertNotEmpty(config('certificate.coordination_name'));
        $this->assertNotEmpty(config('certificate.coordination_role'));
        $this->assertFalse(File::exists(storage_path('app/images/ZaraSignature.png')));
    }

    public function test_ctn_017_trilha_de_auditoria_e_anonimizada_sem_perder_o_evento(): void
    {
        $env = $this->seedEnvironment();
        $actor = $env['aluno'];

        $log = AuditLog::record(AuditLogger::SELECTION_CREATED, [
            'actor_id' => $actor->id,
            'actor_codpes' => (string) $actor->codpes,
            'entity_type' => \App\Models\Selection::class,
            'entity_id' => 1,
            'before' => null,
            'after' => [
                'codpes' => (string) $actor->codpes,
                'student' => ['nompes' => 'Aluno Credo', 'email' => 'aluno@ime.usp.br'],
                'recommendations' => ['11111111', '22222222'],
                'comments' => 'texto pessoal',
                'sitatl' => 'Ativo',
            ],
        ]);

        DB::table('audit_logs')->where('id', $log->id)->update([
            'created_at' => now()->subYears(20),
        ]);

        $eventsBefore = AuditLog::where('action', AuditLogger::SELECTION_CREATED)->count();

        $this->artisan('monitoria:purge-personal-data')->assertExitCode(0);

        $fresh = AuditLog::find($log->id);

        $this->assertNotNull($fresh);
        $this->assertSame(AuditLogger::SELECTION_CREATED, $fresh->action);
        $this->assertNull($fresh->actor_id);
        $this->assertSame('', $fresh->actor_codpes);
        $this->assertSame('***', $fresh->after['codpes']);
        $this->assertSame('***', $fresh->after['student']['nompes']);
        $this->assertSame('***', $fresh->after['student']['email']);
        $this->assertSame('***', $fresh->after['comments']);
        $this->assertSame(['***', '***'], $fresh->after['recommendations']);
        $this->assertSame('Ativo', $fresh->after['sitatl']);

        // O evento continua existindo; nada é apagado da trilha.
        $this->assertSame(
            $eventsBefore,
            AuditLog::where('action', AuditLogger::SELECTION_CREATED)->count()
        );
    }
}
