<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Recommendation;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

class DeletionGuardScenarioTest extends ScenarioTestCase
{
    public function test_school_term_com_historico_e_bloqueado(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass(['school_term_id' => $term->id]);

        $this->from('/schoolterms')->actingAs($admin)
            ->delete('/schoolterms/'.$term->id)
            ->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('school_terms', ['id' => $term->id]);
        $this->assertDatabaseHas('school_classes', ['id' => $class->id]);
    }

    public function test_school_term_vazio_e_excluido_com_auditoria(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();

        $this->from('/schoolterms')->actingAs($admin)
            ->delete('/schoolterms/'.$term->id)
            ->assertRedirect('/schoolterms');

        $this->assertDatabaseMissing('school_terms', ['id' => $term->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'record.deleted_empty',
            'entity_type' => SchoolTerm::class,
            'entity_id' => $term->id,
        ]);
    }

    public function test_school_class_com_inscricao_e_bloqueada(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass(['school_term_id' => $term->id]);
        $this->createEnrollment(['school_class_id' => $class->id]);

        $this->from('/schoolclasses')->actingAs($admin)
            ->delete('/schoolclasses/'.$class->id)
            ->assertRedirect('/schoolclasses');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('school_classes', ['id' => $class->id]);
    }

    public function test_school_class_vazia_e_excluida_com_auditoria(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass(['school_term_id' => $term->id]);

        $this->from('/schoolclasses')->actingAs($admin)
            ->delete('/schoolclasses/'.$class->id)
            ->assertRedirect('/schoolclasses');

        $this->assertDatabaseMissing('school_classes', ['id' => $class->id]);
        $this->assertDatabaseMissing('instructor_school_class', ['school_class_id' => $class->id]);
        $this->assertDatabaseMissing('class_schedule_school_class', ['school_class_id' => $class->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'record.deleted_empty',
            'entity_type' => SchoolClass::class,
            'entity_id' => $class->id,
        ]);
    }

    public function test_student_com_historico_bloqueia_e_vazio_exclui(): void
    {
        $admin = $this->admin();

        $blocked = $this->createStudent();
        $this->createEnrollment(['student_id' => $blocked->id]);

        $this->from('/')->actingAs($admin)
            ->delete('/students/'.$blocked->id)
            ->assertRedirect('/');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('students', ['id' => $blocked->id]);

        $empty = $this->createStudent();

        $this->actingAs($admin)->delete('/students/'.$empty->id);

        $this->assertDatabaseMissing('students', ['id' => $empty->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'record.deleted_empty',
            'entity_type' => Student::class,
            'entity_id' => $empty->id,
        ]);
    }

    public function test_instructor_com_solicitacao_bloqueia_e_vazio_exclui(): void
    {
        $admin = $this->admin();

        $blocked = $this->createInstructor();
        $this->createRequisition(['instructor_id' => $blocked->id]);

        $this->from('/instructors')->actingAs($admin)
            ->delete('/instructors/'.$blocked->id)
            ->assertRedirect('/instructors');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('instructors', ['id' => $blocked->id]);

        $empty = $this->createInstructor();

        $this->actingAs($admin)->delete('/instructors/'.$empty->id);

        $this->assertDatabaseMissing('instructors', ['id' => $empty->id]);
    }

    public function test_instructor_com_snapshot_congelado_apos_transferencia_nao_retorna_500(): void
    {
        $admin = $this->admin();
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $original = $env['instructor'];

        $newInstructor = $this->createInstructor([
            'department_id' => $env['department_mac']->id,
            'nompes' => 'Novo Professor',
        ]);

        $this->actingAs($env['secretaria'])
            ->patch('/requisitions/'.$selection->requisition_id.'/transfer', ['instructor_id' => $newInstructor->id])
            ->assertRedirect();

        $this->assertSame(0, $original->requisitions()->count());
        $this->assertSame((int) $original->id, (int) $selection->fresh()->instructor_id);

        $this->from('/instructors')->actingAs($admin)
            ->delete('/instructors/'.$original->id)
            ->assertRedirect('/instructors');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('instructors', ['id' => $original->id]);
        $this->assertDatabaseHas('selections', [
            'id' => $selection->id,
            'instructor_id' => $original->id,
        ]);
    }

