<?php

namespace App\Jobs;

use App\Models\ReportGeneration;
use App\Models\Selection;
use App\Services\CertificateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Ismaelw\LaraTeX\LaraTeX;
use Throwable;

/**
 * Gera o PDF do atestado fora do request (DTC-002), usando o mesmo contrato
 * de estado e download do relatório.
 */
class GenerateCertificatePdf implements ShouldQueue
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

        if (! $generation || $generation->type !== ReportGeneration::TYPE_CERTIFICATE) {
            return;
        }

        if ($generation->isReady() && $generation->absolutePath() !== null && File::exists($generation->absolutePath())) {
            return;
        }

        $selection = Selection::find($generation->selection_id);

        if (! $selection) {
            $generation->markFailed('Seleção do atestado não encontrada.');

            return;
        }

        try {
            $service = app(CertificateService::class);
            $template = $service->templateFor($selection);
            $fileName = $generation->file_name ?: $service->filenameFor($selection);
            $relativePath = 'reports/certificates/'.$selection->getKey().'-'.$generation->getKey()
                .'-'.substr(hash('sha256', $template), 0, 12).'.pdf';
            $absolutePath = storage_path('app/'.ltrim($relativePath, '/'));

            File::ensureDirectoryExists(dirname($absolutePath));

            (new LaraTeX($template))
                ->with(['selection' => $selection])
                ->savePdf($absolutePath);

            $generation->markReady($relativePath, $fileName);
        } catch (Throwable $exception) {
            $generation->markFailed($exception);

            Log::error('Falha ao gerar PDF do atestado em job assíncrono.', [
                'generation_id' => $generation->getKey(),
                'selection_id' => $generation->selection_id,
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
