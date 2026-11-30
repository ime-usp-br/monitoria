<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\CertificateRequest;
use App\Models\InstructorEvaluation;
use App\Models\Selection;
use App\Services\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class AuditLogScenarioTest extends ScenarioTestCase
{
    public function test_selection_creation_records_actor_entity_and_after_state(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $selection = $this->createSelection();

        $log = app(AuditLogger::class)->selectionCreated($selection);

        $this->assertDatabaseHas('audit_logs', [
            'id' => $log->id,
            'actor_id' => $admin->id,
            'actor_codpes' => (string) $admin->codpes,
            'action' => AuditLogger::SELECTION_CREATED,
            'entity_type' => \App\Models\Selection::class,
            'entity_id' => $selection->id,
        ]);

        $log->refresh();
        $this->assertNull($log->before);
        $this->assertSame($selection->student_id, $log->after['student_id']);
        $this->assertSame($selection->sitatl, $log->after['sitatl']);
    }

    public function test_audit_rows_are_immutable_after_creation(): void
    {
        $admin = $this->admin();
        $log = app(AuditLogger::class)->selectionCreated($this->createSelection(), $admin);

        try {
            $log->action = 'adulterado';
            $log->save();
            $this->fail('A atualização de audit_logs deveria falhar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('imutáveis', $e->getMessage());
        }

        try {
            $log->delete();
            $this->fail('A exclusão de audit_logs deveria falhar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('não podem ser excluídos', $e->getMessage());
        }

        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'action' => AuditLogger::SELECTION_CREATED]);
    }

    public function test_frequency_changed_keeps_only_relevant_before_and_after_fields(): void
    {
        $frequency = $this->createFrequency();
        $log = app(AuditLogger::class)->frequencyChanged(
            $frequency,
            ['registered' => false, 'month' => $frequency->month, 'senha' => 'nao-registrar'],
            ['registered' => true, 'month' => $frequency->month, 'token' => 'nao-registrar']
        );

        $log->refresh();

        $this->assertSame([
            'student_id' => $frequency->student_id,
            'school_class_id' => $frequency->school_class_id,
            'month' => $frequency->month,
            'registered' => false,
        ], $log->before);
        $this->assertSame([
            'student_id' => $frequency->student_id,
            'school_class_id' => $frequency->school_class_id,
            'month' => $frequency->month,
            'registered' => true,
        ], $log->after);
    }

    public function test_transaction_rollback_does_not_leave_orphan_log(): void
    {
        $admin = $this->admin();
        $selection = $this->createSelection();

        try {
            DB::transaction(function () use ($selection, $admin) {
                app(AuditLogger::class)->selectionCreated($selection, $admin);
                throw new RuntimeException('rollback proposital');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback proposital', $e->getMessage());
        }

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_gate_visualizar_auditoria_allows_admin_and_secretaria_only(): void
    {
        $this->assertTrue(Gate::forUser($this->admin())->allows('visualizar auditoria'));
        $this->assertTrue(Gate::forUser($this->secretaria())->allows('visualizar auditoria'));
        $this->assertFalse(Gate::forUser($this->createUser('Docente'))->allows('visualizar auditoria'));
        $this->assertFalse(Gate::forUser($this->createUser('Aluno'))->allows('visualizar auditoria'));
    }

    public function test_ctn_005_excecao_auditada_registra_ator_papel_motivo_periodo_e_resultado(): void
    {
        $secretaria = $this->secretaria();
        $selection = $this->createSelection();
        $term = $this->createClosedTerm();

        $log = app(AuditLogger::class)->selectionExceptionUsed(
            $selection,
            $term,
            'Recomposição autorizada pela Secretaria',
            $secretaria
        );

        $this->assertDatabaseHas('audit_logs', [
            'id' => $log->id,
            'actor_id' => $secretaria->id,
            'actor_codpes' => (string) $secretaria->codpes,
            'action' => AuditLogger::SELECTION_EXCEPTION_USED,
            'entity_type' => \App\Models\Selection::class,
            'entity_id' => $selection->id,
        ]);

        $log->refresh();

        $this->assertSame('Recomposição autorizada pela Secretaria', $log->after['reason']);
        $this->assertSame('accepted', $log->after['result']);
        $this->assertSame((int) $term->id, (int) $log->after['school_term_id']);
        $this->assertSame($term->period, $log->after['period']);
        $this->assertSame((int) $term->year, (int) $log->after['year']);
        $this->assertSame('Secretaria', $log->after['role']);
        $this->assertContains('Secretaria', $log->after['roles']);
    }

    public function test_ctn_007_historico_de_frequencia_preserva_ator_e_antes_depois(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $logger = app(AuditLogger::class);

        $log = $logger->frequencyChanged(
            $frequency,
            ['month' => 6, 'registered' => false],
            ['month' => 6, 'registered' => true],
            null,
            ['actor_codpes' => (string) $env['instructor']->codpes]
        );

        $this->assertSame((string) $env['instructor']->codpes, (string) $log->actor_codpes);
        $this->assertNull($log->actor_id);
        $this->assertSame(\App\Models\Frequency::class, $log->entity_type);
        $this->assertSame($frequency->id, $log->entity_id);

        $history = $logger->frequencyHistoryFor((int) $env['student']->id, (int) $env['class']->id);

        $this->assertCount(1, $history);
        $this->assertSame($env['instructor']->nome_exibicao, $history->first()['actor_name']);
        $this->assertSame((string) $env['instructor']->codpes, $history->first()['actor_codpes']);
        $this->assertSame(6, $history->first()['month']);
        $this->assertFalse($history->first()['before_registered']);
        $this->assertTrue($history->first()['after_registered']);
    }

    public function test_ctn_010_auditoria_registra_snapshot_de_autoria_em_avaliacao_e_atestado(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $snapshot = $selection->responsibleInstructorSnapshot();

        $this->assertSame((int) $env['instructor']->id, (int) $selection->fresh()->instructor_id);
        $this->assertSame($env['instructor']->nome_exibicao, $snapshot['instructor_name_snapshot']);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $snapshot['instructor_role_snapshot']);

        $evaluation = InstructorEvaluation::create(array_merge($snapshot, [
            'selection_id' => $selection->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]));

        $evaluationLog = app(AuditLogger::class)->instructorEvaluationSubmitted($evaluation, 'created', $env['secretaria']);
        $evaluationLog->refresh();

        $this->assertSame((int) $env['instructor']->id, $evaluationLog->after['instructor_id']);
        $this->assertSame($snapshot['instructor_name_snapshot'], $evaluationLog->after['instructor_name_snapshot']);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $evaluationLog->after['instructor_role_snapshot']);

        $certificateRequest = CertificateRequest::create(array_merge($snapshot, [
            'selection_id' => $selection->id,
            'requested_by_user_id' => $env['aluno']->id,
            'requested_codpes' => (string) $env['aluno']->codpes,
            'school_term_id' => $env['term']->id,
            'requested_at' => now(),
            'status' => CertificateRequest::STATUS_PENDENTE,
            'protocol' => '20261129-AUDITLOG10',
        ]));

        $certificateLog = app(AuditLogger::class)->certificateRequested($certificateRequest, $env['secretaria']);
        $certificateLog->refresh();

        $this->assertSame((int) $env['instructor']->id, $certificateLog->after['instructor_id']);
        $this->assertSame($snapshot['instructor_name_snapshot'], $certificateLog->after['instructor_name_snapshot']);
        $this->assertSame(Selection::RESPONSIBLE_ROLE, $certificateLog->after['instructor_role_snapshot']);
    }

    public function test_ctn_021_negativa_de_impersonacao_em_producao_fica_na_trilha(): void
    {
        $env = $this->seedEnvironment();
        $originalEnv = $this->app['env'];

        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);

        try {
            $this->actingAs($env['admin'])->post('/loginas', [
                'codpes' => $env['aluno']->codpes,
                'reason' => 'Tentativa em produção',
                'expires_at' => now()->addMinutes(10)->toDateTimeString(),
            ])->assertForbidden();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::IMPERSONATION_DENIED,
            'actor_id' => $env['admin']->id,
        ]);
    }

    public function test_ctn_022_trilha_registra_inicio_fim_ator_alvo_motivo_e_expiracao(): void
    {
        $actor = $this->admin();
        $target = $this->aluno();
        $expiresAt = Carbon::parse('2026-12-31 23:59:00');
        $logger = app(AuditLogger::class);

        $start = $logger->impersonationStarted(
            $actor,
            (string) $target->codpes,
            'Suporte excepcional',
            $expiresAt,
            $target
        );
        $start->refresh();

        $this->assertSame(AuditLogger::IMPERSONATION_STARTED, $start->action);
        $this->assertSame($actor->id, $start->actor_id);
        $this->assertSame((string) $target->codpes, $start->after['target_codpes']);
        $this->assertSame('Suporte excepcional', $start->after['reason']);
        $this->assertSame($expiresAt->toIso8601String(), $start->after['expires_at']);

        $end = $logger->impersonationEnded(
            $actor,
            (string) $target->codpes,
            [
                'actor_id' => $actor->id,
                'actor_codpes' => (string) $actor->codpes,
                'target_codpes' => (string) $target->codpes,
                'target_id' => $target->id,
                'reason' => 'Suporte excepcional',
                'expires_at' => $expiresAt->toIso8601String(),
                'started_at' => now()->toIso8601String(),
            ],
            $target
        );
        $end->refresh();

        $this->assertSame(AuditLogger::IMPERSONATION_ENDED, $end->action);
        $this->assertSame($actor->id, $end->actor_id);
        $this->assertSame((string) $target->codpes, $end->after['target_codpes']);
        $this->assertSame('Suporte excepcional', $end->after['reason']);
        $this->assertSame($expiresAt->toIso8601String(), $end->after['expires_at']);
        $this->assertNotNull($end->after['ended_at']);
    }
}
