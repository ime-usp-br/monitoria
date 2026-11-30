<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\InstructorEvaluation;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\SelfEvaluation;
use App\Models\Student;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class SelectionScenarioTest extends ScenarioTestCase
{
    public function test_cen_selection_001_index_exige_periodo_da_etapa_e_permissao()
    {
        $secretaria = $this->secretaria();

        // sem período Em Preparação/Em Andamento
        $this->createClosedTerm();
        $this->from('/selections')->actingAs($secretaria)->get('/selections')->assertRedirect();
        $this->assertSessionHasWarningContaining('aberto');

        // Em Preparação é aceito pela etapa de seleção (sem singleton global)
        SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => SchoolTermStatus::EmPreparacao->value,
        ]));
        $this->actingAs($secretaria)->get('/selections')->assertOk();

        // sem permissão
        $this->createOpenTerm();
        $docente = $this->docente();
        $this->actingAs($docente)->get('/selections')->assertForbidden();
    }

    public function test_cen_selection_002_index_secretaria_admin_presidente_lista_todas_solicitacoes()
    {
        $env = $this->seedEnvironment();

        foreach (['secretaria', 'admin'] as $role) {
            $resp = $this->actingAs($env[$role])->get('/selections');
            $resp->assertOk();
            $this->assertCount(2, $resp->viewData('solicitacoes'));
        }
    }

    public function test_cen_selection_003_index_membro_comissao_lista_apenas_proprio_departamento()
    {
        $env = $this->seedEnvironment();

        $resp = $this->actingAs($env['membro'])->get('/selections');
        $resp->assertOk();
        $solicitacoes = $resp->viewData('solicitacoes');
        $this->assertCount(1, $solicitacoes);
        $this->assertSame($env['class']->id, $solicitacoes->first()->school_class_id);
    }

    public function test_cen_selection_004_store_com_monitoria_vigente_bloqueia_sem_apagar_historico()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $previous = $this->createSelection(['enrollment_id' => $enrollment->id]);
        Frequency::createFromSelection($previous);
        SelfEvaluation::create([
            'selection_id' => $previous->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'workload' => 1,
        ]);
        InstructorEvaluation::create([
            'selection_id' => $previous->id,
            'ease_of_contact' => 0,
            'efficiency' => 0,
            'reliability' => 0,
            'overall' => 0,
        ]);

        $selectionsBefore = Selection::count();
        $frequenciesBefore = Frequency::where('student_id', $previous->student_id)
            ->where('school_class_id', $previous->school_class_id)->count();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('vigente');

        // Nada é apagado: seleção, frequências e avaliações permanecem.
        $this->assertSame($selectionsBefore, Selection::count());
        $this->assertDatabaseHas('selections', ['id' => $previous->id, 'sitatl' => 'Ativo']);
        $this->assertSame($frequenciesBefore, Frequency::where('student_id', $previous->student_id)
            ->where('school_class_id', $previous->school_class_id)->count());
        $this->assertSame(1, SelfEvaluation::where('selection_id', $previous->id)->count());
        $this->assertSame(1, InstructorEvaluation::where('selection_id', $previous->id)->count());
    }

    public function test_cen_selection_005_store_preenche_student_school_class_requisition_corretamente()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $selection = Selection::first();
        $this->assertSame($enrollment->student_id, $selection->student_id);
        $this->assertSame($enrollment->school_class_id, $selection->school_class_id);
        $this->assertSame($env['term']->id, (int) $selection->school_term_id);
        $this->assertSame($enrollment->schoolclass->requisition->id, $selection->requisition_id);
        $this->assertSame('Aguardando Confirmação', $selection->sitatl);
    }

    public function test_cen_selection_006_store_repopula_o_curso_do_aluno_no_periodo()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $this->assertDatabaseHas('courses', [
            'student_id' => $enrollment->student_id,
            'schoolterm_id' => $env['term']->id,
            'nomcur' => 'Bacharelado em Ciencia da Computacao',
            'sglund' => 'IME',
        ]);
    }

    public function test_cen_selection_007_bloqueio_aluno_ja_eleito_em_outra_turma_do_periodo_aberto()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $t2 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $t2->id]);
        $enrollment2 = $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $t2->id]);
        $this->createSelection(['enrollment_id' => $enrollment2->id]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('outra turma');
        $this->assertSame(1, Selection::count());
    }

    public function test_cen_selection_008_membro_comissao_so_seleciona_no_proprio_departamento()
    {
        $env = $this->seedEnvironment();

        // MAT enrollment
        $studentMat = $this->createStudent(['nompes' => 'Aluno Do Mat']);
        $this->createSchoolRecord($studentMat, $env['term']);
        $enrollmentMat = $this->createEnrollment(['student_id' => $studentMat->id, 'school_class_id' => $env['class_mat']->id]);

        // membro (MAC) cannot select in MAT
        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollmentMat->id])
            ->assertForbidden();

        // membro (MAT) can select in MAT
        $this->actingAs($env['membro_mat'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollmentMat->id])
            ->assertRedirect();
        $this->assertDatabaseHas('selections', ['enrollment_id' => $enrollmentMat->id, 'sitatl' => 'Aguardando Confirmação']);
    }

    public function test_cen_selection_009_store_cria_suspensao_e_confirmacao_cria_frequencias_do_periodo()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $selection = Selection::first();
        $this->assertSame(0, Frequency::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->count());

        $this->actingAs($env['secretaria'])
            ->post('/selections/'.$selection->id.'/confirm')
            ->assertRedirect();

        $months = Frequency::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->pluck('month')->sort()->values()->all();
        $this->assertSame([3, 4, 5, 6], $months);
        $this->assertSame('Ativo', $selection->fresh()->sitatl);

        // 2° Semestre -> months 8-11
        SchoolTerm::where('id', $env['term']->id)->update(['status' => SchoolTermStatus::Encerrado->value]);
        $term2 = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y'),
            'period' => '2° Semestre',
        ]));
        $class2 = $this->createSchoolClass([
            'school_term_id' => $term2->id,
            'coddis' => 'MAC0202',
            'codtur' => '2026201',
            'instructors' => [$env['instructor']->id],
        ]);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $class2->id]);
        $student2 = $this->createStudent(['nompes' => 'Outro Aluno']);
        $this->createSchoolRecord($student2, $term2);
        $enrollment2 = $this->createEnrollment(['student_id' => $student2->id, 'school_class_id' => $class2->id]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections', ['enrollment_id' => $enrollment2->id])
            ->assertRedirect();

        $selection2 = Selection::where('enrollment_id', $enrollment2->id)->first();
        $this->assertSame(0, Frequency::where('student_id', $selection2->student_id)
            ->where('school_class_id', $selection2->school_class_id)
            ->count());

        $this->actingAs($env['secretaria'])
            ->post('/selections/'.$selection2->id.'/confirm')
            ->assertRedirect();

        $months2 = Frequency::where('student_id', $selection2->student_id)
            ->where('school_class_id', $selection2->school_class_id)
            ->pluck('month')->sort()->values()->all();
        $this->assertSame([8, 9, 10, 11], $months2);
    }

    public function test_cen_selection_010_store_usa_first_or_create_sem_duplicidade()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $this->assertSame(1, Selection::count());
    }

    public function test_cen_selection_011_destroy_pretir_blocked_com_frequencia_registrada()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        Frequency::create([
            'student_id' => $selection->student_id,
            'school_class_id' => $selection->school_class_id,
            'month' => 3,
            'registered' => true,
        ]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->delete('/selections/'.$selection->id)
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('presença');
        $this->assertDatabaseHas('selections', ['id' => $selection->id]);
    }

    public function test_cen_selection_012_destroy_pretere_selecao_aguardando_e_audita()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => \App\Enums\SelectionStatus::AguardandoConfirmacao->value,
        ]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->delete('/selections/'.$selection->id)
            ->assertRedirect();

        $this->assertDatabaseMissing('selections', ['id' => $selection->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'selection.preterided',
            'entity_type' => Selection::class,
            'entity_id' => $selection->id,
        ]);
    }

    public function test_cen_selection_013_destroy_membro_comissao_restrito_ao_departamento()
    {
        $env = $this->seedEnvironment();

        $studentMat = $this->createStudent(['nompes' => 'Aluno Do Mat']);
        $this->createSchoolRecord($studentMat, $env['term']);
        $enrollmentMat = $this->createEnrollment(['student_id' => $studentMat->id, 'school_class_id' => $env['class_mat']->id]);
        $selectionMat = $this->createSelection([
            'enrollment_id' => $enrollmentMat->id,
            'sitatl' => \App\Enums\SelectionStatus::AguardandoConfirmacao->value,
        ]);

        $this->actingAs($env['membro'])->from('/selections')
            ->delete('/selections/'.$selectionMat->id)
            ->assertForbidden();

        $this->actingAs($env['membro_mat'])->from('/selections')
            ->delete('/selections/'.$selectionMat->id)
            ->assertRedirect();
        $this->assertDatabaseMissing('selections', ['id' => $selectionMat->id]);
    }

    public function test_cen_selection_014_enrollments_lista_inscricoes_da_turma()
    {
        $env = $this->seedEnvironment();

        $plainStudent = $this->createStudent(['nompes' => 'Aluno Simples']);
        $this->createSchoolRecord($plainStudent, $env['term']);
        $plainEnrollment = $this->createEnrollment(['student_id' => $plainStudent->id, 'school_class_id' => $env['class']->id]);

        $recommendedStudent = $this->createStudent(['nompes' => 'Aluno Recomendado']);
        $this->createSchoolRecord($recommendedStudent, $env['term']);
        $recommendedEnrollment = $this->createEnrollment(['student_id' => $recommendedStudent->id, 'school_class_id' => $env['class']->id]);
        \App\Models\Recommendation::create(['student_id' => $recommendedStudent->id, 'requisition_id' => $env['requisition']->id]);

        $resp = $this->actingAs($env['secretaria'])->get('/selections/'.$env['class']->id.'/enrollments');

        $resp->assertOk();
        $inscricoes = $resp->viewData('inscricoes');
        $ids = $inscricoes->pluck('id')->all();
        $this->assertContains($env['enrollment']->id, $ids);
        $this->assertContains($plainEnrollment->id, $ids);
        $this->assertContains($recommendedEnrollment->id, $ids);

        // recommended students appear before plain students
        $posRecommended = array_search($recommendedEnrollment->id, $ids);
        $posPlain = array_search($plainEnrollment->id, $ids);
        $this->assertTrue($posRecommended < $posPlain, 'Recomendados devem aparecer antes');
    }

    public function test_cen_selection_014b_enrollments_escapa_comentarios()
    {
        $env = $this->seedEnvironment();
        $env['requisition']->update(['comments' => '<script>alert(1)</script>']);

        $this->actingAs($env['secretaria'])
            ->get('/selections/'.$env['class']->id.'/enrollments')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_cen_selection_015_select_unenrolled_cria_selecao_sem_inscricao_previa()
    {
        $env = $this->seedEnvironment();

        $student = $this->createStudent(['codpes' => 77777777]);
        $this->createSchoolRecord($student, $env['term']);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 77777777,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('enrollments', [
            'student_id' => $student->id,
            'school_class_id' => $env['class']->id,
            'preferencia_horario' => 'Indiferente',
            'voluntario' => 0,
        ]);

        $selection = Selection::where('student_id', $student->id)->where('school_class_id', $env['class']->id)->first();
        $this->assertNotNull($selection);
        $this->assertSame('Aguardando Confirmação', $selection->sitatl);
        $this->assertSame($env['secretaria']->codpes, $selection->codpescad);
        $this->assertSame(1, (int) $selection->selecionado_sem_inscricao);
        $this->assertSame('eleicao_sem_inscricao', $selection->motivo_sem_inscricao);

        $this->assertSame(0, Frequency::where('student_id', $student->id)->where('school_class_id', $env['class']->id)->count());
    }

    public function test_cen_selection_016_select_unenrolled_bloqueia_aluno_ja_inscrito_na_turma()
    {
        $env = $this->seedEnvironment();

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => $env['student']->codpes,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('inscrito nesta turma');
        $this->assertSame(0, Selection::count());
    }

    public function test_cen_selection_017_select_unenrolled_bloqueia_aluno_ja_selecionado_em_outra_turma()
    {
        $env = $this->seedEnvironment();

        $studentX = $this->createStudent(['codpes' => 55555555]);
        $this->createSchoolRecord($studentX, $env['term']);

        $t2 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $t2->id]);
        $enrollment2 = $this->createEnrollment(['student_id' => $studentX->id, 'school_class_id' => $t2->id]);
        $this->createSelection(['enrollment_id' => $enrollment2->id]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 55555555,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('já foi eleito');
    }

    public function test_cen_selection_018_select_unenrolled_bloqueia_aluno_sem_historico_escolar()
    {
        $env = $this->seedEnvironment();

        $student = $this->createStudent(['codpes' => 88888888]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 88888888,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('histórico');
        $this->assertSame(0, Selection::count());
    }

    public function test_ctn_004_eleicao_em_periodo_encerrado_e_recusada_com_indicacao_do_periodo()
    {
        $env = $this->seedEnvironment();
        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Encerrado');
        $this->assertSessionHasWarningContaining($env['term']->period);
        $this->assertSame(0, Selection::count());
    }

    public function test_ctn_004_excecao_em_periodo_encerrado_negada_a_presidente_e_membro()
    {
        $env = $this->seedEnvironment();
        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        foreach ([$env['presidente'], $env['membro']] as $usuario) {
            $this->actingAs($usuario)->from('/selections')
                ->post('/selections', [
                    'enrollment_id' => $env['enrollment']->id,
                    'motivo_excecao' => 'Recomposição solicitada pelo docente',
                ])
                ->assertRedirect();

            $this->assertSessionHasWarningContaining('Secretaria');
        }

        $this->assertSame(0, Selection::count());
        $this->assertDatabaseMissing('audit_logs', ['action' => AuditLogger::SELECTION_EXCEPTION_USED]);
    }

    public function test_ctn_005_excecao_da_secretaria_em_periodo_encerrado_e_permitida_e_auditada()
    {
        $env = $this->seedEnvironment();
        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        $motivo = 'Recomposição após falha operacional registrada pela Secretaria.';

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', [
                'enrollment_id' => $env['enrollment']->id,
                'motivo_excecao' => $motivo,
            ])
            ->assertRedirect();

        $selection = Selection::where('enrollment_id', $env['enrollment']->id)->firstOrFail();
        $this->assertSame('Aguardando Confirmação', $selection->sitatl);

        $log = \App\Models\AuditLog::where('action', AuditLogger::SELECTION_EXCEPTION_USED)->firstOrFail();

        $this->assertSame($env['secretaria']->id, $log->actor_id);
        $this->assertSame($motivo, $log->after['reason']);
        $this->assertSame((int) $env['term']->id, (int) $log->after['school_term_id']);
        $this->assertSame($env['term']->period, $log->after['period']);
        $this->assertSame('accepted', $log->after['result']);
        $this->assertContains('Secretaria', $log->after['roles']);
    }

    public function test_tela_de_inscricoes_exibe_campo_de_motivo_da_excecao_em_periodo_encerrado()
    {
        $env = $this->seedEnvironment();
        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        $resp = $this->actingAs($env['secretaria'])
            ->get('/selections/'.$env['class']->id.'/enrollments');

        $resp->assertOk();
        $resp->assertSee('name="motivo_excecao"', false);
    }

    public function test_excecao_da_secretaria_sem_motivo_e_recusada()
    {
        $env = $this->seedEnvironment();
        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('motivo');
        $this->assertSame(0, Selection::count());
    }

    public function test_ctn_014_terceiro_monitor_acima_da_cota_exige_justificativa(): void
    {
        $env = $this->seedEnvironment();
        $env['requisition']->update(['requested_number' => 2]);

        foreach ([1, 2] as $index) {
            $student = $this->createStudent(['nompes' => 'Monitor Ocupa Cota '.$index]);
            $enrollment = $this->createEnrollment([
                'student_id' => $student->id,
                'school_class_id' => $env['class']->id,
            ]);

            $this->createSelection([
                'enrollment_id' => $enrollment->id,
                'sitatl' => \App\Enums\SelectionStatus::Ativo->value,
            ]);
        }

        $this->assertSame(2, Selection::where('school_class_id', $env['class']->id)->count());

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Cota informativa excedida');
        $this->assertSame(2, Selection::where('school_class_id', $env['class']->id)->count());
        $this->assertDatabaseMissing('selections', ['enrollment_id' => $env['enrollment']->id]);

        $justificativa = 'Terceiro monitor necessário para cobrir plantão extra aprovado pela Comissão.';

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', [
                'enrollment_id' => $env['enrollment']->id,
                'justificativa_cota' => $justificativa,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('selections', ['enrollment_id' => $env['enrollment']->id]);

        $log = \App\Models\AuditLog::where('action', AuditLogger::SELECTION_REFERENCE_REQUISITION)
            ->latest('id')
            ->firstOrFail();

        $this->assertTrue($log->after['exceeded_quota']);
        $this->assertSame($justificativa, $log->after['justification']);
        $this->assertSame(2, $log->after['requested_number']);
        $this->assertSame(2, $log->after['occupied_selections']);
        $this->assertTrue($log->after['acknowledged']);
    }

    public function test_ctn_014_eleicao_bloqueia_a_turma_antes_de_contar_a_cota(): void
    {
        $env = $this->seedEnvironment();
        $env['requisition']->update(['requested_number' => 1]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $queries = collect(DB::getQueryLog())
            ->pluck('query')
            ->map(fn ($query) => strtolower($query));

        DB::disableQueryLog();

        $lockIndex = $queries->search(
            fn ($query) => str_contains($query, 'from `school_classes`') && str_contains($query, 'for update')
        );
        $countIndex = $queries->search(
            fn ($query) => str_contains($query, 'from `selections`') && str_contains($query, 'count(*)')
        );

        $this->assertNotFalse($lockIndex, 'A eleição deve bloquear a linha da turma.');
        $this->assertNotFalse($countIndex, 'A eleição deve contar as seleções ocupantes da cota.');
        $this->assertLessThan(
            $countIndex,
            $lockIndex,
            'O lock da turma deve ser adquirido antes da contagem da cota.'
        );
    }

    public function test_ctn_013_selecao_registra_ciencia_da_solicitacao_de_referencia(): void
    {
        $env = $this->seedEnvironment();

        $outroInstructor = $this->createInstructor(['department_id' => $env['department_mac']->id]);

        // A solicitação já existente da turma permanece como prioridade menor.
        $env['requisition']->update(['priority' => 1, 'requested_number' => 5]);

        $reference = $this->createRequisition([
            'instructor_id' => $outroInstructor->id,
            'school_class_id' => $env['class']->id,
            'priority' => 3,
            'requested_number' => 4,
        ]);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $selection = Selection::where('enrollment_id', $env['enrollment']->id)->firstOrFail();
        $this->assertSame($reference->id, $selection->requisition_id);

        $log = \App\Models\AuditLog::where('action', AuditLogger::SELECTION_REFERENCE_REQUISITION)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($reference->id, $log->after['requisition_id']);
        $this->assertSame(3, $log->after['priority']);
        $this->assertSame(4, $log->after['requested_number']);
        $this->assertFalse($log->after['exceeded_quota']);
        $this->assertTrue($log->after['acknowledged']);
    }

    public function test_eleicao_reaproveita_registro_recusado_da_mesma_turma_e_periodo()
    {
        $env = $this->seedEnvironment();

        $recusado = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => \App\Enums\SelectionStatus::Recusado->value,
        ]);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $registros = Selection::where('student_id', $env['student']->id)
            ->where('school_class_id', $env['class']->id)
            ->where('school_term_id', $env['term']->id)
            ->get();

        $this->assertCount(1, $registros);
        $this->assertSame($recusado->id, $registros->first()->id);
        $this->assertSame('Aguardando Confirmação', $registros->first()->sitatl);
    }
}