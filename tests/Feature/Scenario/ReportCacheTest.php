<?php

namespace Tests\Feature\Scenario;

use App\Models\Selection;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfCache;
use App\Services\Reports\ReportPdfRenderer;

class CountingReportGraphService extends ReportGraphService
{
    public int $calls = 0;

    public function generate(\App\Models\SchoolTerm $term): void
    {
        $this->calls++;
    }
}

class FakeReportPdfRenderer extends ReportPdfRenderer
{
    public function render(string $view, \App\Services\Reports\ReportData $data): string
    {
        return '%PDF-1.4 fake '.$view;
    }
}

class TempArtifactReportPdfCache extends ReportPdfCache
{
    /** @var array<int, string> */
    public array $files = [];

    protected function artifactFiles(): array
    {
        return $this->files;
    }
}

class ReportCacheTest extends ScenarioTestCase
{
    public function test_segundo_download_nao_executa_python_novamente(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $graphService = new CountingReportGraphService();
        $this->app->instance(ReportGraphService::class, $graphService);
        $this->app->instance(ReportPdfRenderer::class, new FakeReportPdfRenderer());

        $first = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk();

        $this->actingAs($env['secretaria'])
            ->get('/reports/download/'.$first->json('generation'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $second = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk();

        $this->actingAs($env['secretaria'])
            ->get('/reports/download/'.$second->json('generation'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertSame(1, $graphService->calls);
    }

    public function test_alteracao_em_selecao_invalida_o_pdf(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $cache = app(ReportPdfCache::class);

        $cache->store((int) $env['term']->id, 'internal', '%PDF-1.4 fake');
        $this->assertTrue($cache->isValid((int) $env['term']->id, 'internal'));

        $selection->update(['sitatl' => 'Concluido']);

        $this->assertFalse($cache->isValid((int) $env['term']->id, 'internal'));
    }

    public function test_remember_executa_o_callback_uma_unica_vez(): void
    {
        $env = $this->seedEnvironment();
        $cache = app(ReportPdfCache::class);
        $calls = 0;

        $first = $cache->remember((int) $env['term']->id, 'internal', function () use (&$calls) {
            $calls++;

            return '%PDF-1.4 primeiro';
        });

        $second = $cache->remember((int) $env['term']->id, 'internal', function () use (&$calls) {
            $calls++;

            return '%PDF-1.4 segundo';
        });

        $this->assertSame(1, $calls);
        $this->assertSame($first, $second);
    }

    public function test_ctn_035_mudanca_durante_a_geracao_nao_fixa_pdf_antigo(): void
    {
        $env = $this->seedEnvironment();
        $termId = (int) $env['term']->id;

        $cache = app(ReportPdfCache::class);
        $cache->invalidate($termId);

        $calls = 0;

        $content = $cache->remember($termId, 'internal', function () use ($env, &$calls) {
            $calls++;

            if ($calls === 1) {
                // Dados mudam depois que o conteúdo já foi gerado com o estado
                // anterior, mas antes do store() — cenário do FIS-001.
                $this->createEnrollment([
                    'student_id' => $this->createStudent()->id,
                    'school_class_id' => $env['class']->id,
                ]);

                return '%PDF-1.4 conteudo-gerado-com-dados-antigos';
            }

            return '%PDF-1.4 conteudo-gerado-com-dados-novos';
        });

        $this->assertSame(2, $calls, 'O conteúdo gerado com dados antigos deve ser descartado e regenerado.');
        $this->assertSame('%PDF-1.4 conteudo-gerado-com-dados-novos', $content);
        $this->assertSame(
            '%PDF-1.4 conteudo-gerado-com-dados-novos',
            $cache->read($termId, 'internal'),
            'O PDF servido na sequência deve refletir o dado novo, não o antigo.'
        );
        $this->assertTrue($cache->isValid($termId, 'internal'));
    }

    public function test_ctn_035_nova_inscricao_muda_a_chave_e_invalida_o_pdf(): void
    {
        $env = $this->seedEnvironment();
        $termId = (int) $env['term']->id;
        $cache = app(ReportPdfCache::class);

        $cache->store($termId, 'internal', '%PDF-1.4 fake');
        $before = $cache->cacheKey($termId, 'internal');
        $this->assertTrue($cache->isValid($termId, 'internal'));

        $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $env['class']->id,
        ]);

        $this->assertNotSame($before, $cache->cacheKey($termId, 'internal'));
        $this->assertFalse($cache->isValid($termId, 'internal'));
    }

    public function test_ctn_035_nova_solicitacao_muda_a_chave_e_invalida_o_pdf(): void
    {
        $env = $this->seedEnvironment();
        $termId = (int) $env['term']->id;
        $cache = app(ReportPdfCache::class);

        $cache->store($termId, 'external', '%PDF-1.4 fake');
        $before = $cache->cacheKey($termId, 'external');
        $this->assertTrue($cache->isValid($termId, 'external'));

        $this->createRequisition([
            'school_class_id' => $env['class']->id,
            'instructor_id' => $this->createInstructor()->id,
        ]);

        $this->assertNotSame($before, $cache->cacheKey($termId, 'external'));
        $this->assertFalse($cache->isValid($termId, 'external'));
    }

    public function test_ctn_035_artefatos_de_renderizacao_participam_da_chave(): void
    {
        $this->assertSame([
            'resources/views/reports/latex.blade.php',
            'resources/views/reports/latex-external.blade.php',
            'app/Scripts/Python/create_graphs.py',
            'config/laratex.php',
            'config/monitoria.php',
        ], ReportPdfCache::ARTIFACT_PATHS);

        $env = $this->seedEnvironment();
        $termId = (int) $env['term']->id;
        $artifact = tempnam(sys_get_temp_dir(), 'report-artifact-');
        file_put_contents($artifact, 'template-v1');
        clearstatcache(true, $artifact);

        $cache = new TempArtifactReportPdfCache();
        $cache->files = [$artifact];

        try {
            $before = $cache->cacheKey($termId, 'internal');

            file_put_contents($artifact, 'template-v2');
            clearstatcache(true, $artifact);

            $this->assertNotSame($before, $cache->cacheKey($termId, 'internal'));
        } finally {
            @unlink($artifact);
        }
    }
}
