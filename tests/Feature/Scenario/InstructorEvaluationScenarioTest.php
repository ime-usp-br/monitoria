<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\InstructorEvaluation;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Services\AuditLogger;
use App\Support\PublicLink;

class InstructorEvaluationScenarioTest extends ScenarioTestCase
{
    protected function envWithSelection(bool $evaluationWindowActive = true): array
    {
        $env = $this->seedEnvironment();

        if (! $evaluationWindowActive) {
            $env['term']->update([
                'start_date_evaluations' => now()->subDays(30)->format('d/m/Y'),
                'end_date_evaluations' => now()->subDays(20)->format('d/m/Y'),
            ]);
        }

        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        return ['env' => $env, 'selection' => $selection];
    }

    private function signedCreateUrl($selection): string
    {
        return PublicLink::instructorEvaluationCreate($selection);
    }

    private function payload($selection, ?string $comments = null): array
    {
        return [
            'selection_id' => $selection->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
            'comments' => $comments,
        ];
    }

    public function test_cen_inseval_001_index_exige_permissao_visualizar_avaliacoes_dos_docentes()
    {
        $this->createOpenTerm();
        $docente = $this->docente();

        $this->actingAs($docente)->get('/instructorevaluations')->assertForbidden();
    }

    public function test_cen_inseval_002_instructor_index_lista_selecoes_do_docente_autenticado()
    {
        $env = $this->seedEnvironment();
        $mySelection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $outroInstructor = $this->createInstructor(['nompes' => 'Outro Professor']);
        $outroDocente = $this->docente(['codpes' => $outroInstructor->codpes], $outroInstructor);
        $outroClass = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202', 'instructors' => [$outroInstructor->id]]);
        $this->createRequisition(['instructor_id' => $outroInstructor->id, 'school_class_id' => $outroClass->id]);
        $outroStudent = $this->createStudent(['nompes' => 'Outro Aluno']);
        $outroEnrollment = $this->createEnrollment(['student_id' => $outroStudent->id, 'school_class_id' => $outroClass->id]);
        $outroSelection = $this->createSelection(['enrollment_id' => $outroEnrollment->id]);

        $resp = $this->actingAs($env['docente'])->get('/instructors/evaluations');
        $resp->assertOk();

        $ids = $resp->viewData('selections')->pluck('id')->all();
        $this->assertContains($mySelection->id, $ids);
        $this->assertNotContains($outroSelection->id, $ids);
    }

    public function test_cen_inseval_003_create_por_url_assinada_ou_docente_instrutor()
    {
        $fixture = $this->envWithSelection();

        // docente instrutor autenticado
        $this->actingAs($fixture['env']['docente'])
            ->get('/instructorevaluations/create?selectionID='.$fixture['selection']->id)
            ->assertOk();

        // url assinada sem autenticação
        $this->get($this->signedCreateUrl($fixture['selection']))->assertOk();
    }

    public function test_cen_inseval_004_create_fora_da_janela_de_avaliacao_bloqueia()
    {
        $fixture = $this->envWithSelection(false);

        $this->from('/')->get($this->signedCreateUrl($fixture['selection']))->assertRedirect('/');
        $this->assertSessionHasWarningContaining('avaliação encerrado');
    }

    public function test_cen_inseval_005_create_por_docente_nao_instrutor_e_negado()
    {
        $fixture = $this->envWithSelection();

        $outroInstructor = $this->createInstructor(['nompes' => 'Outro Professor']);
        $outroDocente = $this->docente(['codpes' => $outroInstructor->codpes], $outroInstructor);

        $this->from('/')->actingAs($outroDocente)
            ->get('/instructorevaluations/create?selectionID='.$fixture['selection']->id)
            ->assertRedirect('/');
        $this->assertSessionHasWarningContaining('responsabilidade');
    }

    public function test_cen_inseval_006_store_persiste_avaliacao_via_update_or_create()
    {
        $fixture = $this->envWithSelection();

        $this->actingAs($fixture['env']['docente'])->from('/instructors/evaluations')
            ->post('/instructorevaluations', $this->payload($fixture['selection']))
            ->assertRedirect(route('instructorevaluations.instructorIndex'));

        $this->assertSame(1, InstructorEvaluation::where('selection_id', $fixture['selection']->id)->count());

        // novo envio atualiza o mesmo registro
        $this->actingAs($fixture['env']['docente'])->from('/instructors/evaluations')
            ->post('/instructorevaluations', $this->payload($fixture['selection'], 'comentario novo'))
            ->assertRedirect(route('instructorevaluations.instructorIndex'));

        $this->assertSame(1, InstructorEvaluation::where('selection_id', $fixture['selection']->id)->count());
        $this->assertSame('comentario novo', InstructorEvaluation::where('selection_id', $fixture['selection']->id)->first()->comments);
    }

