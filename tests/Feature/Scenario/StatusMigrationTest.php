<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\SchoolTerm;

class StatusMigrationTest extends ScenarioTestCase
{
    public function test_migration_normalizes_legacy_values_and_down_reverts(): void
    {
        $term = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2025,
            'period' => '2° Semestre',
            'status' => 'Aberto',
        ]));

        $preparation = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2024,
            'period' => '2° Semestre',
            'status' => SchoolTermStatus::EmPreparacao->value,
        ]));

        $selection = $this->createSelection();
        $selection->update(['sitatl' => 'Concluido']);

        if (! class_exists('NormalizeLegacyStatuses')) {
            require_once database_path('migrations/2026_11_29_000000_normalize_legacy_statuses.php');
        }

        $migration = new \NormalizeLegacyStatuses();
        $migration->up();

        $this->assertSame('Em Andamento', $term->fresh()->status);
        $this->assertSame(SchoolTermStatus::EmAndamento, $term->fresh()->status_enum);
        $this->assertSame('Concluído', $selection->fresh()->sitatl);
        $this->assertSame(SelectionStatus::Concluido, $selection->fresh()->status_enum);
        $this->assertSame('Em Preparação', $preparation->fresh()->status);

        $migration->down();

        $this->assertSame('Aberto', $term->fresh()->status);
        $this->assertSame(SchoolTermStatus::EmAndamento, $term->fresh()->status_enum);
        $this->assertSame('Concluido', $selection->fresh()->sitatl);
        $this->assertSame('Em Preparação', $preparation->fresh()->status);
    }
}
