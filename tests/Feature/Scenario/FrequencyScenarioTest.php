<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\Frequency;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\Selection;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Support\PublicLink;
use Carbon\Carbon;

class FrequencyScenarioTest extends ScenarioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 11, 23, 12, 0, 0, config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_cen_frequency_001_index_lista_selecoes_ativo_do_docente_autenticado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        // selection of another instructor
        $otherInstructor = $this->createInstructor();
        $otherClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'coddis' => 'MAC0202',
            'instructors' => [$otherInstructor->id],
        ]);
        $otherReq = $this->createRequisition(['instructor_id' => $otherInstructor->id, 'school_class_id' => $otherClass->id]);
        $otherStudent = $this->createStudent(['nompes' => 'Outro Monitor']);
        $otherEnrollment = $this->createEnrollment(['student_id' => $otherStudent->id, 'school_class_id' => $otherClass->id]);
        $this->createSelection(['enrollment_id' => $otherEnrollment->id]);

        $resp = $this->actingAs($env['docente'])->get('/frequencies');

        $resp->assertOk();
        $selections = $resp->viewData('selections');
        $this->assertTrue($selections->contains('id', $selection->id));
        $this->assertFalse($selections->contains(fn ($s) => $s->student_id === $otherStudent->id));
    }

    public function test_cen_frequency_002_index_libera_secretaria_e_bloqueia_outros_papeis()
    {
        $this->createOpenTerm();
        $secretaria = $this->secretaria();
        $aluno = $this->aluno();

        $this->actingAs($secretaria)->get('/frequencies')->assertOk();
        $this->actingAs($aluno)->get('/frequencies')->assertForbidden();
    }

    public function test_cen_frequency_003_show_via_url_assinada_valida()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $url = PublicLink::frequencyShow($env['class'], $env['student']->id);

        $this->get($url)->assertOk();
    }

    public function test_cen_frequency_004_show_via_docente_autenticado_instrutor_da_turma()
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        // instrutor da turma
        $this->actingAs($env['docente'])
            ->get('/frequencies/'.$env['class']->id.'/'.$env['student']->id)
            ->assertOk();

        // docente que não ministra a disciplina
        $outside = $this->docente();
        $this->from('/')->actingAs($outside)
            ->get('/frequencies/'.$env['class']->id.'/'.$env['student']->id)
            ->assertRedirect('/');
        $this->assertSessionHasWarningContaining('ministra');
    }

    public function test_cen_frequency_005_show_negado_para_tutor_que_nao_pertence_a_turma()
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $intruder = $this->createStudent(['nompes' => 'Intruso']);

        $this->from('/')->actingAs($env['docente'])
            ->get('/frequencies/'.$env['class']->id.'/'.$intruder->id)
            ->assertRedirect('/');
        $this->assertSessionHasWarningContaining('não pertence');
    }

    public function test_cen_frequency_006_update_alterna_registered_via_url_assinada()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $confirmUrl = PublicLink::frequencyConfirm($frequency);
        $updateUrl = PublicLink::frequencyUpdate($frequency);

        $this->get($confirmUrl)->assertOk()->assertSee('Confirmar Frequência');
        $this->assertSame(0, (int) $frequency->fresh()->registered);

        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');
        $this->assertSame(1, (int) $frequency->fresh()->registered);

        // repetição idempotente: o mesmo payload não alterna o estado
        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');
        $this->assertSame(1, (int) $frequency->fresh()->registered);

        $this->from('/')->patch($updateUrl, ['registered' => 0])->assertRedirect('/');
        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_cen_frequency_007_update_bloqueado_quando_selecao_nao_ativa()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Concluido']);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => min(12, now()->month + 1),
        ]);

        $confirmUrl = PublicLink::frequencyConfirm($frequency);
        $updateUrl = PublicLink::frequencyUpdate($frequency);

        $this->get($confirmUrl)->assertOk()->assertSee('Esta monitoria encontra-se com status Concluido.');
        $this->from('/frequencies')->patch($updateUrl, ['registered' => 1])->assertRedirect('/frequencies');
        $this->assertSessionHasWarningContaining('status');
        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_cen_frequency_008_update_bloqueado_para_mes_futuro()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => min(12, now()->month + 1),
        ]);

        $confirmUrl = PublicLink::frequencyConfirm($frequency);
        $updateUrl = PublicLink::frequencyUpdate($frequency);

        $this->get($confirmUrl)->assertOk()->assertSee('liberada');
        $this->from('/frequencies')->patch($updateUrl, ['registered' => 1])->assertRedirect('/frequencies');
        $this->assertSessionHasWarningContaining('liberada');
        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_cen_frequency_009_update_bloqueado_antes_do_dia_20_do_mes()
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 10, 12, 0, 0, config('app.timezone')));

        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => now()->month,
        ]);

        $confirmUrl = PublicLink::frequencyConfirm($frequency);
        $updateUrl = PublicLink::frequencyUpdate($frequency);

        $this->get($confirmUrl)->assertOk()->assertSee('liberada');
        $this->from('/frequencies')->patch($updateUrl, ['registered' => 1])->assertRedirect('/frequencies');
        $this->assertSessionHasWarningContaining('liberada');
    }

    public function test_cen_frequency_010_update_liberado_a_partir_do_dia_20()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
        ]);

        $confirmUrl = PublicLink::frequencyConfirm($frequency);
        $updateUrl = PublicLink::frequencyUpdate($frequency);

        $this->get($confirmUrl)->assertOk();
        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');
        $this->assertSame(1, (int) $frequency->fresh()->registered);
    }

    public function test_cen_frequency_011_update_requer_autorizacao()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency(['selection_id' => $selection->id]);

        // sem URL assinada e sem usuário => 403 na confirmação e na atualização
        $this->get('/frequencies/'.$frequency->id)->assertForbidden();
        $this->patch('/frequencies/'.$frequency->id, ['registered' => 1])->assertForbidden();
    }

    public function test_cen_frequency_012_update_autenticado_como_instrutor_alterna_registered()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $this->actingAs($env['docente'])
            ->get(route('frequencies.confirm', ['frequency' => $frequency->id]))
            ->assertOk();

        $this->actingAs($env['docente'])
            ->from('/frequencies')
            ->patch(route('frequencies.update', ['frequency' => $frequency->id]), ['registered' => 1])
            ->assertRedirect('/frequencies');

        $this->assertSame(1, (int) $frequency->fresh()->registered);
    }

    public function test_cen_frequency_013_update_autenticado_sem_ser_instrutor_recebe_403()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => now()->month,
        ]);

        $this->actingAs($this->docente())
            ->get(route('frequencies.confirm', ['frequency' => $frequency->id]))
            ->assertForbidden();

        $this->actingAs($this->docente())
            ->patch(route('frequencies.update', ['frequency' => $frequency->id]), ['registered' => 1])
            ->assertForbidden();

        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_ctn_007_link_assinado_identifica_docente_responsavel_e_registra_historico()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $this->from('/')
            ->patch(PublicLink::frequencyUpdate($frequency), ['registered' => 1])
            ->assertRedirect('/');

        $fresh = $frequency->fresh();
        $this->assertSame(1, (int) $fresh->registered);
        $this->assertSame((string) $env['instructor']->codpes, (string) $fresh->actor_codpes);
        $this->assertSame($env['instructor']->nome_exibicao, $fresh->actor_name);
        $this->assertSame('Docente', $fresh->actor_role);
        $this->assertNotNull($fresh->registered_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::FREQUENCY_CHANGED,
            'entity_type' => Frequency::class,
            'entity_id' => $frequency->id,
            'actor_codpes' => (string) $env['instructor']->codpes,
        ]);

        $log = AuditLog::where('action', AuditLogger::FREQUENCY_CHANGED)
            ->where('entity_id', $frequency->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertFalse($log->before['registered']);
        $this->assertTrue($log->after['registered']);

        $this->get(PublicLink::frequencyShow($env['class'], $env['student']->id))
            ->assertOk()
            ->assertSee('Histórico de retificações')
            ->assertSee($env['instructor']->nome_exibicao)
            ->assertSee('Ausente')
            ->assertSee('Presente');
    }

    public function test_ctn_007_secretaria_autenticada_e_identificada_no_registro()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $this->actingAs($env['secretaria'])
            ->from('/frequencies')
            ->patch(route('frequencies.update', ['frequency' => $frequency->id]), ['registered' => 1])
            ->assertRedirect('/frequencies');

        $fresh = $frequency->fresh();
        $this->assertSame(1, (int) $fresh->registered);
        $this->assertSame((string) $env['secretaria']->codpes, (string) $fresh->actor_codpes);
        $this->assertSame($env['secretaria']->nome_exibicao, $fresh->actor_name);
        $this->assertSame('Secretaria', $fresh->actor_role);

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::FREQUENCY_CHANGED,
            'entity_id' => $frequency->id,
            'actor_id' => $env['secretaria']->id,
            'actor_codpes' => (string) $env['secretaria']->codpes,
        ]);
    }

    public function test_ctn_007_retificacao_recusada_fora_de_em_andamento_sem_autoria()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 6,
            'registered' => false,
        ]);

        $env['term']->status = 'Encerrado';
        $env['term']->save();

        $this->from('/frequencies')
            ->patch(PublicLink::frequencyUpdate($frequency), ['registered' => 1])
            ->assertRedirect('/frequencies');

        $this->assertSessionHasWarningContaining('Em Andamento');

        $fresh = $frequency->fresh();
        $this->assertSame(0, (int) $fresh->registered);
        $this->assertNull($fresh->actor_codpes);
        $this->assertSame(0, AuditLog::where('action', AuditLogger::FREQUENCY_CHANGED)->count());
    }

    public function test_ctn_006_reposicao_reaproveita_frequencias_sem_duplicar_meses()
    {
        $env = $this->seedEnvironment();

        $anterior = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $criadas = Frequency::createFromSelection($anterior);
        $ids = collect($criadas)->pluck('id')->sort()->values()->all();

        $anterior->update(['sitatl' => 'Desligado']);

        $novo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $reaproveitadas = Frequency::createFromSelection($novo);

        $frequencias = Frequency::where('student_id', $novo->student_id)
            ->where('school_class_id', $novo->school_class_id)
            ->orderBy('month')
            ->get();

        $this->assertCount(4, $frequencias);
        $this->assertCount(4, $frequencias->pluck('month')->unique());
        $this->assertSame($ids, $frequencias->pluck('id')->sort()->values()->all());
        $this->assertCount(4, $reaproveitadas);

        foreach ($frequencias as $frequency) {
            $this->assertSame($novo->id, (int) $frequency->selection_id);
            $this->assertSame((int) $env['term']->year, (int) $frequency->year);
        }
    }
}