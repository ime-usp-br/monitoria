<?php

namespace App\Services;

use App\Models\Instructor;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fonte única de importação de turmas do Replicado (DOS-023/DTC-012).
 *
 * O job de importação, o comando `sync:class-instructors` e o cadastro manual
 * passam por este serviço. Toda a escrita de turma, docente e horário é
 * delegada ao dono das tabelas (`SchoolClassManagementService`), de modo que
 * não existam caminhos concorrentes de importação.
 *
 * A importação é aditiva e idempotente: reexecuções atualizam os atributos
 * oriundos do Replicado e reanexam os mesmos vínculos, sem remover turmas,
 * docentes ou horários cadastrados localmente.
 */
class SchoolClassImportService
{
    public function __construct(
        private SchoolClassManagementService $management
    ) {
    }

    /**
     * Cadastro manual de turma (tela de criação). Passa pelo mesmo serviço de
     * importação, que delega a escrita ao dono das tabelas.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $instructors
     * @return array{status: string, schoolclass: SchoolClass}
     */
    public function store(SchoolTerm $term, array $attributes, array $instructors): array
    {
        return $this->management->store($term, $attributes, $instructors);
    }

    /**
     * Importa (ou atualiza) um conjunto de turmas do Replicado em lotes
     * transacionais. Um lote com falha não impede os seguintes nem remove o
     * que já existe no banco.
     *
     * @param  array<int, array<string, mixed>>  $turmas
     * @param  (callable(int, int): void)|null  $onProgress
     */
    public function importTerm(SchoolTerm $term, array $turmas, ?callable $onProgress = null): int
    {
        $total = count($turmas);

        if ($total === 0) {
            if ($onProgress !== null) {
                $onProgress(0, 0);
            }

            return 0;
        }

        $chunkSize = max(1, (int) config('queue.batch.chunk_size', 100));
        $processed = 0;

        foreach (array_chunk($turmas, $chunkSize) as $chunk) {
            DB::transaction(function () use ($term, $chunk) {
                foreach ($chunk as $turma) {
                    $this->importTurma($term, $turma);
                }
            });

            $processed += count($chunk);

            if ($onProgress !== null) {
                $onProgress($processed, $total);
            }
        }

        return $processed;
    }

    /**
     * Importa uma única turma do Replicado, preservando vínculos existentes.
     *
     * @param  array<string, mixed>  $turma
     */
    public function importTurma(SchoolTerm $term, array $turma): ?SchoolClass
    {
        $attributes = array_intersect_key($turma, array_flip([
            'codtur',
            'coddis',
            'nomdis',
            'tiptur',
            'dtainitur',
            'dtafimtur',
            'department_id',
        ]));

        $instructors = $this->normalizeInstructors((array) ($turma['instructors'] ?? []));
        $schedules = array_values(array_filter(
            (array) ($turma['class_schedules'] ?? []),
            static fn ($schedule): bool => is_array($schedule)
        ));

        return $this->management->importFromReplicado($term, $attributes, $instructors, $schedules);
    }

    /**
     * Adiciona os docentes ausentes planejados pelo comando
     * `sync:class-instructors`, em transação única e estritamente aditiva.
     *
     * A transação é aberta explicitamente porque o comando precisa devolver um
     * relatório JSON com o erro de commit sem interromper o processo.
     *
     * @param  array<string, mixed>  $syncPlan
     * @return array<string, mixed>
     */
    public function addMissingInstructors(array $syncPlan, SchoolTerm $term): array
    {
        $results = [
            'classes_processed' => 0,
            'instructors_created' => 0,
            'relationships_created' => 0,
            'errors' => [],
            'execution_start' => now(),
            'class_results' => [],
        ];

        DB::beginTransaction();

        try {
            foreach ($syncPlan['classes_to_sync'] ?? [] as $classSync) {
                $localClass = SchoolClass::find($classSync['local_class']['id'] ?? null);
                $instructorsAdded = 0;
                $classErrors = [];

                if (! $localClass) {
                    continue;
                }

                foreach ($classSync['instructors_to_add'] ?? [] as $instructorData) {
                    $codpes = (string) ($instructorData['codpes'] ?? '');

                    if ($codpes === '') {
                        $classErrors[] = [
                            'instructor_codpes' => $codpes,
                            'error' => 'Docente sem codpes nos dados do Replicado.',
                        ];

                        continue;
                    }

                    try {
                        $instructor = $this->upsertInstructor($instructorData);

                        if (! $localClass->instructors()->where('instructor_id', $instructor->getKey())->exists()) {
                            $localClass->instructors()->attach($instructor->getKey());
                            $instructorsAdded++;
                            $results['relationships_created']++;
                        }
                    } catch (Throwable $exception) {
                        $classErrors[] = [
                            'instructor_codpes' => $codpes,
                            'error' => $exception->getMessage(),
                        ];
                    }
                }

                $results['class_results'][] = [
                    'class_id' => $localClass->id,
                    'codtur' => $localClass->codtur,
                    'coddis' => $localClass->coddis,
                    'instructors_added' => $instructorsAdded,
                    'errors' => $classErrors,
                    'success' => empty($classErrors),
                ];

                $results['classes_processed']++;
            }

            DB::commit();
            $results['execution_time'] = now()->diffInSeconds($results['execution_start']).'s';
        } catch (Throwable $exception) {
            DB::rollback();
            $results['errors'][] = 'Transaction failed: '.$exception->getMessage();
        }

        return $results;
    }

    /**
     * @param  array<int, mixed>  $instructors
     * @return array<int, array<string, mixed>>
     */
    private function normalizeInstructors(array $instructors): array
    {
        $normalized = [];

        foreach ($instructors as $instructor) {
            if (! is_array($instructor) || empty($instructor['codpes'])) {
                continue;
            }

            $normalized[] = $instructor;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $instructorData
     */
    private function upsertInstructor(array $instructorData): Instructor
    {
        $values = [];

        foreach (['nompes', 'nome_social', 'codema', 'department_id'] as $field) {
            if (array_key_exists($field, $instructorData) && $instructorData[$field] !== null) {
                $values[$field] = $instructorData[$field];
            }
        }

        return Instructor::updateOrCreate(
            ['codpes' => (string) $instructorData['codpes']],
            $values
        );
    }
}
