<?php

namespace Tests\Feature\Scenario;

use App\Jobs\GenerateReportPdf;
use App\Models\ReportGeneration;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfCache;
use App\Services\Reports\ReportPdfRenderer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

class TempArtifactGenerationCache extends ReportPdfCache
{
    /** @var array<int, string> */
    public array $files = [];

    protected function artifactFiles(): array
    {
        return $this->files;
    }
}

class ReportGenerationStateTest extends ScenarioTestCase
{
    protected function fakeReportPipeline(): void
    {
        $this->app->instance(ReportGraphService::class, new class extends ReportGraphService {
            public function generate(\App\Models\SchoolTerm $term): void
            {
            }
        });

        $this->app->instance(ReportPdfRenderer::class, new class extends ReportPdfRenderer {
            public function render(string $view, \App\Services\Reports\ReportData $data): string
            {
                return '%PDF-1.4 relatorio-assincrono';
            }
        });
    }

    public function test_ctn_035_post_enfileira_job_e_responde_estado_gerando_com_identificador(): void
    {
        Queue::fake();

        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk()
            ->assertJson([
                'state' => ReportGeneration::STATUS_GENERATING,
                'estado' => ReportGeneration::STATUS_GENERATING,
            ]);

        $generationId = $response->json('generation');

        $this->assertNotNull($generationId);
        $this->assertSame($generationId, $response->json('id'));

        $this->assertDatabaseHas('report_generations', [
            'id' => $generationId,
            'type' => ReportGeneration::TYPE_REPORT,
            'status' => ReportGeneration::STATUS_GENERATING,
            'school_term_id' => $env['term']->id,
            'requested_by_user_id' => $env['secretaria']->id,
        ]);

        Queue::assertPushed(GenerateReportPdf::class);
    }

    public function test_ctn_035_job_bem_sucedido_marca_pronto_e_grava_pdf_no_storage(): void
    {
        $this->fakeReportPipeline();

        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk();

        $generation = ReportGeneration::findOrFail($response->json('generation'));

        $this->assertSame(ReportGeneration::STATUS_READY, $generation->status);
        $this->assertNotNull($generation->file_path);
        $this->assertTrue(File::exists($generation->absolutePath()));
        $this->assertStringStartsWith('%PDF-1.4', File::get($generation->absolutePath()));
        $this->assertSame(
            hash('sha256', File::get($generation->absolutePath())),
            File::get($generation->absolutePath().'.sha256')
        );
    }

    public function test_ctn_035_download_entrega_pdf_ao_dono_com_content_type_correto(): void
    {
        $this->fakeReportPipeline();

        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk();

        $generationId = $response->json('generation');

        $this->actingAs($env['secretaria'])
            ->get('/reports/download/'.$generationId)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $otherAuthorizedUser = $this->presidente();

        $this->actingAs($otherAuthorizedUser)
            ->get('/reports/download/'.$generationId)
            ->assertForbidden();
    }

    public function test_ctn_035_lock_de_geracao_expira_abaixo_do_timeout_do_fpm_e_e_liberado_em_falha(): void
    {
        $this->assertLessThan(60, ReportPdfCache::LOCK_TTL_SECONDS);
        $this->assertLessThanOrEqual(60, ReportPdfCache::LOCK_WAIT_SECONDS);

        $term = $this->createOpenTerm();
        $cache = app(ReportPdfCache::class);
        $lockKey = 'report:pdf:'.$term->id.':internal';

        try {
            $cache->remember((int) $term->id, 'internal', function (): string {
                throw new \RuntimeException('Falha simulada no processo de geração.');
            });

            $this->fail('A exceção do callback deveria ter sido propagada.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Falha simulada no processo de geração.', $exception->getMessage());
        }

        $lock = Cache::lock($lockKey, ReportPdfCache::LOCK_TTL_SECONDS);
        $this->assertTrue($lock->get(), 'A trava deveria ter sido liberada no finally.');
        $lock->release();
    }

    public function test_ctn_035_chave_do_artefato_muda_com_template_script_e_configuracao(): void
    {
        $this->assertContains('resources/views/reports/latex.blade.php', ReportPdfCache::ARTIFACT_PATHS);
        $this->assertContains('app/Scripts/Python/create_graphs.py', ReportPdfCache::ARTIFACT_PATHS);
        $this->assertContains('config/laratex.php', ReportPdfCache::ARTIFACT_PATHS);
        $this->assertContains('config/monitoria.php', ReportPdfCache::ARTIFACT_PATHS);

        $term = $this->createOpenTerm();
        $artifact = tempnam(sys_get_temp_dir(), 'generation-artifact-');
        file_put_contents($artifact, 'template-v1');
        clearstatcache(true, $artifact);

        $cache = new TempArtifactGenerationCache();
        $cache->files = [$artifact];

        try {
            $before = $cache->generationPath((int) $term->id, 'internal');

            file_put_contents($artifact, 'template-v2');
            clearstatcache(true, $artifact);

            $this->assertNotSame($before, $cache->generationPath((int) $term->id, 'internal'));
        } finally {
            @unlink($artifact);
        }
    }
}