    public function test_cen_inseval_007_store_por_link_assinado_e_uso_unico()
    {
        $fixture = $this->envWithSelection();
        $selection = $fixture['selection'];

        $storeUrl = PublicLink::instructorEvaluationStore($selection);

        $this->post($storeUrl, $this->payload($selection))->assertRedirect('/');
        $this->assertSame(1, InstructorEvaluation::where('selection_id', $selection->id)->count());

        $this->post($storeUrl, $this->payload($selection, 'segundo'))->assertRedirect('/');
        $this->assertSame(1, InstructorEvaluation::where('selection_id', $selection->id)->count());
        $this->assertSessionHasWarningContaining('já foi enviada');

        $this->post('/instructorevaluations', $this->payload($selection))->assertForbidden();
    }

    public function test_cen_inseval_008_validacao_do_store()
    {
        $fixture = $this->envWithSelection();
        $selection = $fixture['selection'];

        $cases = [
            'ease_invalido' => ['ease_of_contact' => 5],
            'efficiency_invalido' => ['efficiency' => -1],
            'reliability_invalido' => ['reliability' => 'x'],
            'overall_invalido' => ['overall' => 3],
            'comments_excede_65536' => ['comments' => str_repeat('a', 66000)],
        ];

        foreach ($cases as $key => $overrides) {
            $this->actingAs($fixture['env']['docente'])
                ->post('/instructorevaluations', array_merge($this->payload($selection), $overrides))
                ->assertSessionHasErrors();
        }
    }

    public function test_cen_inseval_009_show_restringe_ao_instrutor_dono_ou_permissao()
    {
        $fixture = $this->envWithSelection();
        $ie = InstructorEvaluation::create([
            'selection_id' => $fixture['selection']->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]);

        // instrutor dono
        $this->actingAs($fixture['env']['docente'])->get('/instructorevaluations/'.$ie->id)->assertOk();
        // quem tem a permissão
        $this->actingAs($fixture['env']['secretaria'])->get('/instructorevaluations/'.$ie->id)->assertOk();

        // terceiro sem permissão
        $semPermissao = $this->createUser('');
        $this->actingAs($semPermissao)->get('/instructorevaluations/'.$ie->id)->assertForbidden();
    }

