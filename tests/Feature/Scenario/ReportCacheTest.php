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

class ReportCacheTest extends ScenarioTestCase
{
    public function test_segundo_download_nao_executa_python_novamente(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $graphService = new CountingReportGraphService();
        $this->app->instance(ReportGraphService::class, $graphService);
        $this->app->instance(ReportPdfRenderer::class, new FakeReportPdfRenderer());

        $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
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
}
