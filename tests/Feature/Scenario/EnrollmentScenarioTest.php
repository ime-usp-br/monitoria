<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscipline;
use App\Models\Scholarship;
use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;

class EnrollmentScenarioTest extends ScenarioTestCase
{
    public function test_cen_enrollment_001_index_exige_papel_aluno()
    {
        $this->createOpenTerm();
        $docente = $this->docente();

        $this->actingAs($docente)->get('/enrollments')->assertForbidden();
    }

    public function test_cen_enrollment_002_index_fora_do_periodo_de_inscricoes_redireciona_com_aviso()
    {
        $aluno = $this->aluno();
        $this->createOpenTerm([
            'start_date_enrollments' => now()->subDays(30)->format('d/m/Y'),
            'end_date_enrollments' => now()->subDays(20)->format('d/m/Y'),
            'start_date_requisitions' => now()->subDays(30)->format('d/m/Y'),
            'end_date_requisitions' => now()->subDays(20)->format('d/m/Y'),
            'start_date_evaluations' => now()->subDays(30)->format('d/m/Y'),
            'end_date_evaluations' => now()->subDays(20)->format('d/m/Y'),
        ]);

        $this->from('/')->actingAs($aluno)->get('/enrollments')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('inscrições encerrado');
    }

    public function test_cen_enrollment_003_index_sem_periodo_aberto_ou_divergente_bloqueia()
    {
        $aluno = $this->aluno();

        // sem período aberto (janela de inscrição ativa em período Fechado)
        $closedWithWindows = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y') - 1,
            'period' => '1° Semestre',
            'status' => 'Encerrado',
        ]));
        $this->from('/')->actingAs($aluno)->get('/enrollments')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('fechado');

        // período em andamento com janela de inscrição já encerrada: a janela
        // aberta de um período Encerrado não pode tornar a inscrição vigente.
        $nextYear = (int) now()->format('Y') + 1;
        SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => $nextYear,
            'period' => '2° Semestre',
            'status' => 'Encerrado',
        ]));
        SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => $nextYear,
            'period' => '1° Semestre',
            'status' => 'Em Andamento',
            'start_date_enrollments' => now()->subDays(30)->format('d/m/Y'),
            'end_date_enrollments' => now()->subDays(20)->format('d/m/Y'),
            'start_date_requisitions' => now()->subDays(30)->format('d/m/Y'),
            'end_date_requisitions' => now()->subDays(20)->format('d/m/Y'),
            'start_date_evaluations' => now()->subDays(30)->format('d/m/Y'),
            'end_date_evaluations' => now()->subDays(20)->format('d/m/Y'),
        ]));

        $this->from('/')->actingAs($aluno)->get('/enrollments')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('encerrado');
    }

    public function test_cen_enrollment_017_formulario_usa_somente_o_periodo_resolvido_pelo_locator()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        // inscrição no período vigente
        $this->createEnrollment([
            'student_id' => $env['student']->id,
            'school_class_id' => $env['class']->id,
            'voluntario' => 1,
            'preferencia_horario' => 'Diurno',
        ]);

        // período Encerrado com janela de inscrição aberta e inscrição distinta:
        // não pode influenciar a leitura de vigência do formulário
        $closed = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => 'Encerrado',
        ]));
        $closedClass = $this->createSchoolClass(['school_term_id' => $closed->id]);
        $this->createEnrollment([
            'student_id' => $env['student']->id,
            'school_class_id' => $closedClass->id,
            'voluntario' => 0,
            'preferencia_horario' => 'Noturno',
        ]);

        $target = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);

        $student = Student::where('codpes', $env['aluno']->codpes)->first();
        $resolved = $student->getEnrollmentsInEnrollmentPeriod();

        $this->assertCount(1, $resolved);
        $this->assertSame($term->id, $resolved->first()->schoolclass->school_term_id);
        $this->assertSame(1, $student->hasEnrollmentInEnrollmentPeriod());

        $resp = $this->actingAs($env['aluno'])->get('/enrollments/create?school_class_id='.$target->id);
        $resp->assertOk();
        $resp->assertSee('value="Diurno" selected', false);
        $resp->assertDontSee('value="Noturno" selected', false);
    }

    public function test_cen_enrollment_004_index_redireciona_para_envio_do_historico_quando_nao_enviado()
    {
        $env = $this->seedEnvironmentWithoutRecord();
        $term = $env['term'];

        SchoolRecord::where('student_id', $env['student']->id)->delete();

        $this->actingAs($env['aluno'])->get('/enrollments')->assertRedirect(route('schoolRecords.create'));
    }

    public function test_cen_enrollment_005_index_lista_turmas_inscritas_primeiro_e_depois_as_demais()
    {
        $env = $this->seedEnvironment();

        $t2 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $t3 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0103']);

        $resp = $this->actingAs($env['aluno'])->get('/enrollments');

        $resp->assertOk();
        $turmas = $resp->viewData('turmas');
        $ids = $turmas->pluck('id')->all();
        $coddis = $turmas->map->coddis->values()->all();

        // turma já inscrita aparece primeiro
        $this->assertSame($env['class']->id, $ids[0]);
        $this->assertSame('MAC0101', $coddis[0]);

        // demais turmas ordenadas por coddis
        $rest = array_slice($coddis, 1);
        $this->assertEquals(collect($rest)->sort()->values()->all(), $rest);
    }

    public function test_cen_enrollment_006_guarda_de_maximo_de_inscricoes()
    {
        $env = $this->seedEnvironment(['max_enrollments' => 2, 'enrollment' => false]);
        $term = $env['term'];

        $c1 = $env['class'];
        $c2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);
        $c3 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0303']);

        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $c1->id]);
        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $c2->id]);

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->get('/enrollments/create?school_class_id='.$c3->id)
            ->assertRedirect('/enrollments');
        $this->assertSessionHasWarningContaining('máximo de inscrições');
    }

    public function test_cen_enrollment_007_guarda_de_maximo_respeitada_no_limite()
    {
        $env = $this->seedEnvironment(['max_enrollments' => 2, 'enrollment' => false]);
        $term = $env['term'];

        $c1 = $env['class'];
        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $c1->id]);

        $resp = $this->actingAs($env['aluno'])->get('/enrollments/create?school_class_id='.$c1->id);
        $resp->assertOk();
    }

    public function test_cen_enrollment_008_store_mantem_uma_inscricao_logica_por_disciplina()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        $env['class']->update(['coddis' => 'MAC0110']);
        $t2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0110']);
        $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0110']);

        $scholarship = Scholarship::first();

        $payload = [
            'school_class_id' => $env['class']->id,
            'voluntario' => 1,
            'disponibilidade_diurno' => 1,
            'disponibilidade_noturno' => 1,
            'preferencia_horario' => 'Diurno',
            'observacoes' => 'quero monitoria',
            'scholarships' => [$scholarship->id],
        ];

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', $payload)
            ->assertRedirect('/enrollments');

        $studentId = Student::where('codpes', $env['aluno']->codpes)->first()->id;
        $enrollments = Enrollment::where('student_id', $studentId)->get();
        $this->assertCount(1, $enrollments);
        $this->assertSame('MAC0110', $enrollments->first()->schoolclass->coddis);
        $this->assertSame([$scholarship->id], $enrollments->first()->others_scholarships()->pluck('scholarships.id')->all());

        $this->assertSame(1, EnrollmentDiscipline::where('student_id', $studentId)
            ->where('discipline_id', 'MAC0110')
            ->where('vigente', 1)
            ->count());

        // Segunda submissão para a mesma disciplina é tratada sem criar
        // duplicata e sem erro de servidor.
        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', array_merge($payload, [
                'school_class_id' => $t2->id,
                'preferencia_horario' => 'Noturno',
            ]))
            ->assertRedirect('/enrollments')
            ->assertSessionHasNoErrors();

        $this->assertCount(1, Enrollment::where('student_id', $studentId)->get());
        $this->assertSame(1, EnrollmentDiscipline::where('student_id', $studentId)
            ->where('discipline_id', 'MAC0110')
            ->where('vigente', 1)
            ->count());
    }

    public function test_cen_enrollment_009_store_persiste_preferencias_e_observacoes()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'voluntario' => 1,
                'disponibilidade_diurno' => 0,
                'disponibilidade_noturno' => 1,
                'preferencia_horario' => 'Noturno',
                'observacoes' => 'prefiro segunda a noite',
            ])
            ->assertRedirect('/enrollments');

        $enrollment = Enrollment::where('school_class_id', $env['class']->id)->first();
        $this->assertSame(1, (int) $enrollment->voluntario);
        $this->assertSame(0, (int) $enrollment->disponibilidade_diurno);
        $this->assertSame(1, (int) $enrollment->disponibilidade_noturno);
        $this->assertSame('Noturno', $enrollment->preferencia_horario);
        $this->assertSame('prefiro segunda a noite', $enrollment->observacoes);
    }

    public function test_cen_enrollment_010_validacao_do_formulario_de_criacao()
    {
        $env = $this->seedEnvironment();
        $scholarship = Scholarship::first();

        $cases = [
            'school_class_id_nao_numerico' => ['school_class_id' => 'abc'],
            'preferencia_horario_ausente' => ['preferencia_horario' => null],
            'observacoes_grande' => [
                'preferencia_horario' => 'Diurno',
                'observacoes' => str_repeat('a', (int) config('monitoria.forms.observacoes_max') + 1),
            ],
            'bolsa_inexistente' => ['preferencia_horario' => 'Diurno', 'scholarships' => [999999]],
        ];

        foreach ($cases as $key => $overrides) {
            $payload = array_merge([
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Diurno',
            ], $overrides);
            $this->actingAs($env['aluno'])->post('/enrollments', $payload)->assertSessionHasErrors();
        }
    }

    /**
     * CTN-033 — o formulário de inscrição valida a turma antes de renderizar;
     * um identificador numérico inexistente produz erro de validação, não 500.
     */
    public function test_cen_enrollment_018_create_valida_turma_inexistente_sem_erro_500()
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->from('/enrollments')
            ->get('/enrollments/create?school_class_id=999999')
            ->assertRedirect('/enrollments')
            ->assertSessionHasErrors('school_class_id');
    }

    public function test_cen_enrollment_011_update_atinge_a_inscricao_logica_vigente_da_disciplina()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        $env['class']->update(['coddis' => 'MAC0110']);
        $t2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0110']);

        $studentId = Student::where('codpes', $env['aluno']->codpes)->first()->id;
        $e1 = $this->createEnrollment(['student_id' => $studentId, 'school_class_id' => $env['class']->id]);
        $e2 = $this->createEnrollment(['student_id' => $studentId, 'school_class_id' => $t2->id]);

        $s1 = Scholarship::first();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->put('/enrollments/'.$e1->id, [
                'disponibilidade_diurno' => 1,
                'preferencia_horario' => 'Indiferente',
                'scholarships' => [$s1->id],
            ])
            ->assertRedirect('/enrollments');

        $e1->refresh();
        $e2->refresh();

        // Apenas a linha vigente (e2) é atualizada; e1 permanece histórica.
        $this->assertSame('Manhã', $e1->preferencia_horario);
        $this->assertSame(0, (int) $e1->disponibilidade_diurno);
        $this->assertSame(0, (int) $e2->voluntario);
        $this->assertSame(1, (int) $e2->disponibilidade_diurno);
        $this->assertSame(0, (int) $e2->disponibilidade_noturno);
        $this->assertSame('Indiferente', $e2->preferencia_horario);
        $this->assertSame([$s1->id], $e2->others_scholarships()->pluck('scholarships.id')->all());
        $this->assertSame(1, EnrollmentDiscipline::where('student_id', $studentId)
            ->where('discipline_id', 'MAC0110')
            ->where('vigente', 1)
            ->count());
    }

    public function test_cen_enrollment_012_update_normaliza_booleanos()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $studentId = Student::where('codpes', $env['aluno']->codpes)->first()->id;
        $e1 = $this->createEnrollment(['student_id' => $studentId, 'school_class_id' => $env['class']->id]);

        // payload sem os booleanos
        $this->actingAs($env['aluno'])->from('/enrollments')
            ->put('/enrollments/'.$e1->id, ['preferencia_horario' => 'Diurno'])
            ->assertRedirect('/enrollments');

        $e1->refresh();
        $this->assertSame(0, (int) $e1->voluntario);
        $this->assertSame(0, (int) $e1->disponibilidade_diurno);
        $this->assertSame(0, (int) $e1->disponibilidade_noturno);
    }

    public function test_cen_enrollment_013_delete_bloqueado_quando_ha_selecao_na_disciplina()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->createSelection(['enrollment_id' => $enrollment->id]);

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->delete('/enrollments/'.$enrollment->id)
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('selecionado');
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id]);
    }

    public function test_cen_enrollment_014_delete_exclui_todas_as_inscricoes_da_mesma_coddis()
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        $env['class']->update(['coddis' => 'MAC0110']);
        $t2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0110']);

        $studentId = Student::where('codpes', $env['aluno']->codpes)->first()->id;
        $e1 = $this->createEnrollment(['student_id' => $studentId, 'school_class_id' => $env['class']->id]);
        $e2 = $this->createEnrollment(['student_id' => $studentId, 'school_class_id' => $t2->id]);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->delete('/enrollments/'.$e1->id)
            ->assertRedirect('/enrollments');

        $this->assertDatabaseMissing('enrollments', ['id' => $e1->id]);
        $this->assertDatabaseMissing('enrollments', ['id' => $e2->id]);
    }

    /**
     * CTN-024 — depois de uma seleção `Recusado`, o aluno pode solicitar nova
     * inscrição em outra disciplina sem erro 500 e mantendo o histórico.
     */
    public function test_ctn_024_reinscricao_apos_recusa_libera_limite_sem_erro_500()
    {
        $env = $this->seedEnvironment(['max_enrollments' => 1, 'enrollment' => false]);
        $term = $env['term'];

        $recusada = $this->createEnrollment([
            'student_id' => $env['student']->id,
            'school_class_id' => $env['class']->id,
        ]);
        $selection = $this->createSelection([
            'enrollment_id' => $recusada->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);

        $target = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $target->id,
                'preferencia_horario' => 'Diurno',
            ])
            ->assertRedirect('/enrollments');

        $this->assertDatabaseHas('enrollments', [
            'student_id' => $env['student']->id,
            'school_class_id' => $target->id,
        ]);
        $this->assertDatabaseHas('selections', [
            'id' => $selection->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);
    }

    /**
     * CTN-024 — a exclusão da inscrição recusada é respondida sem erro 500 e
     * não apaga o histórico da seleção.
     */
    public function test_ctn_024_exclusao_apos_recusa_nao_retorna_500_e_preserva_historico()
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $selection = $this->createSelection([
            'enrollment_id' => $enrollment->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->delete('/enrollments/'.$enrollment->id)
            ->assertRedirect();

        $this->assertDatabaseHas('selections', [
            'id' => $selection->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);

        // A linha vigente da disciplina é rebaixada (liberada) pelo fluxo de
        // exclusão, sem apagar a inscrição que guarda o histórico da recusa.
        $this->assertSame(0, EnrollmentDiscipline::where('enrollment_id', $enrollment->id)
            ->where('vigente', 1)
            ->count());
        $this->assertDatabaseHas('enrollment_disciplines', [
            'enrollment_id' => $enrollment->id,
            'vigente' => null,
        ]);
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id]);
    }

    /**
     * CTN-024 — a recusa pelo fluxo real (`POST /selections/{selection}/decline`)
     * rebaixa a linha lógica vigente, libera o limite e permite nova inscrição
     * em outra disciplina sem erro 500, preservando o histórico da inscrição.
     */
    public function test_ctn_024_recusa_pelo_fluxo_real_rebaixa_linha_vigente_e_libera_limite()
    {
        $env = $this->seedEnvironment(['max_enrollments' => 1]);
        $term = $env['term'];
        $enrollment = $env['enrollment'];

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollment->id])
            ->assertRedirect();

        $selection = Selection::where('enrollment_id', $enrollment->id)->latest('id')->firstOrFail();

        $this->actingAs($env['aluno'])
            ->post('/selections/'.$selection->id.'/decline')
            ->assertRedirect('/');

        $this->assertSame(SelectionStatus::Recusado->value, $selection->fresh()->sitatl);

        // O wiring de produção rebaixa a linha física, não apenas filtra por
        // status: sem `releaseForRecusal` a linha permaneceria vigente.
        $this->assertSame(0, EnrollmentDiscipline::where('enrollment_id', $enrollment->id)
            ->where('vigente', 1)
            ->count());
        $this->assertDatabaseHas('enrollment_disciplines', [
            'enrollment_id' => $enrollment->id,
            'vigente' => null,
        ]);

        // O histórico da inscrição original permanece gravado.
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id]);

        $target = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $target->id,
                'preferencia_horario' => 'Diurno',
            ])
            ->assertRedirect('/enrollments')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('enrollments', [
            'student_id' => $env['student']->id,
            'school_class_id' => $target->id,
        ]);
        $this->assertSame(1, EnrollmentDiscipline::where('student_id', $env['student']->id)
            ->where('discipline_id', 'MAC0202')
            ->where('vigente', 1)
            ->count());
    }

    public function test_cen_enrollment_015_showall_lista_alunos_inscritos_no_periodo()
    {
        $env = $this->seedEnvironment();
        $term = $env['term'];

        $student2 = $this->createStudent(['nompes' => 'Zezinho']);
        $aluno2 = $this->aluno(['codpes' => $student2->codpes], $student2);
        $this->createSchoolRecord($student2, $term);
        $this->createEnrollment(['student_id' => $student2->id, 'school_class_id' => $env['class_mat']->id]);

        $resp = $this->actingAs($env['secretaria'])->get('/enrollments/showAll?periodoId='.$term->id);

        $resp->assertOk();
        $alunos = $resp->viewData('alunos');
        $names = $alunos->pluck('nompes')->all();
        $expected = collect($names)->sort()->values()->all();
        $this->assertSame($expected, $names);
    }

    public function test_cen_enrollment_016_showall_sem_permissao_e_negado()
    {
        $env = $this->seedEnvironment();
        $docente = $this->docente();

        $this->actingAs($docente)->get('/enrollments/showAll')->assertForbidden();
    }

    // ------------------------------------------------------------------

    protected function seedEnvironmentWithoutRecord(array $options = [])
    {
        $env = $this->seedEnvironment($options);

        return $env;
    }
}