    public function test_cen_inseval_009b_show_escapa_comentarios()
    {
        $fixture = $this->envWithSelection();
        $ie = InstructorEvaluation::create([
            'selection_id' => $fixture['selection']->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
            'comments' => '<script>alert(1)</script>',
        ]);

        $this->actingAs($fixture['env']['secretaria'])
            ->get('/instructorevaluations/'.$ie->id)
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_cen_inseval_010_edit_update_restrito_ao_instrutor_dono()
    {
        $fixture = $this->envWithSelection();
        $ie = InstructorEvaluation::create([
            'selection_id' => $fixture['selection']->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]);

        // não-instrutor não pode editar
        $outroInstructor = $this->createInstructor(['nompes' => 'Outro Professor']);
        $outroDocente = $this->docente(['codpes' => $outroInstructor->codpes], $outroInstructor);
        $this->from('/')->actingAs($outroDocente)->get('/instructorevaluations/'.$ie->id.'/edit')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('responsabilidade');

        // instrutor dono atualiza
        $this->actingAs($fixture['env']['docente'])->from('/instructors/evaluations')
            ->put('/instructorevaluations/'.$ie->id, [
                'ease_of_contact' => 0,
                'efficiency' => 2,
                'reliability' => 1,
                'overall' => 0,
            ])
            ->assertRedirect(route('instructorevaluations.instructorIndex'));

        $this->assertSame(0, (int) $ie->fresh()->ease_of_contact);
    }

    public function test_ctn_011_edicao_fora_do_prazo_exige_justificativa_e_auditoria_da_secretaria()
    {
        $fixture = $this->envWithSelection(false);
        $selection = $fixture['selection'];
        $snapshot = $selection->responsibleInstructorSnapshot();

        $ie = InstructorEvaluation::create(array_merge($snapshot, [
            'selection_id' => $selection->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]));

        $payload = ['ease_of_contact' => 0, 'efficiency' => 2, 'reliability' => 1, 'overall' => 0];

        // O autor não edita fora do prazo.
        $this->from('/instructors/evaluations')->actingAs($fixture['env']['docente'])
            ->put('/instructorevaluations/'.$ie->id, $payload)
            ->assertSessionHasErrors('evaluation');
        $this->assertSame(1, (int) $ie->fresh()->ease_of_contact);

        // A Secretaria precisa de justificativa.
        $this->from('/instructorevaluations')->actingAs($fixture['env']['secretaria'])
            ->put('/instructorevaluations/'.$ie->id, $payload)
            ->assertSessionHasErrors('justificativa');
        $this->assertSame(1, (int) $ie->fresh()->ease_of_contact);

        // Com justificativa, edita e registra a trilha.
        $justification = 'Correção solicitada pelo docente após o prazo.';

        $this->actingAs($fixture['env']['secretaria'])
            ->put('/instructorevaluations/'.$ie->id, array_merge($payload, ['justificativa' => $justification]))
            ->assertRedirect(route('instructorevaluations.index'));

        $this->assertSame(0, (int) $ie->fresh()->ease_of_contact);

        $log = AuditLog::where('action', AuditLogger::EVALUATION_EDITED_AFTER_DEADLINE)->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame($justification, $log->after['justification']);
        $this->assertTrue($log->after['deadline_override']);
        $this->assertSame((int) $ie->id, (int) $log->entity_id);
    }

    public function test_ctn_010_avaliacao_congela_docente_e_snapshot_apos_transferencia()
    {
        $fixture = $this->envWithSelection();
        $selection = $fixture['selection'];
        $original = $fixture['env']['instructor'];

        $this->actingAs($fixture['env']['docente'])->from('/instructors/evaluations')
            ->post('/instructorevaluations', $this->payload($selection))
            ->assertRedirect(route('instructorevaluations.instructorIndex'));

        $evaluation = InstructorEvaluation::where('selection_id', $selection->id)->firstOrFail();

        $this->assertSame((int) $original->id, (int) $evaluation->instructor_id);
        $this->assertSame($original->nome_exibicao, $evaluation->instructor_name_snapshot);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $evaluation->instructor_role_snapshot);
        $this->assertSame((int) $original->id, (int) $selection->fresh()->instructor_id);

        $audit = AuditLog::where('action', AuditLogger::INSTRUCTOR_EVALUATION_SUBMITTED)
            ->where('entity_id', $evaluation->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame((int) $original->id, (int) $audit->after['instructor_id']);
        $this->assertSame($original->nome_exibicao, $audit->after['instructor_name_snapshot']);

        $newInstructor = $this->createInstructor([
            'department_id' => $fixture['env']['department_mac']->id,
            'nompes' => 'Novo Professor',
        ]);

        $this->actingAs($fixture['env']['secretaria'])
            ->patch('/requisitions/'.$selection->requisition_id.'/transfer', ['instructor_id' => $newInstructor->id])
            ->assertRedirect();

        $evaluation->refresh();
        $this->assertSame((int) $original->id, (int) $evaluation->instructor_id);
        $this->assertSame($original->nome_exibicao, $evaluation->instructor_name_snapshot);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $evaluation->instructor_role_snapshot);
        $this->assertSame((int) $original->id, (int) $selection->fresh()->instructor_id);

        $audit->refresh();
        $this->assertSame((int) $original->id, $audit->after['instructor_id']);
    }

    public function test_fis_001_avaliacao_sem_docente_responsavel_falha_fechada()
    {
        $fixture = $this->envWithSelection();
        $selection = $fixture['selection'];

        $this->clearResponsibleInstructor($selection);

        $this->from('/')
            ->post(PublicLink::instructorEvaluationStore($selection), $this->payload($selection))
            ->assertRedirect('/');

        $this->assertSessionHasWarningContaining('docente responsável');
        $this->assertSame(0, InstructorEvaluation::where('selection_id', $selection->id)->count());
    }
}
