<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Services\Reports\ReportGraphService;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class CreateGraphsTest extends ScenarioTestCase
{
    public function test_courses_vazio_nao_quebra_e_gera_legenda(): void
    {
        $term = $this->createOpenTerm(['year' => 2099, 'period' => '2° Semestre']);

        $directory = app(ReportGraphService::class)->outputDirectory($term->id);
        File::deleteDirectory($directory);

        try {
            app(ReportGraphService::class)->generate($term);

            $this->assertFileExists($directory.'/monitorias_por_departamento.jpg');
            $this->assertFileExists($directory.'/monitorias_pie_'.$term->id.'.jpg');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_ctn_012_graficos_contam_apenas_ativo_e_concluido(): void
    {
        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass([
            'school_term_id' => $term->id,
            'department_id' => $this->department('MAC')->id,
        ]);

        $statuses = [
            SelectionStatus::Ativo->value,
            SelectionStatus::Concluido->value,
            SelectionStatus::AguardandoConfirmacao->value,
            SelectionStatus::Recusado->value,
            SelectionStatus::Desligado->value,
        ];

        foreach ($statuses as $status) {
            $enrollment = $this->createEnrollment(['school_class_id' => $class->id]);
            $this->createSelection([
                'enrollment_id' => $enrollment->id,
                'sitatl' => $status,
            ]);
        }

        $directory = app(ReportGraphService::class)->outputDirectory($term->id);
        File::deleteDirectory($directory);

        try {
            app(ReportGraphService::class)->generate($term);

            $summaryPath = $directory.'/monitorias_summary.json';
            $this->assertFileExists($summaryPath);

            $summary = json_decode(File::get($summaryPath), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(2, $summary['totals']['elected'], 'Eleitos devem somar apenas Ativo + Concluído.');
            $this->assertSame(1, $summary['totals']['pending']);
            $this->assertSame(1, $summary['totals']['refused']);
            $this->assertSame(2, $summary['by_department']['MAC']['elected']);
            $this->assertSame(1, $summary['by_department']['MAC']['pending']);
            $this->assertSame(1, $summary['by_department']['MAC']['refused']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_periodo_corrente_vazio_nao_suprime_graficos_com_dados(): void
    {
        $runDirectory = storage_path('app/graphs/runs/test-'.uniqid());
        $emptyDirectory = $runDirectory.'/empty';
        $dataDirectory = $runDirectory.'/data';
        File::ensureDirectoryExists($emptyDirectory);
        File::ensureDirectoryExists($dataDirectory);

        $basePayload = [
            'schema_version' => 1,
            'school_term' => ['id' => 2098, 'year' => 2098, 'period' => '1° Semestre'],
            'series' => [
                'elected' => ['Ativo', 'Concluído'],
                'pending' => ['Aguardando Confirmação'],
                'refused' => ['Recusado'],
            ],
            'current' => [
                'totals' => ['elected' => 0, 'pending' => 0, 'refused' => 0],
                'by_department' => [
                    'MAC' => ['elected' => 0, 'pending' => 0, 'refused' => 0],
                ],
            ],
        ];

        $emptyPayload = $basePayload + ['history' => [], 'courses' => []];
        $dataPayload = $basePayload + [
            'history' => [
                ['year' => 2025, 'period' => '1° Semestre', 'department' => 'MAC', 'elected' => 3],
            ],
            'courses' => [
                ['tipo' => 'Graduação', 'local' => 'IME', 'count' => 2],
            ],
        ];

        try {
            $this->runCreateGraphs($emptyPayload, 2096, $emptyDirectory);
            $this->runCreateGraphs($dataPayload, 2098, $dataDirectory);

            $this->assertFileExists($dataDirectory.'/monitorias_por_departamento.jpg');
            $this->assertFileExists($dataDirectory.'/monitorias_pie_2098.jpg');
            $this->assertFileExists($emptyDirectory.'/monitorias_por_departamento.jpg');
            $this->assertFileExists($emptyDirectory.'/monitorias_pie_2096.jpg');

            $this->assertNotSame(
                sha1_file($emptyDirectory.'/monitorias_por_departamento.jpg'),
                sha1_file($dataDirectory.'/monitorias_por_departamento.jpg'),
                'A série histórica não pode virar "Sem dados" quando o período corrente está vazio.'
            );
            $this->assertNotSame(
                sha1_file($emptyDirectory.'/monitorias_pie_2096.jpg'),
                sha1_file($dataDirectory.'/monitorias_pie_2098.jpg'),
                'O perfil de cursos não pode virar "Sem dados" quando o período corrente está vazio.'
            );
        } finally {
            File::deleteDirectory($runDirectory);
        }
    }

    public function test_create_graphs_nao_consulta_o_banco_de_producao(): void
    {
        $script = File::get(base_path('app/Scripts/Python/create_graphs.py'));

        $this->assertStringContainsString('--data-file', $script);
        $this->assertStringNotContainsString('pymysql', $script);
        $this->assertStringNotContainsString('sqlalchemy', $script);
        $this->assertStringNotContainsString('create_engine', $script);
        $this->assertStringNotContainsString('DB_HOST', $script);
    }

    public function test_create_graphs_consome_apenas_o_arquivo_de_dados_do_dto(): void
    {
        $runDirectory = storage_path('app/graphs/runs/test-'.uniqid());
        File::ensureDirectoryExists($runDirectory);

        $dataFile = $runDirectory.'/input.json';
        $payload = [
            'schema_version' => 1,
            'school_term' => ['id' => 2097, 'year' => 2097, 'period' => '2° Semestre'],
            'series' => [
                'elected' => ['Ativo', 'Concluído'],
                'pending' => ['Aguardando Confirmação'],
                'refused' => ['Recusado'],
            ],
            'current' => [
                'totals' => ['elected' => 2, 'pending' => 1, 'refused' => 1],
                'by_department' => [
                    'MAC' => ['elected' => 2, 'pending' => 1, 'refused' => 1],
                ],
            ],
            'history' => [
                ['year' => 2097, 'period' => '2° Semestre', 'department' => 'MAC', 'elected' => 2],
            ],
            'courses' => [],
        ];

        File::put($dataFile, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        try {
            $process = new Process([
                (string) config('monitoria.report.python_cmd'),
                base_path().'/app/Scripts/Python/create_graphs.py',
                '2097',
                '--output-dir='.$runDirectory,
                '--data-file='.$dataFile,
            ]);

            $process->setTimeout(120);
            $process->run();

            $this->assertTrue(
                $process->isSuccessful(),
                $process->getErrorOutput().$process->getOutput()
            );

            $summary = json_decode(File::get($runDirectory.'/monitorias_summary.json'), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(2, $summary['totals']['elected']);
            $this->assertSame(1, $summary['totals']['pending']);
            $this->assertSame(1, $summary['totals']['refused']);
            $this->assertSame(2, $summary['by_department']['MAC']['elected']);
            $this->assertFileExists($runDirectory.'/monitorias_por_departamento.jpg');
            $this->assertFileExists($runDirectory.'/monitorias_pie_2097.jpg');
        } finally {
            File::deleteDirectory($runDirectory);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function runCreateGraphs(array $payload, int $termId, string $directory): void
    {
        $dataFile = $directory.'/input.json';
        File::put($dataFile, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $process = new Process([
            (string) config('monitoria.report.python_cmd'),
            base_path().'/app/Scripts/Python/create_graphs.py',
            (string) $termId,
            '--output-dir='.$directory,
            '--data-file='.$dataFile,
        ]);

        $process->setTimeout(120);
        $process->run();

        $this->assertTrue(
            $process->isSuccessful(),
            $process->getErrorOutput().$process->getOutput()
        );
    }
}
