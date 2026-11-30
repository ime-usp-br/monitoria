<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use romanzipp\QueueMonitor\Traits\IsMonitored;
use App\Models\SchoolTerm;
use App\Models\SchoolClass;
use App\Services\Replicado\ReplicadoUnavailableException;
use App\Services\SchoolClassImportService;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessGetSchoolClassesFromReplicado implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, IsMonitored;

    private $schoolterm;

    public $timeout = 3600;

    public $tries = 1;

    /** Importação longa não deve ser reenfileirada em caso de falha. */
    public $backoff = [300];

    public $uniqueFor = 3600;

    public function __construct(SchoolTerm $schoolterm)
    {
        $this->schoolterm = $schoolterm;

        // Fila segregada: importação longa nunca disputa worker com e-mail
        // (DTC-005). O worker dedicado de `import` é o único a consumi-la.
        $this->onQueue((string) config('queue.queues.import', 'import'));
    }

    public function uniqueId(): string
    {
        return 'schoolclasses:'.$this->schoolterm->getKey();
    }

    public function progressCooldown(): int
    {
        return 1;
    }

    /**
     * Importa/atualiza turmas de forma aditiva: nunca remove turmas,
     * inscrições ou seleções existentes.
     */
    public function handle(): void
    {
        $this->queueProgress(0);

        try {
            $turmas = SchoolClass::getFromReplicadoBySchoolTerm($this->schoolterm);
        } catch (ReplicadoUnavailableException $exception) {
            // Indisponibilidade externa não é lista vazia: a importação não pode
            // concluir como sucesso e o progresso não deve chegar a 100% (INV-011).
            $this->queueProgress(0);

            throw $exception;
        }

        if ($turmas === []) {
            $this->queueProgress(100);

            return;
        }

        $this->queueProgress(20);

        // Lotes idempotentes: o serviço único de importação aplica cada bloco
        // em transação própria e a retomada reprocessa as mesmas turmas sem
        // duplicar vínculos, sem remover dados locais e sem reabrir caminho de
        // escrita concorrente (DOS-023/DTC-012).
        app(SchoolClassImportService::class)->importTerm(
            $this->schoolterm,
            $turmas,
            function (int $processed, int $total): void {
                $this->queueProgress(20 + (int) floor($processed * 80 / max(1, $total)));
            }
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Falha na importação de turmas do Replicado.', [
            'school_term_id' => $this->schoolterm->getKey(),
            'year' => $this->schoolterm->year,
            'period' => $this->schoolterm->period,
            'exception' => $exception->getMessage(),
        ]);
    }
}
