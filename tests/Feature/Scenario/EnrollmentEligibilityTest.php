<?php

namespace Tests\Feature\Scenario;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Selection;
use App\Models\Student;
use App\Services\AuditLogger;

class EnrollmentEligibilityTest extends ScenarioTestCase
{
    public function test_store_bloqueia_limite_por_disciplina_coddis(): void
    {
        $env = $this->seedEnvironment(['max_enrollments' => 2, 'enrollment' => false]);
        $term = $env['term'];

        $c2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);
        $c3 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0303']);

        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $env['class']->id]);
        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $c2->id]);

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $c3->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_store_bloqueia_sem_historico_escolar(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);

        SchoolRecord::where('student_id', $env['student']->id)
            ->where('schoolterm_id', $env['term']->id)
            ->delete();

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_record');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_store_rejeita_turma_de_outro_periodo(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $otherTerm = $this->createClosedTerm();
        $foreign = $this->createSchoolClass([
            'school_term_id' => $otherTerm->id,
            'department_id' => $env['department_mac']->id,
        ]);

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $foreign->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_dispensa_de_historico_no_select_unenrolled_e_da_secretaria_com_motivo_e_auditoria(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666666, 'nompes' => 'Aluno Sem Historico']);

        // sem histórico e sem dispensa -> bloqueado
        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666666,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('histórico');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());

        // com dispensa e justificativa -> cria e audita
        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666666,
                'dispensar_historico' => 1,
                'motivo_dispensa' => 'Histórico em processamento pela Graduação',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('selections', ['student_id' => $student->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SCHOOL_RECORD_WAIVED,
            'entity_type' => Student::class,
            'entity_id' => $student->id,
        ]);
    }

    public function test_dispensa_de_historico_sem_motivo_nao_cria_selecao(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666667, 'nompes' => 'Aluno Sem Historico 2']);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666667,
                'dispensar_historico' => 1,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('justificativa');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());
    }

    public function test_dispensa_de_historico_negada_para_membro_comissao(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666668, 'nompes' => 'Aluno Sem Historico 3']);

        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666668,
                'dispensar_historico' => 1,
                'motivo_dispensa' => 'Teste',
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Secretaria');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => AuditLogger::SCHOOL_RECORD_WAIVED,
            'entity_id' => $student->id,
        ]);
    }
}
