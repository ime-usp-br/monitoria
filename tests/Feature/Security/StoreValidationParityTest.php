<?php

namespace Tests\Feature\Security;

use App\Models\Enrollment;
use App\Models\Requisition;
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
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_enrollment_store_rejeita_sem_historico_como_create(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        \App\Models\SchoolRecord::where('student_id', $env['student']->id)->delete();

        $before = Enrollment::count();

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_record');

        $this->assertSame($before, Enrollment::count());
    }
}
