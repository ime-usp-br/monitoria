<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolClass;

class SecretaryRequisitionManagementTest extends ScenarioTestCase
{
    public function test_secretaria_index_lista_todas_as_solicitacoes_do_periodo_e_membro_so_o_departamento(): void
    {
        $env = $this->seedEnvironment();

        $secretaria = $this->actingAs($env['secretaria'])->get('/requisitions');
        $secretaria->assertOk();
        $this->assertCount(2, $secretaria->viewData('turmas'));

        $membro = $this->actingAs($env['membro'])->get('/requisitions');
        $membro->assertOk();
        $this->assertCount(1, $membro->viewData('turmas'));
        $this->assertSame($env['class']->id, $membro->viewData('turmas')->first()->id);
    }

    public function test_secretaria_edita_solicitacao_fora_da_janela_de_solicitacao(): void
    {
        $env = $this->seedEnvironment();
        $closed = $this->createClosedTerm();
        $class = $this->createSchoolClass([
            'school_term_id' => $closed->id,
            'department_id' => $env['department_mac']->id,
            'instructors' => [$env['instructor']->id],
            'coddis' => 'MAC0555',
            'codtur' => '2024555',
        ]);
        $requisition = $this->createRequisition([
            'instructor_id' => $env['instructor']->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
        ]);

        $this->actingAs($env['secretaria'])
            ->put('/requisitions/'.$requisition->id, [
                'requested_number' => 3,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
                'recommendations' => [],
                'scholarships' => [],
                'comments' => 'Ajuste da Secretaria',
            ])
            ->assertRedirect('/requisitions');

        $requisition->refresh();
        $this->assertSame(3, (int) $requisition->requested_number);
        $this->assertSame('Ajuste da Secretaria', $requisition->comments);

        $audit = AuditLog::where('action', AuditLoggerConstants::REQUISITION_CHANGED)
            ->where('entity_id', $requisition->id)
            ->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(3, (int) $audit->after['requested_number']);
    }

    public function test_secretaria_transfere_docente_do_mesmo_departamento_preservando_turma_e_historico(): void
    {
        $env = $this->seedEnvironment();
        $new = $this->createInstructor(['department_id' => $env['department_mac']->id, 'nompes' => 'Novo Docente']);

        $this->actingAs($env['secretaria'])
            ->patch('/requisitions/'.$env['requisition']->id.'/transfer', ['instructor_id' => $new->id])
            ->assertRedirect();

        $env['requisition']->refresh();
        $this->assertSame($new->id, (int) $env['requisition']->instructor_id);
        $this->assertTrue($env['class']->fresh()->instructors->contains($new));

        $audit = AuditLog::where('action', AuditLoggerConstants::REQUISITION_CHANGED)
            ->where('entity_id', $env['requisition']->id)
            ->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($new->id, (int) $audit->after['instructor_id']);
    }

    public function test_transferencia_para_outro_departamento_e_rejeitada(): void
    {
        $env = $this->seedEnvironment();
        $outsider = $this->createInstructor(['department_id' => $env['department_mat']->id]);

        $this->actingAs($env['secretaria'])
            ->from('/requisitions')
            ->patch('/requisitions/'.$env['requisition']->id.'/transfer', ['instructor_id' => $outsider->id])
            ->assertRedirect('/requisitions');

        $this->assertSessionHasWarningContaining('departamento');
        $this->assertSame($env['instructor']->id, (int) $env['requisition']->fresh()->instructor_id);
    }

    public function test_docente_nao_pode_transferir_solicitacao(): void
    {
        $env = $this->seedEnvironment();
        $new = $this->createInstructor(['department_id' => $env['department_mac']->id]);

        $this->actingAs($env['docente'])
            ->patch('/requisitions/'.$env['requisition']->id.'/transfer', ['instructor_id' => $new->id])
            ->assertForbidden();

        $this->assertSame($env['instructor']->id, (int) $env['requisition']->fresh()->instructor_id);
    }

    public function test_exclusao_vazia_e_auditada_e_bloqueada_com_monitoria(): void
    {
        $env = $this->seedEnvironment();
        $class = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $env['department_mac']->id,
            'instructors' => [$env['instructor']->id],
            'coddis' => 'MAC0444',
            'codtur' => '2026444',
        ]);
        $empty = $this->createRequisition([
            'instructor_id' => $env['instructor']->id,
            'school_class_id' => $class->id,
        ]);

        $this->actingAs($env['secretaria'])
            ->delete('/requisitions/'.$empty->id)
            ->assertRedirect('/requisitions');

        $this->assertDatabaseMissing('requisitions', ['id' => $empty->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'record.deleted_empty',
            'entity_type' => Requisition::class,
            'entity_id' => $empty->id,
        ]);

        $blockedClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $env['department_mac']->id,
            'instructors' => [$env['instructor']->id],
            'coddis' => 'MAC0445',
            'codtur' => '2026445',
        ]);
        $blocked = $this->createRequisition([
            'instructor_id' => $env['instructor']->id,
            'school_class_id' => $blockedClass->id,
        ]);
        $this->createSelection([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $blockedClass->id,
        ]);

        $this->actingAs($env['secretaria'])
            ->from('/requisitions')
            ->delete('/requisitions/'.$blocked->id)
            ->assertRedirect('/requisitions');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('requisitions', ['id' => $blocked->id]);
    }

    public function test_frequencia_acompanha_docentes_atuais_da_turma_apos_troca(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $newInstructor = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $newDocente = $this->docente(['codpes' => $newInstructor->codpes], $newInstructor);
        $env['class']->instructors()->sync([$newInstructor->id]);

        $resp = $this->actingAs($newDocente)->get('/frequencies');
        $resp->assertOk();
        $this->assertTrue($resp->viewData('selections')->contains('id', $selection->id));

        $old = $this->actingAs($env['docente'])->get('/frequencies');
        $old->assertOk();
        $this->assertFalse($old->viewData('selections')->contains('id', $selection->id));
    }
}

/**
 * Constante local para evitar acoplamento de string nos testes.
 */
final class AuditLoggerConstants
{
    public const REQUISITION_CHANGED = 'requisition.changed';
}
