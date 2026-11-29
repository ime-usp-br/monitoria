<?php

namespace App\Services\Reports;

use App\Models\SchoolTerm;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Isola a execução do Python de gráficos por período (TEC-10/TEC-12).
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
            $process = new Process([
                (string) config('monitoria.report.python_cmd'),
                base_path().'/app/Scripts/Python/create_graphs.py',
                (string) $termId,
                '--output-dir='.$runDirectory,
            ]);

            $process->setTimeout(120);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(trim($process->getErrorOutput() ?: $process->getOutput()));
            }

            foreach (File::files($runDirectory) as $file) {
                File::copy($file->getPathname(), $finalDirectory.'/'.$file->getFilename());
            }
        } finally {
            File::deleteDirectory($runDirectory);
        }
    }
}
