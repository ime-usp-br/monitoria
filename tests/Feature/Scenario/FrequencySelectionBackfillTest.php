<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\SchemaQuarantine;
use App\Services\CertificateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CTN-006 / RGN-004 — vínculo explícito de frequência, backfill legado e
 * reaproveitamento na reposição.
 */
class FrequencySelectionBackfillTest extends ScenarioTestCase
{
    public function test_ctn_006_backfill_vincula_frequencia_legada_a_unica_selecao_candidata(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Ativo',
        ]);

        $frequencyId = $this->insertLegacyFrequency($env, 3, false);

        $this->runBackfillMigration();

        $frequency = DB::table('frequencies')->where('id', $frequencyId)->first();

        $this->assertSame($selection->id, (int) $frequency->selection_id);
        $this->assertSame((int) $env['term']->year, (int) $frequency->year);
        $this->assertDatabaseHas('schema_quarantine', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'frequency_selection_backfilled',
        ]);
        $this->assertDatabaseMissing('schema_rejects', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'ambiguous_selection_backfill',
        ]);
    }

    public function test_ctn_006_backfill_quarentena_quando_ha_duas_selecoes_candidatas(): void
    {
        $env = $this->seedEnvironment();

        $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Ativo',
        ]);
        $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Concluído',
        ]);

        $frequencyId = $this->insertLegacyFrequency($env, 4, false);

        $this->runBackfillMigration();

        $frequency = DB::table('frequencies')->where('id', $frequencyId)->first();

        $this->assertNull($frequency->selection_id, 'Vínculo ambíguo não pode ser inventado.');
        $this->assertSame((int) $env['term']->year, (int) $frequency->year);
        $this->assertDatabaseHas('schema_quarantine', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'ambiguous_selection_backfill',
        ]);
        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'ambiguous_selection_backfill',
        ]);

        $recorded = SchemaQuarantine::countRecorded();
        $rejected = SchemaQuarantine::countRejected();

        $this->runBackfillMigration();

        $this->assertSame($recorded, SchemaQuarantine::countRecorded(), 'Backfill deve ser idempotente.');
        $this->assertSame($rejected, SchemaQuarantine::countRejected(), 'Backfill não deve duplicar rejeitados.');
    }

    public function test_ctn_006_backfill_quarentena_quando_nao_ha_selecao_candidata(): void
    {
        $env = $this->seedEnvironment();

        $frequencyId = $this->insertLegacyFrequency($env, 5, false);

        $this->runBackfillMigration();

        $frequency = DB::table('frequencies')->where('id', $frequencyId)->first();

        $this->assertNull($frequency->selection_id);
        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'ambiguous_selection_backfill',
        ]);
    }

    public function test_atestado_conta_somente_frequencias_do_vinculo(): void
    {
        $env = $this->seedEnvironment();

        $ativo = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Ativo',
        ]);
        $concluido = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Concluído',
        ]);

        $this->createFrequency([
            'selection_id' => $ativo->id,
            'month' => 3,
            'registered' => true,
        ]);

        $service = app(CertificateService::class);

        try {
            $service->assertEligible($concluido);
            $this->fail('Frequência de outro vínculo não pode contar para o atestado.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('frequencia', $this->normalize(
                collect($exception->errors())->flatten()->first()
            ));
        }

        $this->createFrequency([
            'selection_id' => $concluido->id,
            'month' => 4,
            'registered' => true,
        ]);

        $this->assertSame(SelectionStatus::Concluido, $service->assertEligible($concluido));
    }

    public function test_preterir_apaga_apenas_frequencias_do_vinculo_correto(): void
    {
        $env = $this->seedEnvironment();

        $pendente = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Aguardando Confirmação',
        ]);
        $outro = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
            'sitatl' => 'Desligado',
        ]);

        $frequency = $this->createFrequency([
            'selection_id' => $outro->id,
            'month' => 3,
            'registered' => false,
        ]);

        $this->from('/selections')->actingAs($env['secretaria'])
            ->delete('/selections/'.$pendente->id)
            ->assertRedirect();

        $this->assertDatabaseMissing('selections', ['id' => $pendente->id]);
        $this->assertDatabaseHas('frequencies', [
            'id' => $frequency->id,
            'selection_id' => $outro->id,
        ]);
    }

    private function insertLegacyFrequency(array $env, int $month, bool $registered): int
    {
        return (int) DB::table('frequencies')->insertGetId([
            'student_id' => $env['student']->id,
            'school_class_id' => $env['class']->id,
            'school_term_id' => $env['term']->id,
            'selection_id' => null,
            'month' => $month,
            'year' => null,
            'registered' => $registered,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function runBackfillMigration(): void
    {
        if (! class_exists('AddSelectionToFrequencies')) {
            require_once database_path('migrations/2026_11_29_000015_add_selection_to_frequencies.php');
        }

        (new \AddSelectionToFrequencies())->up();
    }
}
