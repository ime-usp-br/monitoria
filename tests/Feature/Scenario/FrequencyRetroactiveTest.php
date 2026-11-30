<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Models\AuditLog;
use App\Models\Frequency;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\URL;

class FrequencyRetroactiveTest extends ScenarioTestCase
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

    public function test_retroativo_permitido_enquanto_periodo_em_andamento_e_auditado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 4,
            'registered' => false,
        ]);

        $updateUrl = URL::signedRoute('frequencies.update', ['frequency' => $frequency->id]);

        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');

        $this->assertSame(1, (int) $frequency->fresh()->registered);

        $log = AuditLog::where('action', AuditLogger::FREQUENCY_CHANGED)
            ->where('entity_id', $frequency->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertFalse($log->before['registered']);
        $this->assertTrue($log->after['registered']);
        $this->assertSame(4, $log->after['month']);
    }

    public function test_retroativo_bloqueado_quando_periodo_encerrado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 4,
            'registered' => false,
        ]);

        $env['term']->status = SchoolTermStatus::Encerrado->value;
        $env['term']->save();

        $updateUrl = URL::signedRoute('frequencies.update', ['frequency' => $frequency->id]);

        $this->from('/frequencies')->patch($updateUrl, ['registered' => 1])->assertRedirect('/frequencies');
        $this->assertSessionHasWarningContaining('Em Andamento');
        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_patch_idempotente_registra_antes_e_depois_sem_alternar()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 4,
            'registered' => false,
        ]);

        $updateUrl = URL::signedRoute('frequencies.update', ['frequency' => $frequency->id]);

        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');
        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');

        $this->assertSame(1, (int) $frequency->fresh()->registered);
        $this->assertSame(2, AuditLog::where('action', AuditLogger::FREQUENCY_CHANGED)->count());
    }

    public function test_patch_sem_registered_explicito_e_rejeitado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 4,
        ]);

        $updateUrl = URL::signedRoute('frequencies.update', ['frequency' => $frequency->id]);

        $this->from('/')->patch($updateUrl)->assertSessionHasErrors('registered');
        $this->assertSame(0, (int) $frequency->fresh()->registered);
    }

    public function test_secretaria_pode_listar_e_retificar_com_auditoria()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency([
            'selection_id' => $selection->id,
            'month' => 4,
            'registered' => false,
        ]);

        $this->actingAs($env['secretaria'])->get('/frequencies')->assertOk();

        $this->actingAs($env['secretaria'])
            ->from('/frequencies')
            ->patch(route('frequencies.update', ['frequency' => $frequency->id]), ['registered' => 1])
            ->assertRedirect('/frequencies');

        $this->assertSame(1, (int) $frequency->fresh()->registered);

        $log = AuditLog::where('action', AuditLogger::FREQUENCY_CHANGED)
            ->where('entity_id', $frequency->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame((string) $env['secretaria']->codpes, (string) $log->actor_codpes);
    }

    public function test_frequencia_recebe_school_term_id_da_turma()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = $this->createFrequency(['selection_id' => $selection->id]);

        $this->assertSame($env['term']->id, $frequency->school_term_id);
        $this->assertTrue(Frequency::whereKey($frequency->id)->where('school_term_id', $env['term']->id)->exists());
    }

    public function test_ctn_006_frequencia_reaproveitada_mantem_retificacao_e_novo_vinculo()
    {
        $env = $this->seedEnvironment();

        $anterior = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $frequency = Frequency::createFromSelection($anterior)[1];

        $anterior->update(['sitatl' => 'Desligado']);

        $novo = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        Frequency::createFromSelection($novo);

        $frequency->refresh();
        $this->assertSame($novo->id, (int) $frequency->selection_id);
        $this->assertSame((int) $env['term']->year, (int) $frequency->year);

        $updateUrl = URL::signedRoute('frequencies.update', ['frequency' => $frequency->id]);

        $this->from('/')->patch($updateUrl, ['registered' => 1])->assertRedirect('/');

        $this->assertSame(1, (int) $frequency->fresh()->registered);
    }
}
