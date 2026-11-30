<?php

namespace Tests\Feature\Scenario;

use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CTN-037 / DTC-013 — duas submissões concorrentes de eleição para o mesmo
 * aluno/turma/período devem produzir exatamente uma seleção. A segunda
 * conexão recebe o conflito da constraint `selections_student_class_term_unique`
 * e não duplica a linha.
 *
 * As duas conexões concorrentes precisam enxergar os fixtures commitados.
 * Por isso a transação do RefreshDatabase é encerrada explicitamente antes
 * dos processos filhos e os registros criados são removidos no finally.
 */
class SelectionConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_duas_submissoes_concorrentes_produzem_uma_unica_selecao(): void
    {
        $term = SchoolTerm::factory()->create([
            'year' => 2026,
            'period' => '1° Semestre',
            'status' => 'Em Andamento',
        ]);
        $department = Department::factory()->create();
        $class = SchoolClass::factory()->create([
            'school_term_id' => $term->id,
            'department_id' => $department->id,
        ]);
        $instructor = Instructor::factory()->create(['department_id' => $department->id]);
        $student = Student::factory()->create(['codpes' => '160001']);
        $enrollment = Enrollment::factory()->create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
        ]);
        $requisition = Requisition::factory()->create([
            'instructor_id' => $instructor->id,
            'school_class_id' => $class->id,
        ]);

        $barrier = sys_get_temp_dir().'/selection-concurrency-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0777, true);

        $script = $barrier.'/insert.php';
        file_put_contents($script, $this->insertScript([
            'STUDENT_ID' => (string) $student->id,
            'CLASS_ID' => (string) $class->id,
            'TERM_ID' => (string) $term->id,
            'ENROLLMENT_ID' => (string) $enrollment->id,
            'REQUISITION_ID' => (string) $requisition->id,
        ]));

        // Torna os fixtures visíveis às duas conexões filhas.
        DB::commit();

        $environment = array_merge(getenv(), ['BARRIER' => $barrier]);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $processes = [];

        try {
            foreach (['a', 'b'] as $slot) {
                $process = proc_open(
                    escapeshellarg(PHP_BINARY).' '.escapeshellarg($script),
                    $descriptors,
                    $pipes,
                    null,
                    array_merge($environment, ['SLOT' => $slot])
                );

                $this->assertIsResource($process);
                $processes[$slot] = ['process' => $process, 'pipes' => $pipes];
            }

            $exitCodes = [];

            foreach ($processes as $slot => $handle) {
                foreach ($handle['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                $exitCodes[$slot] = proc_close($handle['process']);
            }

            $count = Selection::where('student_id', $student->id)
                ->where('school_class_id', $class->id)
                ->where('school_term_id', $term->id)
                ->count();
        } finally {
            foreach (glob($barrier.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrier);

            $this->cleanupFixtures($term->id, $class->id, $instructor->id, $student->id, $department->id);

            // Restaura o nível transacional esperado pelo RefreshDatabase.
            DB::beginTransaction();
        }

        $this->assertSame(1, $count, 'Submissões concorrentes devem produzir exatamente uma seleção.');

        sort($exitCodes);

        $this->assertSame([0, 10], $exitCodes, 'Uma submissão deve vencer e a outra receber conflito de unicidade (exit 10).');
    }

    private function cleanupFixtures(int $termId, int $classId, int $instructorId, int $studentId, int $departmentId): void
    {
        DB::table('selections')->where('school_term_id', $termId)->delete();
        DB::table('requisitions')->where('school_class_id', $classId)->delete();
        DB::table('enrollments')->where('school_class_id', $classId)->delete();
        DB::table('school_classes')->where('id', $classId)->delete();
        DB::table('instructors')->where('id', $instructorId)->delete();
        DB::table('students')->where('id', $studentId)->delete();
        DB::table('school_terms')->where('id', $termId)->delete();
        DB::table('departments')->where('id', $departmentId)->delete();
    }

    /**
     * @param  array<string, string>  $fixture
     */
    private function insertScript(array $fixture): string
    {
        $values = var_export($fixture, true);

        return <<<PHP
<?php

\$barrier = getenv('BARRIER');
\$slot = getenv('SLOT');
\$fixture = {$values};

file_put_contents(\$barrier.'/ready-'.\$slot, '1');

\$deadline = microtime(true) + 10;
while ((!file_exists(\$barrier.'/ready-a') || !file_exists(\$barrier.'/ready-b')) && microtime(true) < \$deadline) {
    usleep(2000);
}

\$pdo = new PDO(
    'mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE'),
    getenv('DB_USERNAME'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

\$pdo->beginTransaction();

try {
    \$statement = \$pdo->prepare(
        'INSERT INTO selections '
        .'(student_id, school_class_id, school_term_id, enrollment_id, requisition_id, '
        .'selecionado_sem_inscricao, codpescad, sitatl, created_at, updated_at) '
        .'VALUES (?, ?, ?, ?, ?, 0, 1, ?, NOW(), NOW())'
    );

    \$statement->execute([
        \$fixture['STUDENT_ID'],
        \$fixture['CLASS_ID'],
        \$fixture['TERM_ID'],
        \$fixture['ENROLLMENT_ID'],
        \$fixture['REQUISITION_ID'],
        'Aguardando Confirmação',
    ]);

    // Mantém a transação aberta para que a segunda conexão encontre o
    // conflito de unicidade, em vez de simplesmente não ver a linha.
    usleep(300000);

    \$pdo->commit();
    exit(0);
} catch (Throwable \$exception) {
    if (\$pdo->inTransaction()) {
        \$pdo->rollBack();
    }

    if (\$exception instanceof PDOException && (string) \$exception->getCode() === '23000') {
        exit(10);
    }

    exit(20);
}
PHP;
    }
}
