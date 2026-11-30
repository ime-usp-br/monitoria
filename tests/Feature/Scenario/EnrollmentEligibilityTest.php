<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Selection;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\SelectionManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnrollmentEligibilityTest extends ScenarioTestCase
{
    public function test_store_bloqueia_limite_por_disciplina_coddis(): void
    {
        $env = $this->seedEnvironment(['max_enrollments' => 2, 'enrollment' => false]);
        $term = $env['term'];

        $c2 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);
        $c3 = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0303']);

        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $env['class']->id]);
        $this->createEnrollment(['student_id' => $env['student']->id, 'school_class_id' => $c2->id]);

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $c3->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_store_bloqueia_sem_historico_escolar(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);

        SchoolRecord::where('student_id', $env['student']->id)
            ->where('schoolterm_id', $env['term']->id)
            ->delete();

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $env['class']->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_record');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_store_rejeita_turma_de_outro_periodo(): void
    {
        $env = $this->seedEnvironment(['enrollment' => false]);
        $otherTerm = $this->createClosedTerm();
        $foreign = $this->createSchoolClass([
            'school_term_id' => $otherTerm->id,
            'department_id' => $env['department_mac']->id,
        ]);

        $before = Enrollment::count();

        $this->from('/enrollments')->actingAs($env['aluno'])
            ->post('/enrollments', [
                'school_class_id' => $foreign->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertSame($before, Enrollment::count());
    }

    public function test_dispensa_de_historico_no_select_unenrolled_e_da_secretaria_com_motivo_e_auditoria(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666666, 'nompes' => 'Aluno Sem Historico']);

        // sem histórico e sem dispensa -> bloqueado
        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666666,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('histórico');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());

        // com dispensa e justificativa -> cria e audita
        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666666,
                'dispensar_historico' => 1,
                'motivo_dispensa' => 'Histórico em processamento pela Graduação',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('selections', ['student_id' => $student->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::SCHOOL_RECORD_WAIVED,
            'entity_type' => Student::class,
            'entity_id' => $student->id,
        ]);
    }

    public function test_dispensa_de_historico_sem_motivo_nao_cria_selecao(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666667, 'nompes' => 'Aluno Sem Historico 2']);

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666667,
                'dispensar_historico' => 1,
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('justificativa');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());
    }

    public function test_dispensa_de_historico_negada_para_membro_comissao(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666668, 'nompes' => 'Aluno Sem Historico 3']);

        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666668,
                'dispensar_historico' => 1,
                'motivo_dispensa' => 'Teste',
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('Secretaria');
        $this->assertSame(0, Selection::where('student_id', $student->id)->count());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => AuditLogger::SCHOOL_RECORD_WAIVED,
            'entity_id' => $student->id,
        ]);
    }

    /**
     * CTN-005 / DTC-013 — a auditoria da dispensa é gravada na mesma transação
     * da eleição; se a escrita falha, a dispensa também é revertida.
     */
    public function test_dispensa_e_auditoria_sao_revertidas_quando_a_eleicao_falha(): void
    {
        $env = $this->seedEnvironment();
        $student = $this->createStudent(['codpes' => 66666669, 'nompes' => 'Aluno Sem Historico Transacao']);

        $this->mock(SelectionManagementService::class, function ($mock): void {
            $mock->shouldReceive('electWithoutEnrollment')
                ->once()
                ->andThrow(ValidationException::withMessages(['selection' => 'falha simulada']));
        });

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class']->id,
                'codpes' => 66666669,
                'dispensar_historico' => 1,
                'motivo_dispensa' => 'Histórico em processamento pela Graduação',
            ])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('falha simulada');
        $this->assertDatabaseMissing('audit_logs', [
            'action' => AuditLogger::SCHOOL_RECORD_WAIVED,
            'entity_id' => $student->id,
        ]);
    }

    /**
     * CTN-024 — a disciplina recusada não consome mais o limite, permite nova
     * inscrição sem erro 500 e preserva o histórico da seleção (RGN-017).
     */
    public function test_ctn_024_disciplina_recusada_libera_limite_e_preserva_historico(): void
    {
        $env = $this->seedEnvironment(['max_enrollments' => 1, 'enrollment' => false]);
        $term = $env['term'];

        $recusada = $this->createEnrollment([
            'student_id' => $env['student']->id,
            'school_class_id' => $env['class']->id,
        ]);
        $selection = $this->createSelection([
            'enrollment_id' => $recusada->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);

        $target = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);

        $this->actingAs($env['aluno'])->from('/enrollments')
            ->post('/enrollments', [
                'school_class_id' => $target->id,
                'preferencia_horario' => 'Manhã',
            ])
            ->assertRedirect('/enrollments');

        $this->assertDatabaseHas('enrollments', [
            'student_id' => $env['student']->id,
            'school_class_id' => $target->id,
        ]);
        $this->assertDatabaseHas('selections', [
            'id' => $selection->id,
            'sitatl' => SelectionStatus::Recusado->value,
        ]);
    }

    /**
     * DTC-013 — duas submissões concorrentes do mesmo aluno não podem perder
     * a atualização do limite. A conexão paralela segura a linha do aluno e
     * grava uma inscrição de outra disciplina; a submissão concorrente só pode
     * contar a vaga depois do commit e precisa recusar a segunda disciplina.
     */
    public function test_limite_de_inscricoes_nao_perde_atualizacao_em_concorrencia(): void
    {
        $env = $this->seedEnvironment(['max_enrollments' => 1, 'enrollment' => false]);
        $term = $env['term'];
        $target = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0202']);

        $barrier = sys_get_temp_dir().'/enrollment-limit-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0777, true);

        $script = $barrier.'/enroll.php';
        file_put_contents($script, $this->concurrentEnrollmentScript([
            'STUDENT_ID' => (string) $env['student']->id,
            'CLASS_ID' => (string) $env['class']->id,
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

            $this->waitForFile($barrier.'/locked', 10.0);

            $startedAt = microtime(true);

            $this->actingAs($env['aluno'])->from('/enrollments')
                ->post('/enrollments', [
                    'school_class_id' => $target->id,
                    'preferencia_horario' => 'Manhã',
                ])
                ->assertSessionHasErrors('school_class_id');

            $elapsed = microtime(true) - $startedAt;

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            $exitCode = proc_close($process);
            $process = null;

            $this->assertSame(0, $exitCode, $this->concurrentError($barrier));
            $this->assertGreaterThan(0.3, $elapsed, 'A inscrição deveria aguardar o lock do aluno.');
            $this->assertDatabaseMissing('enrollments', [
                'student_id' => $env['student']->id,
                'school_class_id' => $target->id,
            ]);
            $this->assertSame(
                1,
                Enrollment::where('student_id', $env['student']->id)
                    ->whereHas('schoolclass', fn ($query) => $query->whereBelongsTo($term))
                    ->count()
            );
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

            $this->resetDatabaseAfterConcurrentWrites();
        }
    }

    private function waitForFile(string $path, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;

        while (! file_exists($path) && microtime(true) < $deadline) {
            usleep(2000);
        }

        $this->assertFileExists($path, 'A conexão paralela não adquiriu o lock do aluno a tempo.');
    }

    private function concurrentError(string $barrier): string
    {
        $error = $barrier.'/error.log';

        return file_exists($error)
            ? 'Falha na conexão concorrente: '.file_get_contents($error)
            : 'A conexão concorrente falhou sem detalhe registrado.';
    }

    /**
     * @param  array<string, string>  $fixture
     */
    private function concurrentEnrollmentScript(array $fixture): string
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

    \$lock = \$pdo->prepare('SELECT id FROM students WHERE id = ? FOR UPDATE');
    \$lock->execute([\$fixture['STUDENT_ID']]);

    if (\$lock->fetchColumn() === false) {
        throw new RuntimeException('Aluno inexistente.');
    }

    \$insert = \$pdo->prepare(
        'INSERT INTO enrollments '
        .'(school_class_id, student_id, voluntario, disponibilidade_diurno, '
        .'disponibilidade_noturno, preferencia_horario, observacoes, created_at, updated_at) '
        .'VALUES (?, ?, 0, 1, 0, ?, NULL, NOW(), NOW())'
    );

    \$insert->execute([
        \$fixture['CLASS_ID'],
        \$fixture['STUDENT_ID'],
        'Manhã',
    ]);

    file_put_contents(\$barrier.'/locked', '1');

    // Segura a âncora do aluno para que a inscrição concorrente só conte a
    // disciplina depois do commit.
    usleep(1200000);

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
