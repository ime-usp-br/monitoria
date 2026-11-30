<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscipline;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CTN-024 / RGN-017 — reconciliação determinística de inscrições legadas e
 * unicidade da inscrição lógica por disciplina (ETP-041).
 */
class EnrollmentDisciplineReconciliationTest extends ScenarioTestCase
{
    public function test_dado_legado_com_duas_turmas_da_mesma_disciplina_mantem_uma_unica_vigente(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        $segundaTurma = $this->createSchoolClass([
            'school_term_id' => $term->id,
            'coddis' => $env['class']->coddis,
        ]);

        $preterida = $this->legacyEnrollment($env['student'], $env['class']);
        $eleita = $this->legacyEnrollment($env['student'], $segundaTurma);

        $selection = $this->createSelection([
            'enrollment_id' => $eleita->id,
            'sitatl' => SelectionStatus::Ativo->value,
        ]);

        $this->runReconciliation();
        $this->runReconciliation();

        // Nenhuma inscrição é apagada quando há histórico de seleção.
        $this->assertDatabaseHas('enrollments', ['id' => $preterida->id]);
        $this->assertDatabaseHas('enrollments', ['id' => $eleita->id]);

        $this->assertSame(
            1,
            EnrollmentDiscipline::where('student_id', $env['student']->id)
                ->where('school_term_id', $term->id)
                ->where('discipline_id', $env['class']->coddis)
                ->where('vigente', 1)
                ->count()
        );

        $this->assertDatabaseHas('enrollment_disciplines', [
            'enrollment_id' => $eleita->id,
            'discipline_id' => $env['class']->coddis,
            'vigente' => 1,
        ]);

        $this->assertDatabaseHas('enrollment_disciplines', [
            'enrollment_id' => $preterida->id,
            'discipline_id' => $env['class']->coddis,
            'vigente' => null,
        ]);

        $this->assertDatabaseHas('selections', [
            'id' => $selection->id,
            'sitatl' => SelectionStatus::Ativo->value,
        ]);
    }

    public function test_dado_legado_sem_selecao_mantem_o_menor_id_e_registra_o_preterido_em_schema_rejects(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $term = $env['term'];

        $segundaTurma = $this->createSchoolClass([
            'school_term_id' => $term->id,
            'coddis' => $env['class']->coddis,
        ]);

        $mantida = $this->legacyEnrollment($env['student'], $env['class']);
        $preterida = $this->legacyEnrollment($env['student'], $segundaTurma);

        $this->runReconciliation();

        $this->assertDatabaseHas('enrollments', ['id' => $mantida->id]);
        $this->assertDatabaseMissing('enrollments', ['id' => $preterida->id]);

        $this->assertDatabaseHas('enrollment_disciplines', [
            'enrollment_id' => $mantida->id,
            'discipline_id' => $env['class']->coddis,
            'vigente' => 1,
        ]);

        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'enrollments',
            'record_id' => $preterida->id,
            'reason' => 'duplicate_enrollment_discipline_no_selection',
        ]);
    }

    public function test_constraint_nomeada_recusa_nova_duplicata_no_pivo(): void
    {
        $env = $this->seedEnvironment();
        $enrollment = $env['enrollment'];

        $this->assertTrue($this->indexExists(
            'enrollment_disciplines',
            'enrollment_disciplines_enrollment_discipline_unique'
        ));
        $this->assertTrue($this->indexExists(
            'enrollment_disciplines',
            'enrollment_disciplines_student_discipline_term_vigente_unique'
        ));

        $this->expectException(QueryException::class);

        DB::table('enrollment_disciplines')->insert([
            'enrollment_id' => $enrollment->id,
            'discipline_id' => $enrollment->schoolclass->coddis,
            'student_id' => $enrollment->student_id,
            'school_term_id' => $enrollment->schoolclass->school_term_id,
            'vigente' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function legacyEnrollment(Student $student, SchoolClass $class): Enrollment
    {
        $enrollment = $this->createEnrollment([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
        ]);

        // Simula o estado anterior ao pivô: apenas as linhas físicas existem.
        EnrollmentDiscipline::where('enrollment_id', $enrollment->id)->delete();

        return $enrollment;
    }

    private function runReconciliation(): void
    {
        if (! class_exists('ReconcileEnrollmentDisciplines')) {
            require_once database_path('migrations/2026_11_29_000032_reconcile_enrollment_disciplines.php');
        }

        (new \ReconcileEnrollmentDisciplines)->up();
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }
}
