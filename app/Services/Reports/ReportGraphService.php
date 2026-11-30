<?php

namespace App\Services\Reports;

use App\Enums\SelectionStatus;
use App\Models\SchoolTerm;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Isola a execução do Python de gráficos por período (TEC-10/TEC-12).
 *
 * O PHP é a única via de dados do relatório (DOS-023/DTC-012): o payload é
 * montado a partir do DTO `ReportData` e entregue ao Python em arquivo. O
 * script recebe apenas esse arquivo e nunca consulta o banco de produção.
 */
class ReportGraphService
{
    public function outputDirectory(int $termId): string
    {
        return storage_path('app/graphs/'.$termId);
    }

    public function generate(SchoolTerm $term): void
    {
        $termId = (int) $term->getKey();
        $runDirectory = storage_path('app/graphs/runs/'.Str::uuid());
        $finalDirectory = $this->outputDirectory($termId);

        File::ensureDirectoryExists($runDirectory);
        File::ensureDirectoryExists($finalDirectory);

        try {
            // O chamador pode entregar apenas o identificador do período
            // (ex.: geração assíncrona); o DTO é sempre construído a partir do
            // estado persistido, nunca do modelo parcial.
            $resolvedTerm = SchoolTerm::find($termId) ?? $term;
            $data = app(ReportService::class)->forTerm($resolvedTerm);

            $dataFile = $runDirectory.'/report-input.json';
            File::put(
                $dataFile,
                json_encode($this->payloadFor($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            );

            $process = new Process([
                (string) config('monitoria.report.python_cmd'),
                base_path().'/app/Scripts/Python/create_graphs.py',
                (string) $termId,
                '--output-dir='.$runDirectory,
                '--data-file='.$dataFile,
            ]);

            $process->setTimeout(120);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(trim($process->getErrorOutput() ?: $process->getOutput()));
            }

            foreach (File::files($runDirectory) as $file) {
                $isSummary = $file->getFilename() === 'monitorias_summary.json';

                if (! $isSummary && $file->getExtension() !== 'jpg') {
                    continue;
                }

                File::copy($file->getPathname(), $finalDirectory.'/'.$file->getFilename());
            }
        } finally {
            File::deleteDirectory($runDirectory);
        }
    }

    /**
     * Converte o DTO do relatório no contrato consumido pelo renderizador
     * Python. Nenhum campo é lido diretamente do banco neste ponto.
     *
     * @return array<string, mixed>
     */
    public function payloadFor(ReportData $data): array
    {
        $departments = [];

        foreach ($data->departments as $abbreviation => $department) {
            $departments[(string) $abbreviation] = [
                'elected' => (int) ($department['elected'] ?? 0),
                'pending' => (int) ($department['pending'] ?? 0),
                'refused' => (int) ($department['refused'] ?? 0),
            ];
        }

        return [
            'schema_version' => 1,
            'school_term' => [
                'id' => $data->termId,
                'year' => $data->year,
                'period' => $data->period,
            ],
            'series' => [
                'elected' => [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value, 'Concluido'],
                'pending' => [SelectionStatus::AguardandoConfirmacao->value, 'Selecionado'],
                'refused' => [SelectionStatus::Recusado->value],
            ],
            'current' => [
                'totals' => [
                    'elected' => (int) ($data->totals['elected'] ?? 0),
                    'pending' => (int) ($data->totals['pending'] ?? 0),
                    'refused' => (int) ($data->totals['refused'] ?? 0),
                ],
                'by_department' => $departments,
            ],
            'history' => array_values($data->graphData['history'] ?? []),
            'courses' => array_values($data->graphData['courses'] ?? []),
        ];
    }
}
