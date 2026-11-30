<?php

namespace Tests\Feature\Scenario;

use App\Models\Selection;
use Illuminate\Support\Facades\DB;

/**
 * FIS-002 / FIS-003 — duas eleições concorrentes de alunos distintos na mesma
 * turma/período não podem exceder a cota informativa sem justificativa.
 *
 * A transação do `SelectionController` adquire a linha da turma com
 * `lockForUpdate()` antes de qualquer leitura consistente da cota. A conexão
 * paralela usada aqui segura essa mesma âncora enquanto grava uma seleção,
 * de modo que a eleição concorrente só consiga contar a cota depois do commit
 * e, assim, exija a justificativa (RGN-011 / CTN-014).
 */
class SelectionQuotaConcurrencyTest extends ScenarioTestCase
{
    public function test_eleicoes_concorrentes_na_mesma_turma_serializam_a_cota(): void
    {
        $env = $this->seedEnvironment();
        $env['requisition']->update(['requested_number' => 1]);

        $this->assertSame(0, Selection::where('school_class_id', $env['class']->id)->count());

        // Aluno que será eleito pela conexão concorrente, já com inscrição.
        $concorrente = $this->createStudent(['nompes' => 'Aluno Concorrente']);
        $enrollmentConcorrente = $this->createEnrollment([
            'student_id' => $concorrente->id,
            'school_class_id' => $env['class']->id,
        ]);

        $barrier = sys_get_temp_dir().'/selection-quota-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0777, true);

        $script = $barrier.'/elect.php';
        file_put_contents($script, $this->concurrentElectionScript([
            'STUDENT_ID' => (string) $concorrente->id,
            'CLASS_ID' => (string) $env['class']->id,
            'TERM_ID' => (string) $env['term']->id,
            'ENROLLMENT_ID' => (string) $enrollmentConcorrente->id,
            'REQUISITION_ID' => (string) $env['requisition']->id,
        ]));

        // Torna os fixtures visíveis à conexão paralela.
        DB::commit();

        $process = null;
        $pipes = [];
        $exitCode = null;

        try {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open(
                escapeshellarg(PHP_BINARY).' '.escapeshellarg($script),
                $descriptors,
                $pipes,
                null,
                array_merge(getenv(), ['BARRIER' => $barrier])
            );

            $this->assertIsResource($process);

            // A conexão paralela já bloqueou a turma e gravou sua seleção
            // (ainda não commitada) quando este arquivo aparece.
            $this->waitForFile($barrier.'/locked', 10.0);

            $startedAt = microtime(true);

            $this->actingAs($env['secretaria'])->from('/selections')
                ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
                ->assertRedirect();

            $elapsed = microtime(true) - $startedAt;

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            $exitCode = proc_close($process);
            $process = null;

            $this->assertSame(0, $exitCode, $this->concurrentError($barrier));

            // A eleição concorrente aguardou a âncora da turma e, após o commit
            // da primeira, contou a vaga ocupada: excedeu a cota e exigiu
            // justificativa, sem gravar a seleção do segundo aluno.
            $this->assertGreaterThan(0.3, $elapsed, 'A eleição deveria aguardar o lock da turma.');
            $this->assertSessionHasWarningContaining('Cota informativa excedida');
            $this->assertDatabaseMissing('selections', ['enrollment_id' => $env['enrollment']->id]);
            $this->assertSame(1, Selection::where('school_class_id', $env['class']->id)->count());
        } finally {
            if (is_resource($process)) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_terminate($process);
                proc_close($process);
            }

            foreach (glob($barrier.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrier);

            $this->resetDatabase();
        }
    }

    private function waitForFile(string $path, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;

        while (! file_exists($path) && microtime(true) < $deadline) {
            usleep(2000);
        }

        $this->assertFileExists($path, 'A conexão paralela não adquiriu o lock da turma a tempo.');
    }

    private function concurrentError(string $barrier): string
    {
        $error = $barrier.'/error.log';

        return file_exists($error)
            ? 'Falha na conexão concorrente: '.file_get_contents($error)
            : 'A conexão concorrente falhou sem detalhe registrado.';
    }

    /**
     * Restaura o schema migrado vazio, equivalente ao rollback que o
     * RefreshDatabase faria, e devolve o nível transacional esperado.
     */
    private function resetDatabase(): void
    {
        $tables = collect(DB::select(
            "SELECT table_name FROM information_schema.tables "
            ."WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        ))
            ->map(fn ($row) => array_values((array) $row)[0])
            ->reject(fn ($table) => $table === 'migrations')
            ->values();

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $table) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        DB::beginTransaction();
    }

    /**
     * @param  array<string, string>  $fixture
     */
    private function concurrentElectionScript(array $fixture): string
    {
        $values = var_export($fixture, true);

        return <<<PHP
<?php

\$barrier = getenv('BARRIER');
\$fixture = {$values};

try {
    \$pdo = new PDO(
        'mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE'),
        getenv('DB_USERNAME'),
        getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    \$pdo->beginTransaction();

    \$lock = \$pdo->prepare('SELECT id FROM school_classes WHERE id = ? FOR UPDATE');
    \$lock->execute([\$fixture['CLASS_ID']]);

    if (\$lock->fetchColumn() === false) {
        throw new RuntimeException('Turma inexistente.');
    }

    \$insert = \$pdo->prepare(
        'INSERT INTO selections '
        .'(student_id, school_class_id, school_term_id, enrollment_id, requisition_id, '
        .'selecionado_sem_inscricao, codpescad, sitatl, created_at, updated_at) '
        .'VALUES (?, ?, ?, ?, ?, 0, 1, ?, NOW(), NOW())'
    );

    \$insert->execute([
        \$fixture['STUDENT_ID'],
        \$fixture['CLASS_ID'],
        \$fixture['TERM_ID'],
        \$fixture['ENROLLMENT_ID'],
        \$fixture['REQUISITION_ID'],
        'Ativo',
    ]);

    file_put_contents(\$barrier.'/locked', '1');

    // Segura a âncora da turma para que a eleição concorrente aguarde o
    // commit antes de contar a cota.
    usleep(1500000);

    \$pdo->commit();
    exit(0);
} catch (Throwable \$exception) {
    if (isset(\$pdo) && \$pdo->inTransaction()) {
        \$pdo->rollBack();
    }

    @file_put_contents(\$barrier.'/error.log', (string) \$exception);
    exit(20);
}
PHP;
    }
}
