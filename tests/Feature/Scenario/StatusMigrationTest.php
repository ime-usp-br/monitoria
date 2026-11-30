<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\SchemaQuarantine;
use App\Models\SchoolTerm;
use App\Models\Selection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

    /**
     * CTN-037 — após a normalização, o banco mantém CHECKs compatíveis com o
     * vocabulário canônico e com as grafias legadas mapeadas pelo enum.
     */
    public function test_ctn_037_checks_de_dominio_estao_presentes_apos_normalizacao(): void
    {
        foreach ([
            ['school_terms', 'school_terms_status_check'],
            ['selections', 'selections_sitatl_check'],
            ['requisitions', 'requisitions_priority_check'],
        ] as [$table, $constraint]) {
            $this->assertTrue(
                DB::table('information_schema.TABLE_CONSTRAINTS')
                    ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                    ->where('TABLE_NAME', $table)
                    ->where('CONSTRAINT_NAME', $constraint)
                    ->exists(),
                "{$constraint} ausente."
            );
        }

        $legacy = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2027,
            'period' => '1° Semestre',
            'status' => 'Aberto',
        ]));

        $this->assertSame('Aberto', $legacy->fresh()->status);
        $this->assertSame(SchoolTermStatus::EmAndamento, $legacy->fresh()->status_enum);
    }

    public function test_saneamento_do_schema_e_idempotente_e_auditavel(): void
    {        $this->assertTrue(Schema::hasTable('schema_quarantine'));
        $this->assertTrue(Schema::hasTable('schema_rejects'));

        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass(['school_term_id' => $term->id]);
        $student = $this->createStudent();
        $enrollment = $this->createEnrollment([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
        ]);
        $requisition = $this->createRequisition(['school_class_id' => $class->id]);

        $attributes = [
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'enrollment_id' => $enrollment->id,
            'requisition_id' => $requisition,
            'sitatl' => 'Desligado',
        ];

        $kept = $this->createSelection($attributes);
        $duplicate = $this->createSelection($attributes);

        foreach ([
            ['QuarantineSchemaViolations', '2026_11_29_000018_quarantine_schema_violations.php'],
            ['BackfillSchemaInvariants', '2026_11_29_000019_backfill_schema_invariants.php'],
            ['QuarantineSchemaViolations', '2026_11_29_000018_quarantine_schema_violations.php'],
            ['BackfillSchemaInvariants', '2026_11_29_000019_backfill_schema_invariants.php'],
        ] as [$class_, $file]) {
            if (! class_exists($class_)) {
                require_once database_path('migrations/'.$file);
            }

            (new $class_())->up();
        }

        $this->assertSame(1, Selection::where([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'school_term_id' => $term->id,
        ])->count());

        $this->assertSame($kept->id, (int) Selection::where([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'school_term_id' => $term->id,
        ])->value('id'));

        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'selections',
            'record_id' => $duplicate->id,
            'reason' => 'duplicate_selection_group',
        ]);

        $recorded = SchemaQuarantine::countRecorded();
        $rejected = SchemaQuarantine::countRejected();

        if (! class_exists('QuarantineSchemaViolations')) {
            require_once database_path('migrations/2026_11_29_000018_quarantine_schema_violations.php');
        }
        if (! class_exists('BackfillSchemaInvariants')) {
            require_once database_path('migrations/2026_11_29_000019_backfill_schema_invariants.php');
        }

        (new \QuarantineSchemaViolations())->up();
        (new \BackfillSchemaInvariants())->up();

        $this->assertSame($recorded, SchemaQuarantine::countRecorded());
        $this->assertSame($rejected, SchemaQuarantine::countRejected());
    }
}