    public function test_requisition_com_recomendacao_bloqueia_e_vazia_exclui(): void
    {
        $admin = $this->admin();

        $blocked = $this->createRequisition();
        Recommendation::create([
            'student_id' => $this->createStudent()->id,
            'requisition_id' => $blocked->id,
        ]);

        $this->from('/requisitions')->actingAs($admin)
            ->delete('/requisitions/'.$blocked->id)
            ->assertRedirect('/requisitions');

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('requisitions', ['id' => $blocked->id]);

        $empty = $this->createRequisition();

        $this->actingAs($admin)->delete('/requisitions/'.$empty->id);

        $this->assertDatabaseMissing('requisitions', ['id' => $empty->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'record.deleted_empty',
            'entity_type' => Requisition::class,
            'entity_id' => $empty->id,
        ]);
    }

    public function test_selection_aguardando_e_preterida_com_auditoria_e_ativa_bloqueada(): void
    {
        $secretaria = $this->secretaria();

        $awaiting = $this->createSelection([
            'sitatl' => SelectionStatus::AguardandoConfirmacao->value,
        ]);

        $this->from('/selections')->actingAs($secretaria)
            ->delete('/selections/'.$awaiting->id)
            ->assertRedirect('/selections');

        $this->assertDatabaseMissing('selections', ['id' => $awaiting->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'selection.preterided',
            'entity_type' => Selection::class,
            'entity_id' => $awaiting->id,
        ]);

        $active = $this->createSelection();

        $this->from('/selections')->actingAs($secretaria)
            ->delete('/selections/'.$active->id)
            ->assertRedirect('/selections');

        $this->assertSessionHasWarningContaining('Aguardando Confirmação');
        $this->assertDatabaseHas('selections', ['id' => $active->id]);
    }

    public function test_ctn_017_exclusao_bloqueada_por_fk_oferece_anonimizacao_e_expurgo_preserva_agregados(): void
    {
        $admin = $this->admin();
        $student = $this->createStudent(['nompes' => 'Aluno Com PII']);
        $enrollment = $this->createEnrollment(['student_id' => $student->id]);

        DB::table('students')->where('id', $student->id)->update([
            'created_at' => now()->subYears(20),
            'updated_at' => now()->subYears(20),
        ]);

        $this->from('/')->actingAs($admin)
            ->delete('/students/'.$student->id)
            ->assertRedirect('/');

        // Hard delete bloqueado por FK RESTRICT, mas com alternativa explícita.
        $this->assertSessionHasWarningContaining('anonimiz');
        $this->assertDatabaseHas('students', ['id' => $student->id]);

        $this->artisan('monitoria:purge-personal-data')->assertExitCode(0);

        $clean = $student->fresh();
        $this->assertSame('Titular anonimizado', $clean->nompes);
        $this->assertTrue(str_starts_with((string) $clean->codpes, 'anon-'));

        // Agregado institucional permanece referenciando a identidade anonimizada.
        $this->assertDatabaseHas('enrollments', [
            'id' => $enrollment->id,
            'student_id' => $student->id,
        ]);
    }

    public function test_modal_de_confirmacao_exibe_resumo_sem_digitacao_de_excluir(): void
    {
        $html = View::make('partials.deleteConfirm', [
            'modalId' => 'deleteTeste',
            'action' => '/schoolclasses/1',
            'entityLabel' => 'a turma 2026101 (MAC0101)',
            'dependencies' => [
                ['label' => 'inscrições', 'count' => 2],
            ],
        ])->render();

        $this->assertStringContainsString('a turma 2026101 (MAC0101)', $html);
        $this->assertStringContainsString('inscrições: 2', $html);
        $this->assertStringContainsString('Excluir cadastro vazio', $html);
        $this->assertStringContainsString('trilha de auditoria', $html);
        $this->assertStringNotContainsString('name="confirmacao"', $html);
        $this->assertStringNotContainsString('digite', strtolower($html));
    }
}
