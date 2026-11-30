<?php

namespace App\Jobs;

use App\Models\ReportGeneration;
use App\Models\SchoolTerm;
use App\Models\User;
use App\Services\DepartmentScope;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfCache;
use App\Services\Reports\ReportPdfRenderer;
use App\Services\Reports\ReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gera o PDF do relatório fora do request (DTC-002).
 *
 * O job atualiza `ReportGeneration` para `pronto` somente depois de gravar o
 * artefato. Um retry reexecuta o fluxo determinístico do cache: se o PDF já
 * existe sob a chave vigente ele é reaproveitado; caso contrário é reescrito
 * no mesmo caminho derivado do fingerprint.
 */
class GenerateReportPdf implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** @var array<int, int> */
    public array $backoff = [10];

    public int $timeout = 55;

    public function __construct(private int $generationId)
    {
        // Consumido pela fila `default` do worker de produção. ETP-027 poderá
        // re-segregar a fila `reports` quando o entrypoint dedicado existir.
        $this->onQueue((string) config('queue.connections.'.config('queue.default').'.queue', 'default'));
    }

    public function handle(): void
    {
        $generation = ReportGeneration::find($this->generationId);

        if (! $generation || $generation->type !== ReportGeneration::TYPE_REPORT) {
            return;
        }

        if ($generation->isReady() && $generation->absolutePath() !== null && File::exists($generation->absolutePath())) {
            return;
        }

        $term = SchoolTerm::find($generation->school_term_id);

        if (! $term) {
            $generation->markFailed('Período letivo da geração não encontrado.');

            return;
        }

        try {
            $cache = app(ReportPdfCache::class);

            // O relatório respeita o escopo departamental de quem o solicitou
            // (INV-003/RGN-012). O escopo também entra na chave de cache para
            // um PDF recortado nunca ser servido a um leitor global.
            $viewer = User::find($generation->requested_by_user_id);
            $scope = null;

            if ($viewer !== null && DepartmentScope::restrictsToDepartment($viewer)) {
                $scope = 'dept-'.(DepartmentScope::departmentIdFor($viewer) ?? 'none');
            }

            $content = $cache->remember((int) $term->getKey(), 'internal', function () use ($term, $viewer) {
                app(ReportGraphService::class)->generate($term);

                return app(ReportPdfRenderer::class)->render(
                    'reports.latex',
                    app(ReportService::class)->forTerm($term, $viewer)
                );
            }, $scope);

            $relativePath = $cache->generationPath((int) $term->getKey(), 'internal', $scope);
            $absolutePath = storage_path('app/'.ltrim($relativePath, '/'));

            File::ensureDirectoryExists(dirname($absolutePath));
            File::put($absolutePath, $content);
            File::put($absolutePath.'.sha256', hash('sha256', $content));

            $generation->markReady($relativePath, 'relatorio.pdf');
        } catch (Throwable $exception) {
            $generation->markFailed($exception);

            Log::error('Falha ao gerar PDF do relatório em job assíncrono.', [
                'generation_id' => $generation->getKey(),
                'school_term_id' => $term->getKey(),
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        ReportGeneration::find($this->generationId)?->markFailed($exception);
    }
}
