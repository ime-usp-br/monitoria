<?php

namespace Tests\Feature\Scenario;

use App\Mail\NotifyStudentAboutSelectionConfirmation;
use App\Enums\SchoolTermStatus;
use App\Models\Frequency;
use App\Models\MailTemplate;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\Selection;
use Illuminate\Support\Facades\Mail;

class SelectionConfirmationScenarioTest extends ScenarioTestCase
{
    protected function elect(array $env, int $enrollmentId, array $extra = []): Selection
    {
        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', array_merge(['enrollment_id' => $enrollmentId], $extra))
            ->assertRedirect();

        return Selection::where('enrollment_id', $enrollmentId)->latest('id')->firstOrFail();
    }

    protected function confirmationTemplate(): MailTemplate
    {
        return MailTemplate::create([
            'name' => 'Convocacao',
            'mail_class' => 'NotifyStudentAboutSelectionConfirmation',
            'description' => 'Convocacao E2E',
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Confirme sua vaga',
            'body' => '<p>{{ $student->nompes }}, confirme em {{ $link }}</p>',
        ]);
    }

    public function test_eleicao_cria_aguardando_confirmacao_sem_frequencias(): void
    {
        $env = $this->seedEnvironment();

        $selection = $this->elect($env, $env['enrollment']->id);

        $this->assertSame('Aguardando Confirmação', $selection->sitatl);
        $this->assertNull($selection->confirmed_at);
        $this->assertSame($env['term']->id, (int) $selection->school_term_id);
        $this->assertSame(0, Frequency::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)->count());
    }

    public function test_disparo_em_lote_grava_confirm_sent_at_e_enfileira_email(): void
    {
        $env = $this->seedEnvironment();
        $this->confirmationTemplate();
        $selection = $this->elect($env, $env['enrollment']->id);

        Mail::fake();

        $this->actingAs($env['secretaria'])
            ->post('/emails/triggerSelectionConfirmations', ['selections_id' => [$selection->id]])
            ->assertRedirect();

        $this->assertNotNull($selection->fresh()->confirm_sent_at);
        $this->runQueuedOutboxJobs();
        Mail::assertQueued(NotifyStudentAboutSelectionConfirmation::class, 1);
    }

    public function test_aluno_dono_confirma_vira_ativo_e_cria_frequencias(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->elect($env, $env['enrollment']->id);

        $this->actingAs($env['aluno'])
            ->post('/selections/'.$selection->id.'/confirm')
            ->assertRedirect('/');

        $selection->refresh();
        $this->assertSame('Ativo', $selection->sitatl);
        $this->assertNotNull($selection->confirmed_at);

        $months = Frequency::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->pluck('month')->sort()->values()->all();
        $this->assertSame([3, 4, 5, 6], $months);
    }

    public function test_aluno_errado_recebe_403_ao_confirmar(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->elect($env, $env['enrollment']->id);

        $outro = $this->aluno();

        $this->actingAs($outro)
            ->post('/selections/'.$selection->id.'/confirm')
            ->assertForbidden();

        $this->assertSame('Aguardando Confirmação', $selection->fresh()->sitatl);
    }

    public function test_aluno_dono_recusa_libera_vaga_e_aluno(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->elect($env, $env['enrollment']->id);

        $this->actingAs($env['aluno'])
            ->post('/selections/'.$selection->id.'/decline')
            ->assertRedirect('/');

        $selection->refresh();
        $this->assertSame('Recusado', $selection->sitatl);
        $this->assertNotNull($selection->declined_at);

        // O aluno recusado volta a poder ser eleito (inclusive em outra turma).
        $t2 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $t2->id]);
        $enrollment2 = $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $t2->id]);

        $nova = $this->elect($env, $enrollment2->id);
        $this->assertSame('Aguardando Confirmação', $nova->sitatl);
        $this->assertNotSame($selection->id, $nova->id);
    }

    public function test_pendente_nao_aparece_em_atestado_nem_avaliacao(): void
    {
        $env = $this->seedEnvironment();
        $this->elect($env, $env['enrollment']->id);

        $this->from('/')->actingAs($env['aluno'])->get('/certificates')
            ->assertRedirect('/');
        $this->assertSessionHasWarningContaining('nenhuma monitoria');

        $resp = $this->actingAs($env['aluno'])->get('/students/selfevaluations');
        $resp->assertOk();
        $this->assertCount(0, $resp->viewData('selections'));
    }

    public function test_turma_com_duas_solicitacoes_grava_requisition_correta(): void
    {        $env = $this->seedEnvironment();

        $instructorA = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $instructorB = $this->createInstructor(['department_id' => $env['department_mac']->id]);

        $class = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $env['department_mac']->id,
            'coddis' => 'MAC0777',
            'instructors' => [$instructorA->id, $instructorB->id],
        ]);

        $this->createRequisition([
            'instructor_id' => $instructorA->id,
            'school_class_id' => $class->id,
            'priority' => 1,
            'requested_number' => 2,
        ]);
        $priority = $this->createRequisition([
            'instructor_id' => $instructorB->id,
            'school_class_id' => $class->id,
            'priority' => 3,
            'requested_number' => 2,
        ]);

        $student = $this->createStudent(['nompes' => 'Aluno Turma Multi']);
        $enrollment = $this->createEnrollment(['student_id' => $student->id, 'school_class_id' => $class->id]);

        $selection = $this->elect($env, $enrollment->id);

        $this->assertSame($priority->id, $selection->requisition_id);

        // A solicitação explícita prevalece sobre a resolução automática.
        $student2 = $this->createStudent(['nompes' => 'Aluno Turma Multi 2']);
        $enrollment2 = $this->createEnrollment(['student_id' => $student2->id, 'school_class_id' => $class->id]);
        $first = Requisition::where('school_class_id', $class->id)->orderBy('id')->firstOrFail();

        $selection2 = $this->elect($env, $enrollment2->id, ['requisition_id' => $first->id]);
        $this->assertSame($first->id, $selection2->requisition_id);
    }

    public function test_ctn_004_confirmacao_e_recusa_sao_recusadas_em_periodo_encerrado(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->elect($env, $env['enrollment']->id);

        $env['term']->update(['status' => SchoolTermStatus::Encerrado->value]);

        $this->actingAs($env['aluno'])
            ->post('/selections/'.$selection->id.'/confirm')
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Encerrado');
        $this->assertSame('Aguardando Confirmação', $selection->fresh()->sitatl);
        $this->assertNull($selection->fresh()->confirmed_at);

        $this->actingAs($env['aluno'])
            ->post('/selections/'.$selection->id.'/decline')
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Encerrado');
        $this->assertSame('Aguardando Confirmação', $selection->fresh()->sitatl);
        $this->assertNull($selection->fresh()->declined_at);
    }
}
