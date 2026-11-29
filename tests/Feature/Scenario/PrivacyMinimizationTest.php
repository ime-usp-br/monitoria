<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Services\Reports\ReportService;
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
}
