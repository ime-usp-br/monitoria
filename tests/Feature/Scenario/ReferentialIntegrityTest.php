<?php

namespace Tests\Feature\Scenario;

use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\InstructorEvaluation;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\SelfEvaluation;
use App\Models\Student;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private function deleteRule(string $table, string $constraint): ?string
    {
        return DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->value('DELETE_RULE');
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
