<?php

namespace Tests\Feature\Scenario;

use App\Models\Course;
use App\Models\Activity;
use App\Models\ClassSchedule;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\InstructorEvaluation;
use App\Models\Requisition;
use App\Models\SchemaQuarantine;
use App\Models\Scholarship;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\SelfEvaluation;
use App\Models\Student;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReferentialIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // O teste de rollback executa DDL, que encerra a transação do
        // RefreshDatabase. Reabre uma transação para o teardown padrão.
        if (DB::transactionLevel() === 0) {
            DB::beginTransaction();
        }

        parent::tearDown();
    }

    public function test_fks_de_historico_usam_restrict(): void
    {
        $expected = [
            'school_classes' => ['school_term_id', 'department_id'],
            'instructors' => ['department_id'],
            'requisitions' => ['instructor_id', 'school_class_id'],
            'enrollments' => ['student_id', 'school_class_id'],
            'school_records' => ['student_id', 'schoolterm_id'],
            'selections' => ['student_id', 'school_class_id', 'enrollment_id', 'requisition_id'],
            'frequencies' => ['student_id', 'school_class_id'],
            'self_evaluations' => ['selection_id'],
            'instructor_evaluations' => ['selection_id'],
            'courses' => ['student_id', 'schoolterm_id'],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                $constraint = "{$table}_{$column}_foreign";
                $rule = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
                    ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                    ->where('TABLE_NAME', $table)
                    ->where('CONSTRAINT_NAME', $constraint)
                    ->value('DELETE_RULE');

                $this->assertSame('RESTRICT', $rule, "{$constraint} deveria ser RESTRICT.");
            }
        }
    }

    public function test_excluir_periodo_ou_turma_com_historico_falha(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $this->enrollment($student, $class);

        $this->expectException(QueryException::class);
        $term->delete();
    }

    /**
     * CTN-037 — o domínio de status é imposto pelo banco com o mesmo
     * vocabulário canônico dos enums (aceitando apenas grafias legadas
     * explicitamente mapeadas).
     */
    public function test_ctn_037_checks_de_dominio_recusam_valores_fora_do_enum(): void
    {
        foreach ([
            ['school_terms', 'school_terms_status_check'],
            ['selections', 'selections_sitatl_check'],
            ['requisitions', 'requisitions_priority_check'],
        ] as [$table, $constraint]) {
            $this->assertTrue($this->constraintExists($table, $constraint), "{$constraint} ausente.");
        }

        try {
            DB::table('school_terms')->insert([
                'year' => 2030,
                'period' => '1° Semestre',
                'status' => 'Semi-aberto',
                'max_enrollments' => 5,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('CHECK de school_terms.status deveria recusar valor fora do domínio.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $enrollment = $this->enrollment($student, $class);
        $instructor = $this->instructor();
        $requisitionId = DB::table('requisitions')->insertGetId([
            'instructor_id' => $instructor->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
            'priority' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            Selection::create([
                'student_id' => $student->id,
                'school_class_id' => $class->id,
                'school_term_id' => $term->id,
                'enrollment_id' => $enrollment->id,
                'requisition_id' => $requisitionId,
                'selecionado_sem_inscricao' => 0,
                'codpescad' => 1,
                'sitatl' => 'Inexistente',
            ]);
            $this->fail('CHECK de selections.sitatl deveria recusar valor fora do domínio.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        try {
            DB::table('requisitions')->insert([
                'instructor_id' => $this->instructor()->id,
                'school_class_id' => $class->id,
                'requested_number' => 1,
                'priority' => '9',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('CHECK de requisitions.priority deveria recusar valor fora do domínio.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    /**
     * CTN-037 — os pivôs recusam duplicata e referência inexistente.
     */
    public function test_ctn_037_pivos_recusam_duplicata_e_orfao(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $instructor = $this->instructor();
        $student = $this->student();
        $enrollment = $this->enrollment($student, $class);
        $requisition = Requisition::create([
            'instructor_id' => $instructor->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
            'priority' => '1',
        ]);
        $activity = Activity::create(['description' => 'Atendimento a alunos']);
        $schedule = ClassSchedule::create(['diasmnocp' => 'seg', 'horent' => '08:00', 'horsai' => '10:00']);

        foreach ([
            ['instructor_school_class', ['instructor_id' => $instructor->id, 'school_class_id' => $class->id]],
            ['class_schedule_school_class', ['class_schedule_id' => $schedule->id, 'school_class_id' => $class->id]],
            ['activity_requisition', ['activity_id' => $activity->id, 'requisition_id' => $requisition->id]],
        ] as [$table, $pair]) {
            DB::table($table)->insert($pair);

            try {
                DB::table($table)->insert($pair);
                $this->fail("UNIQUE de {$table} deveria recusar par duplicado.");
            } catch (QueryException $e) {
                $this->assertSame('23000', $e->getCode());
            }
        }

        foreach ([
            ['instructor_school_class', ['instructor_id' => 99999999, 'school_class_id' => $class->id]],
            ['class_schedule_school_class', ['class_schedule_id' => 99999999, 'school_class_id' => $class->id]],
            ['activity_requisition', ['activity_id' => 99999999, 'requisition_id' => $requisition->id]],
        ] as [$table, $pair]) {
            try {
                DB::table($table)->insert($pair);
                $this->fail("FOREIGN KEY de {$table} deveria recusar referência inexistente.");
            } catch (QueryException $e) {
                $this->assertSame('23000', $e->getCode());
            }
        }

        $scholarship = Scholarship::create(['name' => 'PEEG-CTN-037']);
        DB::table('model_has_scholarships')->insert([
            'scholarship_id' => $scholarship->id,
            'model_type' => Enrollment::class,
            'model_id' => $enrollment->id,
        ]);

        try {
            $scholarship->delete();
            $this->fail('FK de model_has_scholarships deveria ser RESTRICT.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    /**
     * CTN-037 — a chave lógica da eleição é única enquanto a seleção está
     * vigente, sem apagar o histórico de estados finais.
     */
    public function test_ctn_037_unique_da_chave_logica_de_selecao(): void
    {
        $this->assertSame(
            ['student_id', 'school_class_id', 'school_term_id', 'vigente'],
            $this->indexColumns('selections', 'selections_student_class_term_unique')
        );

        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $enrollment = $this->enrollment($student, $class);
        $requisition = Requisition::create([
            'instructor_id' => $this->instructor()->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
            'priority' => '1',
        ]);

        $base = [
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'school_term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'requisition_id' => $requisition->id,
            'selecionado_sem_inscricao' => 0,
            'codpescad' => 1,
        ];

        Selection::create($base + ['sitatl' => 'Ativo']);

        try {
            Selection::create($base + ['sitatl' => 'Aguardando Confirmação']);
            $this->fail('A chave lógica vigente deveria ser única.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        Selection::create($base + ['sitatl' => 'Desligado']);
        $this->assertSame(2, Selection::where('student_id', $student->id)
            ->where('school_class_id', $class->id)
            ->where('school_term_id', $term->id)
            ->count());
    }

    public function test_excluir_turma_com_inscricao_falha(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $this->enrollment($student, $class);

        $this->expectException(QueryException::class);
        $class->delete();
    }

    public function test_avaliacoes_e_cursos_duplicados_sao_rejeitados(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $enrollment = $this->enrollment($student, $class);
        $instructor = $this->instructor();
        $requisition = Requisition::create([
            'instructor_id' => $instructor->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
            'priority' => '1',
        ]);
        $selection = Selection::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'enrollment_id' => $enrollment->id,
            'requisition_id' => $requisition->id,
            'selecionado_sem_inscricao' => 0,
            'codpescad' => 1,
            'sitatl' => 'Ativo',
        ]);

        SelfEvaluation::create([
            'selection_id' => $selection->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'workload' => 1,
        ]);

        try {
            SelfEvaluation::create([
                'selection_id' => $selection->id,
                'student_amount' => 2,
                'homework_amount' => 2,
                'workload' => 2,
            ]);
            $this->fail('Autoavaliação duplicada deveria falhar.');
        } catch (QueryException) {
        }

        InstructorEvaluation::create([
            'selection_id' => $selection->id,
            'ease_of_contact' => 1,
            'efficiency' => 1,
            'reliability' => 1,
            'overall' => 1,
        ]);

        try {
            InstructorEvaluation::create([
                'selection_id' => $selection->id,
                'ease_of_contact' => 2,
                'efficiency' => 2,
                'reliability' => 2,
                'overall' => 2,
            ]);
            $this->fail('Avaliação duplicada deveria falhar.');
        } catch (QueryException) {
        }

        Course::create([
            'student_id' => $student->id,
            'schoolterm_id' => $term->id,
            'nomcur' => 'Ciência da Computação',
            'nomund' => 'IME',
            'sglund' => 'IME',
        ]);

        $this->expectException(QueryException::class);
        Course::create([
            'student_id' => $student->id,
            'schoolterm_id' => $term->id,
            'nomcur' => 'Ciência da Computação',
            'nomund' => 'IME',
            'sglund' => 'IME',
        ]);
    }

    public function test_frequencia_impede_exclusao_de_turma_e_aluno(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();

        Frequency::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'month' => 3,
            'registered' => true,
        ]);

        try {
            $class->delete();
            $this->fail('Turma com frequência não deveria ser excluída.');
        } catch (QueryException) {
        }

        $this->expectException(QueryException::class);
        $student->delete();
    }

    public function test_down_recria_os_cascades_originais(): void
    {
        if (! class_exists('HardenReferentialIntegrity')) {
            require_once database_path('migrations/2026_11_29_000002_harden_referential_integrity.php');
        }

        $migration = new \HardenReferentialIntegrity();
        $migration->down();

        $this->assertSame('CASCADE', $this->deleteRule('school_classes', 'school_classes_school_term_id_foreign'));
        $this->assertNull($this->deleteRule('courses', 'courses_student_id_foreign'));

        $migration->up();

        $this->assertSame('RESTRICT', $this->deleteRule('school_classes', 'school_classes_school_term_id_foreign'));
    }

    public function test_schema_quarantine_e_rejects_estao_disponiveis(): void
    {
        $this->assertTrue(Schema::hasTable('schema_quarantine'));
        $this->assertTrue(Schema::hasTable('schema_rejects'));

        foreach (['migration', 'table_name', 'record_id', 'reason', 'fingerprint'] as $column) {
            $this->assertTrue(Schema::hasColumn('schema_quarantine', $column), "schema_quarantine.{$column} ausente.");
            $this->assertTrue(Schema::hasColumn('schema_rejects', $column), "schema_rejects.{$column} ausente.");
        }

        $this->assertSame('schema_quarantine', (new SchemaQuarantine())->getTable());
    }

    public function test_orfao_residual_e_quarentenado_sem_abortar_e_com_idempotencia(): void
    {
        $term = $this->term();
        $student = $this->student();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $frequencyId = DB::table('frequencies')->insertGetId([
                'student_id' => $student->id,
                'school_class_id' => 99999999,
                'school_term_id' => $term->id,
                'month' => 1,
                'registered' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->runSanitizationMigration('QuarantineSchemaViolations', '2026_11_29_000018_quarantine_schema_violations.php');

        $this->assertDatabaseHas('schema_quarantine', [
            'table_name' => 'frequencies',
            'record_id' => $frequencyId,
            'reason' => 'residual_orphan',
        ]);

        $recorded = SchemaQuarantine::countRecorded();
        $rejected = SchemaQuarantine::countRejected();

        $this->runSanitizationMigration('QuarantineSchemaViolations', '2026_11_29_000018_quarantine_schema_violations.php');

        $this->assertSame($recorded, SchemaQuarantine::countRecorded(), 'Reexecução não deve duplicar a quarentena.');
        $this->assertSame($rejected, SchemaQuarantine::countRejected(), 'Reexecução não deve duplicar rejeitados.');
    }

    public function test_backfill_deduplica_grupo_de_selecao_e_registra_rejeitado_idempotente(): void
    {
        $term = $this->term();
        $class = $this->schoolClass($term);
        $student = $this->student();
        $enrollment = $this->enrollment($student, $class);
        $instructor = $this->instructor();
        $requisition = Requisition::create([
            'instructor_id' => $instructor->id,
            'school_class_id' => $class->id,
            'requested_number' => 1,
            'priority' => '1',
        ]);

        $base = [
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'enrollment_id' => $enrollment->id,
            'requisition_id' => $requisition->id,
            'selecionado_sem_inscricao' => 0,
            'codpescad' => 1,
            'sitatl' => 'Desligado',
        ];

        $kept = Selection::create($base);
        $duplicate = Selection::create($base);

        SelfEvaluation::create([
            'selection_id' => $duplicate->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'workload' => 1,
        ]);

        $this->runSanitizationMigration('BackfillSchemaInvariants', '2026_11_29_000019_backfill_schema_invariants.php');

        $this->assertSame(1, Selection::where([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'school_term_id' => $term->id,
        ])->count());

        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'selections',
            'record_id' => $duplicate->id,
            'reason' => 'duplicate_selection_group',
        ]);

        $this->assertDatabaseHas('self_evaluations', ['selection_id' => $kept->id]);

        $recorded = SchemaQuarantine::countRecorded();
        $rejected = SchemaQuarantine::countRejected();
        $selections = Selection::count();

        $this->runSanitizationMigration('BackfillSchemaInvariants', '2026_11_29_000019_backfill_schema_invariants.php');

        $this->assertSame($recorded, SchemaQuarantine::countRecorded(), 'Backfill deve ser idempotente.');
        $this->assertSame($rejected, SchemaQuarantine::countRejected(), 'Backfill não deve gerar novos rejeitados.');
        $this->assertSame($selections, Selection::count(), 'Backfill não deve remover linhas adicionais.');
    }

    private function runSanitizationMigration(string $class, string $file): void
    {
        if (! class_exists($class)) {
            require_once database_path('migrations/'.$file);
        }

        $migration = new $class();
        $migration->up();
    }

    private function deleteRule(string $table, string $constraint): ?string
    {
        return DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->value('DELETE_RULE');
    }

    private function constraintExists(string $table, string $constraint): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    private function indexColumns(string $table, string $index): array
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->orderBy('SEQ_IN_INDEX')
            ->pluck('COLUMN_NAME')
            ->all();
    }

    private function term(): SchoolTerm
    {
        return SchoolTerm::create([
            'year' => 2026,
            'period' => '1° Semestre',
            'status' => 'Em Andamento',
            'max_enrollments' => 5,
            'public_notice_file_path' => '20261/edital.pdf',
            'started_at' => '01/03/2026',
            'finished_at' => '30/06/2026',
            'start_date_requisitions' => '01/01/2026',
            'end_date_requisitions' => '31/01/2026',
            'start_date_enrollments' => '01/02/2026',
            'end_date_enrollments' => '28/02/2026',
            'start_date_evaluations' => '01/06/2026',
            'end_date_evaluations' => '30/06/2026',
        ]);
    }

    private function schoolClass(SchoolTerm $term): SchoolClass
    {
        $department = Department::firstOrCreate(
            ['codset' => 5000],
            ['nomabvset' => 'MAC', 'nomset' => 'Computação', 'sglund' => 'IME', 'nomund' => 'IME']
        );

        return SchoolClass::create([
            'school_term_id' => $term->id,
            'department_id' => $department->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0101',
            'nomdis' => 'Introdução',
            'tiptur' => 'Teoria',
        ]);
    }

    private function student(): Student
    {
        return Student::create([
            'codpes' => (string) mt_rand(1000000, 9999999),
            'nompes' => 'Aluno Teste',
            'codema' => 'aluno@example.test',
        ]);
    }

    private function instructor(): Instructor
    {
        $department = Department::firstOrCreate(
            ['codset' => 5001],
            ['nomabvset' => 'MAT', 'nomset' => 'Matemática', 'sglund' => 'IME', 'nomund' => 'IME']
        );

        return Instructor::create([
            'department_id' => $department->id,
            'codpes' => (string) mt_rand(1000000, 9999999),
            'nompes' => 'Docente Teste',
            'codema' => 'docente@example.test',
        ]);
    }

    private function enrollment(Student $student, SchoolClass $class): Enrollment
    {
        return Enrollment::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'voluntario' => 0,
            'disponibilidade_diurno' => 0,
            'disponibilidade_noturno' => 0,
            'preferencia_horario' => 'Manhã',
        ]);
    }
}
