<?php

namespace Tests\Feature\Security;

use App\Http\Requests\StoreEnrollmentRequest;
use App\Http\Requests\UpdateEnrollmentRequest;
use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SchoolRecord;
use Tests\Feature\Scenario\ScenarioTestCase;

/**
 * P0-C10 — store rejeita exatamente o que create já rejeitava (TEC-03).
 */
class StoreValidationParityTest extends ScenarioTestCase
{
    public function test_requisition_store_rejeita_docente_fora_da_turma(): void
    {
        $env = $this->seedEnvironment();
        $otherInstructor = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $class = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'instructors' => [$otherInstructor->id],
        ]);

        $before = Requisition::count();

        $this->actingAs($env['docente'])->from('/requisitions')
            ->post('/requisitions', [
                'school_class_id' => $class->id,
                'requested_number' => 1,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
            ])
            ->assertForbidden();

        $this->assertSame($before, Requisition::count());
    }

    public function test_requisition_store_rejeita_janela_fechada(): void
    {
        $env = $this->seedEnvironment();

        $closedTerm = $this->createClosedTerm();
        $class = $this->createSchoolClass([
            'school_term_id' => $closedTerm->id,
            'department_id' => $env['department_mac']->id,
            'instructors' => [$env['instructor']->id],
        ]);

        $before = Requisition::count();

        $this->actingAs($env['docente'])->from('/requisitions')
            ->post('/requisitions', [
                'school_class_id' => $class->id,
                'requested_number' => 1,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
            ])
            ->assertRedirect('/requisitions');

        $this->assertSessionHasWarningContaining('encerrado');
        $this->assertSame($before, Requisition::count());
    }

    public function test_enrollment_store_rejeita_turma_inexistente(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);

        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => 999999,
                'preferencia_horario' => 'Diurno',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_enrollment_store_rejeita_sem_historico_como_create(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        SchoolRecord::where('student_id', $env['student']->id)->delete();

        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Diurno',
            ])
            ->assertSessionHasErrors('school_record');

        $this->assertSame($before, Enrollment::count());
    }

    /**
     * CTN-031 — o limite de `observacoes` exibido na interface é o mesmo
     * aplicado pelo servidor, sem truncamento silencioso.
     */
    public function test_ctn_031_observacoes_usa_o_mesmo_limite_na_interface_e_no_servidor(): void
    {
        $max = (int) config('monitoria.forms.observacoes_max');

        $this->assertSame(16383, $max);
        $this->assertSame('nullable|max:'.$max, (new StoreEnrollmentRequest)->rules()['observacoes']);
        $this->assertSame('nullable|max:'.$max, (new UpdateEnrollmentRequest)->rules()['observacoes']);

        $env = $this->seedEnvironment(['enrollment' => false]);

        $this->actingAs($env['aluno'])
            ->get('/enrollments/create?school_class_id='.$env['class']->id)
            ->assertOk()
            ->assertSee('maxlength="'.$max.'"', false)
            ->assertSee('Máximo de 16.383 caracteres.');

        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Diurno',
                'observacoes' => str_repeat('a', $max + 1),
            ])
            ->assertSessionHasErrors('observacoes');

        $this->assertSame($before, Enrollment::count());
    }

    /**
     * FIS-001 — no limite, texto multibyte não pode ultrapassar a capacidade
     * em bytes da coluna TEXT (65.535) e gerar HTTP 500 na submissão.
     */
    public function test_ctn_031_observacoes_no_limite_com_multibyte_nao_estoura_a_coluna(): void
    {
        $max = (int) config('monitoria.forms.observacoes_max');
        $observacoes = str_repeat('á', $max);

        // 2 bytes por caractere: prova que o limite de caracteres cabe em bytes.
        $this->assertLessThanOrEqual(65535, strlen($observacoes));
        $this->assertSame($max, mb_strlen($observacoes));

        $env = $this->seedEnvironment(['enrollment' => false]);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Diurno',
                'observacoes' => $observacoes,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/enrollments');

        $enrollment = Enrollment::where('school_class_id', $env['class']->id)->first();
        $this->assertNotNull($enrollment);
        $this->assertSame($observacoes, $enrollment->observacoes);
    }

    /**
     * FIS-002 — o pior caso UTF-8 (4 bytes por caractere) no limite de
     * `observacoes` também precisa caber na coluna TEXT (65.535 bytes) e ser
     * aceito sem HTTP 500; é isto que blinda a escolha de 16.383.
     */
    public function test_ctn_031_observacoes_no_limite_com_caractere_de_4_bytes_nao_estoura_a_coluna(): void
    {
        $max = (int) config('monitoria.forms.observacoes_max');
        $observacoes = str_repeat("\u{1F600}", $max);

        // 4 bytes por caractere: pior caso UTF-8 (emoji/CJK).
        $this->assertSame(4, strlen("\u{1F600}"));
        $this->assertSame($max, mb_strlen($observacoes));
        $this->assertLessThanOrEqual(65535, strlen($observacoes));

        $env = $this->seedEnvironment(['enrollment' => false]);

        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Diurno',
                'observacoes' => $observacoes,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/enrollments');

        $this->assertSame($before + 1, Enrollment::count());

        $enrollment = Enrollment::where('school_class_id', $env['class']->id)->first();
        $this->assertNotNull($enrollment);
        $this->assertSame($observacoes, $enrollment->observacoes);
    }

    /**
     * FIS-002 — a Secretaria corrige apenas `voluntario` sem reenviar a
     * preferência de horário; o update não deve falhar na validação.
     */
    public function test_fis_002_secretaria_corrige_somente_voluntario(): void
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->assertSame(0, (int) $enrollment->voluntario);

        $this->actingAs($env['secretaria'])->from('/enrollments')
            ->put('/enrollments/'.$enrollment->id, ['voluntario' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, (int) $enrollment->fresh()->voluntario);
    }

    /**
     * RGN-021 / DVU-012 — o domínio de `preferencia_horario` é validado no
     * servidor, não apenas no select da interface.
     */
    public function test_preferencia_horario_fora_do_dominio_e_rejeitada_no_servidor(): void
    {
        $rules = (new StoreEnrollmentRequest)->rules();
        $this->assertStringContainsString('in:Diurno,Noturno,Indiferente', $rules['preferencia_horario']);
        $this->assertStringContainsString('in:Diurno,Noturno,Indiferente', (new UpdateEnrollmentRequest)->rules()['preferencia_horario']);

        $env = $this->seedEnvironment(['enrollment' => false]);
        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Tarde',
            ])
            ->assertSessionHasErrors('preferencia_horario');

        $this->assertSame($before, Enrollment::count());
    }
}
