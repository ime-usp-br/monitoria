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
use App\Models\ClassSchedule;
use App\Models\Instructor;
use App\Services\Replicado\ReplicadoUnavailableException;
use Illuminate\Support\Facades\DB;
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
        $total = count($turmas);
        $processed = 0;
        $chunkSize = max(1, (int) config('queue.batch.chunk_size', 100));

        // Lotes idempotentes: cada bloco é aplicado em transação própria e a
        // retomada reprocessa as mesmas turmas sem duplicar vínculos
        // (`whereBelongsTo` + `syncWithoutDetaching`). Um lote com falha não
        // impede a atualização dos seguintes nem recria turmas já importadas.
        foreach (array_chunk($turmas, $chunkSize) as $chunk) {
            DB::transaction(function () use ($chunk) {
                foreach ($chunk as $turma) {
                    $schoolclass = SchoolClass::whereBelongsTo($this->schoolterm)
                        ->where(array_intersect_key($turma, array_flip(['codtur', 'coddis'])))
                        ->first();

                    if (! $schoolclass) {
                        $schoolclass = new SchoolClass();
                        $schoolclass->fill($turma);
                        $schoolclass->save();
                    }

                    foreach ($turma['instructors'] as $instructor) {
                        $schoolclass->instructors()->syncWithoutDetaching([
                            Instructor::updateOrCreate(
                                ['codpes' => $instructor['codpes']],
                                [
                                    'nompes' => $instructor['nompes'],
                                    'nome_social' => $instructor['nome_social'] ?? null,
                                    'codema' => $instructor['codema'],
                                    'department_id' => $instructor['department_id'],
                                ]
                            )->getKey(),
                        ]);
                    }

                    foreach ($turma['class_schedules'] as $classSchedule) {
                        $schoolclass->classschedules()->syncWithoutDetaching([
                            ClassSchedule::firstOrCreate($classSchedule)->getKey(),
                        ]);
                    }
                    $schoolclass->save();
                }
            });

            $processed += count($chunk);
            $this->queueProgress(20 + (int) floor($processed * 80 / $total));
        }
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
