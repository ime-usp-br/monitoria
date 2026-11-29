<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\Frequency;
use App\Models\InstructorEvaluation;
use App\Models\SelfEvaluation;
use App\Models\Selection;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;

/**
 * P0-C12 — Preterir (só Aguardando) vs Desligar (só Ativo, meses futuros),
 * fim da re-seleção destrutiva, reeleição como novo registro e alertas.
 */
class SelectionLifecycleScenarioTest extends ScenarioTestCase
{
    public function test_desligar_apaga_apenas_meses_futuros_nao_registrados_e_preserva_avaliacoes(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $current = (int) date('n');
        $past = $current > 1 ? $current - 1 : null;
        $future = $current < 12 ? $current + 1 : null;
        $futureRegistered = $current < 11 ? $current + 2 : null;

        $this->createFrequency(['selection_id' => $selection->id, 'month' => $current, 'registered' => true]);
        if ($past !== null) {
            $this->createFrequency(['selection_id' => $selection->id, 'month' => $past, 'registered' => false]);
        }
        if ($future !== null) {
            $this->createFrequency(['selection_id' => $selection->id, 'month' => $future, 'registered' => false]);
        }
        if ($futureRegistered !== null) {
            $this->createFrequency(['selection_id' => $selection->id, 'month' => $futureRegistered, 'registered' => true]);
        }
        SelfEvaluation::create(['selection_id' => $selection->id, 'student_amount' => 1, 'homework_amount' => 1, 'workload' => 1]);
        InstructorEvaluation::create(['selection_id' => $selection->id, 'ease_of_contact' => 1, 'efficiency' => 1, 'reliability' => 1, 'overall' => 1]);

        $this->actingAs($env['secretaria'])
            ->patch('/tutors/revoke/'.$selection->id, ['motdes' => 'Remanejamento'])
            ->assertRedirect();

        $selection->refresh();
        $this->assertSame('Desligado', $selection->sitatl);
        $this->assertSame('Remanejamento', $selection->motdes);
        $this->assertNotNull($selection->dtafimvin);

        // Mês corrente e passado preservados.
        $this->assertSame(1, Frequency::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->where('month', $current)->count());
        if ($past !== null) {
            $this->assertSame(1, Frequency::where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('month', $past)->count());
        }

        if ($future !== null) {
            // Futuro não registrado some.
            $this->assertSame(0, Frequency::where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('month', $future)->count());
        }
        if ($futureRegistered !== null) {
            // Futuro registrado permanece.
            $this->assertSame(1, Frequency::where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('month', $futureRegistered)->count());
        }

        $this->assertSame(1, SelfEvaluation::whereBelongsTo($selection)->count());
        $this->assertSame(1, InstructorEvaluation::whereBelongsTo($selection)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SELECTION_DISMISSED,
            'entity_id' => $selection->id,
        ]);
    }

    public function test_reeleicao_pos_desligamento_cria_novo_registro_preservando_o_anterior(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['secretaria'])
            ->patch('/tutors/revoke/'.$selection->id, ['motdes' => 'Remanejamento'])
            ->assertRedirect();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $registros = Selection::where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->orderBy('id')->get();

        $this->assertCount(2, $registros);
        $this->assertSame('Desligado', $registros[0]->sitatl);
        $this->assertSame('Aguardando Confirmação', $registros[1]->sitatl);
        $this->assertNotSame($registros[0]->id, $registros[1]->id);
    }

    public function test_preterir_so_permitido_para_aguardando_confirmacao(): void
    {
        $env = $this->seedEnvironment();
        $ativo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->delete('/selections/'.$ativo->id)
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Aguardando Confirmação');
        $this->assertDatabaseHas('selections', ['id' => $ativo->id]);

        $outro = $this->createStudent(['nompes' => 'Aluno Pendente']);
        $outraTurma = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0555']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $outraTurma->id]);
        $outraInscricao = $this->createEnrollment(['student_id' => $outro->id, 'school_class_id' => $outraTurma->id]);
        $pendente = $this->createSelection([
            'enrollment_id' => $outraInscricao->id,
            'sitatl' => 'Aguardando Confirmação',
        ]);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->delete('/selections/'.$pendente->id)
            ->assertRedirect();

        $this->assertDatabaseMissing('selections', ['id' => $pendente->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SELECTION_PRETERIDED,
            'entity_id' => $pendente->id,
        ]);
    }

    public function test_unicidade_no_banco_impede_duas_monitorias_vigentes_por_aluno_no_semestre(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $outraTurma = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0666']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $outraTurma->id]);
        $outraInscricao = $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $outraTurma->id]);

        $bloqueou = false;

        try {
            $this->createSelection(['enrollment_id' => $outraInscricao->id]);
        } catch (QueryException $e) {
            $bloqueou = true;
        }

        $this->assertTrue($bloqueou, 'O UNIQUE (student_id, school_term_id, vigente) deveria bloquear.');
        $this->assertSame(1, Selection::where('student_id', $env['student']->id)->count());
    }

    public function test_monitores_mostra_alerta_de_aguardando_e_convocacao_vencida(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Aguardando Confirmação',
        ]);
        $selection->confirm_sent_at = now()->subDays(4);
        $selection->save();

        $resp = $this->actingAs($env['secretaria'])->get('/tutors');

        $resp->assertOk();
        $resp->assertSee('aguardam confirmação');
        $resp->assertSee('Convocação vencida');
        $resp->assertSee('Aguardando Confirmação');
    }

    /**
     * CTN-003 — o encerramento manual pela tela executa a mesma cascata
     * transacional do scheduler: não resta seleção `Ativo`, pendências
     * seguem no fluxo de decadência com aviso e o efeito é auditado.
     */
    public function test_ctn_003_encerramento_manual_executa_cascata_e_registra_efeito(): void
    {
        $env = $this->seedEnvironment();
        $ativo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $pendenteEnrollment = $this->createEnrollment(['school_class_id' => $env['class']->id]);
        $pendente = $this->createSelection([
            'enrollment_id' => $pendenteEnrollment->id,
            'sitatl' => 'Aguardando Confirmação',
        ]);
        $pendente->confirm_sent_at = now()->subDays(4);
        $pendente->save();

        $this->actingAs($env['secretaria'])
            ->patch('/schoolterms/'.$env['term']->id, $this->termPayload($env['term'], 'Encerrado'))
            ->assertRedirect('/schoolterms');

        $this->assertSame('Encerrado', $env['term']->fresh()->status);
        $this->assertSame('Concluído', $ativo->fresh()->sitatl);
        $this->assertSame('Aguardando Confirmação', $pendente->fresh()->sitatl);

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SCHOOL_TERM_UPDATED,
            'entity_id' => $env['term']->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SELECTION_CONCLUDED,
            'entity_id' => $ativo->id,
        ]);

        // A pendência permanece visível no fluxo de decadência com aviso.
        $this->actingAs($env['secretaria'])->get('/tutors')
            ->assertOk()
            ->assertSee('Convocação vencida');
    }

    /**
     * A reabertura (Encerrado → Em Andamento) reconcilia seleções `Ativo`
     * incompatíveis antes de gravar o novo estado (INV-002).
     */
    public function test_reabertura_reconcilia_selecoes_ativo_antes_de_gravar_em_andamento(): void
    {
        $env = $this->seedEnvironment();

        $env['term']->status = 'Encerrado';
        $env['term']->save();

        $incompativel = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Ativo',
        ]);

        $this->actingAs($env['admin'])
            ->patch('/schoolterms/'.$env['term']->id, $this->termPayload($env['term'], 'Em Andamento', [
                'justificativa' => 'Reabertura autorizada pela Comissão.',
            ]))
            ->assertRedirect('/schoolterms');

        $this->assertSame('Em Andamento', $env['term']->fresh()->status);
        $this->assertSame('Concluído', $incompativel->fresh()->sitatl);
        $this->assertSame(
            0,
            Selection::whereHas('schoolclass', fn ($query) => $query->whereBelongsTo($env['term']))
                ->where('sitatl', 'Ativo')
                ->count()
        );
    }

    /**
     * FIS-001 — o estado recebido do controlador pode divergir do banco entre
     * a carga e a transação. A reabertura deve decidir a reconciliação pelo
     * estado real lido sob `lockForUpdate`, e não pelo estado obsoleto; do
     * contrário, um período já reaberto por outra transação teria seleções
     * `Ativo` legítimas concluídas em massa.
     */
    public function test_fis_001_reabertura_revalida_estado_sob_lock_e_nao_reconcilia_periodo_ja_aberto(): void
    {
        $env = $this->seedEnvironment();

        $legitimo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $env['term']->status = 'Encerrado';
        $env['term']->save();

        // Modelo obsoleto representando a carga do controlador (Encerrado).
        $stale = \App\Models\SchoolTerm::find($env['term']->id);
        $this->assertSame(SchoolTermStatus::Encerrado, $stale->status_enum);

        // Outra transação concorrente reabriu o período antes do lock.
        \App\Models\SchoolTerm::whereKey($env['term']->id)->update([
            'status' => SchoolTermStatus::EmAndamento->value,
        ]);

        $this->actingAs($env['admin']);

        app(\App\Services\SchoolTermService::class)->update($stale, [
            'status' => SchoolTermStatus::EmAndamento->value,
            'justificativa' => 'Reabertura já aplicada por requisição concorrente.',
        ]);

        $this->assertSame(SchoolTermStatus::EmAndamento->value, $env['term']->fresh()->status);
        $this->assertSame(
            SelectionStatus::Ativo->value,
            $legitimo->fresh()->sitatl,
            'Seleção Ativo de período aberto não pode ser reconciliada por estado obsoleto.'
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function termPayload(\App\Models\SchoolTerm $term, string $status, array $overrides = []): array
    {
        return array_merge([
            'year' => $term->year,
            'period' => $term->period,
            'status' => $status,
            'max_enrollments' => $term->max_enrollments,
            'started_at' => $term->started_at,
            'finished_at' => $term->finished_at,
            'start_date_requisitions' => $term->start_date_requisitions,
            'end_date_requisitions' => $term->end_date_requisitions,
            'start_date_enrollments' => $term->start_date_enrollments,
            'end_date_enrollments' => $term->end_date_enrollments,
            'start_date_evaluations' => $term->start_date_evaluations,
            'end_date_evaluations' => $term->end_date_evaluations,
        ], $overrides);
    }
}
