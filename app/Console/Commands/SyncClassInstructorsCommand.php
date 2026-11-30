<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Services\SchoolClassImportService;
use App\Services\SchoolTermLocator;
use Illuminate\Support\Collection;
use Exception;
use DB;

class SyncClassInstructorsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sync:class-instructors 
                            {--schoolterm= : Specific school term ID (default: open term)}
                            {--dry-run : Return JSON preview without applying changes}
                            {--class= : Sync specific class ID only}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync class instructors between local database and Replicado (additive only)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        try {
            // Validation
            if (!$this->validateEnvironment()) {
                return $this->jsonError('Environment validation failed', 1);
            }

            // Get school term
            $schoolTerm = $this->getSchoolTerm();
            if (!$schoolTerm) {
                return $this->jsonError('No school term found', 1);
            }

            // Collect data
            $localClasses = $this->collectLocalData($schoolTerm);
            $replicadoClasses = $this->collectReplicadoData($schoolTerm);

            // Find missing instructors
            $syncPlan = $this->findMissingInstructors($localClasses, $replicadoClasses);

            if ($this->option('dry-run')) {
                // Return JSON preview for frontend
                $this->outputJson($this->generateDryRunResponse($syncPlan, $schoolTerm));
                return 0;
            } else {
                // A escrita passa pelo mesmo serviço de importação usado pelo
                // job e pelo cadastro manual (DOS-023/DTC-012).
                $results = app(SchoolClassImportService::class)
                    ->addMissingInstructors($syncPlan, $schoolTerm);

                $this->outputJson($this->generateProductionResponse($results, $schoolTerm));
                return 0;
            }

        } catch (Exception $e) {
            return $this->jsonError($e->getMessage(), 1);
        }
    }

    /**
     * Validate environment requirements
     */
    private function validateEnvironment(): bool
    {
        // Access goes through the typed Replicado adapter; the vendor package
        // is no longer required on the runtime path (DTC-001).
        // Check UNIDADE configuration
        if (!config('monitoria.unidade')) {
            return false;
        }

        // Check database connection
        try {
            DB::connection()->getPdo();
        } catch (Exception $e) {
            return false;
        }

        return true;
    }

    /**
     * Get school term for synchronization
     */
    private function getSchoolTerm(): ?SchoolTerm
    {
        if ($schoolTermId = $this->option('schoolterm')) {
            return SchoolTerm::find($schoolTermId);
        }

        return app(SchoolTermLocator::class)->forStage('turmas');
    }

    /**
     * Collect local classes and their instructors
     */
    private function collectLocalData(SchoolTerm $schoolTerm): Collection
    {
        $query = SchoolClass::with(['instructors', 'department'])
            ->where('school_term_id', $schoolTerm->id);

        // Filter by specific class if requested
        if ($classId = $this->option('class')) {
            $query->where('id', $classId);
        }

        return $query->get()->map(function ($class) {
            return [
                'id' => $class->id,
                'codtur' => $class->codtur,
                'coddis' => $class->coddis,
                'nomdis' => $class->nomdis,
                'key' => $class->codtur . '_' . $class->coddis,
                'instructors' => $class->instructors->map(function($instructor) {
                    return [
                        'id' => $instructor->id,
                        'codpes' => $instructor->codpes,
                        'nompes' => $instructor->nompes,
                        'codema' => $instructor->codema
                    ];
                })->toArray(),
                'instructor_codes' => $class->instructors->pluck('codpes')->toArray()
            ];
        });
    }

    /**
     * Collect Replicado classes and their instructors
     */
    private function collectReplicadoData(SchoolTerm $schoolTerm): Collection
    {
        // Indisponibilidade do Replicado não pode virar coleção vazia: a exceção
        // tipada sobe para handle() e o comando termina com erro observável.
        $replicadoData = SchoolClass::getFromReplicadoBySchoolTerm($schoolTerm);

        return collect($replicadoData)->map(function ($class) {
            return [
                'codtur' => $class['codtur'],
                'coddis' => $class['coddis'],
                'nomdis' => $class['nomdis'],
                'key' => $class['codtur'] . '_' . $class['coddis'],
                'instructors' => collect($class['instructors'] ?? [])->map(function($instructor) {
                    return [
                        'codpes' => $instructor['codpes'] ?? '',
                        'nompes' => $instructor['nompes'] ?? '',
                        'codema' => $instructor['codema'] ?? '',
                        'department_id' => $instructor['department_id'] ?? null
                    ];
                })->toArray(),
                'instructor_codes' => collect($class['instructors'] ?? [])->pluck('codpes')->toArray()
            ];
        });
    }

    /**
     * Find instructors that need to be added (additive only)
     */
    private function findMissingInstructors(Collection $localClasses, Collection $replicadoClasses): array
    {
        $syncPlan = [
            'classes_to_sync' => [],
            'total_instructors_to_add' => 0,
            'classes_analyzed' => $localClasses->count(),
            'errors' => []
        ];

        foreach ($localClasses as $localClass) {
            $replicadoClass = $replicadoClasses->firstWhere('key', $localClass['key']);
            
            if (!$replicadoClass) {
                // Class exists locally but not in Replicado - skip
                continue;
            }

            // Find instructors in Replicado but not in local (additive only)
            $localCodes = array_values(array_unique($localClass['instructor_codes']));
            $replicadoCodes = array_values(array_unique($replicadoClass['instructor_codes']));
            $missingCodes = array_diff($replicadoCodes, $localCodes);

            if (!empty($missingCodes)) {
                $instructorsToAdd = collect($replicadoClass['instructors'])
                    ->whereIn('codpes', $missingCodes)
                    ->values()
                    ->toArray();

                $syncPlan['classes_to_sync'][] = [
                    'local_class' => $localClass,
                    'replicado_class' => $replicadoClass,
                    'instructors_to_add' => $instructorsToAdd,
                    'missing_codes' => $missingCodes
                ];

                $syncPlan['total_instructors_to_add'] += count($instructorsToAdd);
            }
        }

        return $syncPlan;
    }

    /**
     * Generate dry-run JSON response for frontend
     */
    private function generateDryRunResponse(array $syncPlan, SchoolTerm $schoolTerm): array
    {
        $changes = [];

        foreach ($syncPlan['classes_to_sync'] as $classSync) {
            $changes[] = [
                'class_id' => $classSync['local_class']['id'],
                'class_code' => $classSync['local_class']['codtur'],
                'class_name' => $classSync['local_class']['nomdis'],
                'current_instructors' => $classSync['local_class']['instructors'],
                'instructors_to_add' => $classSync['instructors_to_add']
            ];
        }

        return [
            'status' => 'preview',
            'school_term' => [
                'id' => $schoolTerm->id,
                'period' => $schoolTerm->period,
                'year' => $schoolTerm->year
            ],
            'summary' => [
                'classes_analyzed' => $syncPlan['classes_analyzed'],
                'instructors_to_add' => $syncPlan['total_instructors_to_add'],
                'classes_affected' => count($syncPlan['classes_to_sync'])
            ],
            'changes' => $changes,
            'errors' => $syncPlan['errors']
        ];
    }

    /**
     * Generate production execution JSON response for frontend
     */
    private function generateProductionResponse(array $results, SchoolTerm $schoolTerm): array
    {
        return [
            'status' => 'completed',
            'school_term' => [
                'id' => $schoolTerm->id,
                'period' => $schoolTerm->period,
                'year' => $schoolTerm->year
            ],
            'summary' => [
                'classes_processed' => $results['classes_processed'],
                'instructors_created' => $results['instructors_created'],
                'relationships_created' => $results['relationships_created'],
                'execution_time' => $results['execution_time'] ?? 'N/A'
            ],
            'results' => $results['class_results'],
            'errors' => $results['errors']
        ];
    }

    /**
     * Output JSON response
     */
    private function outputJson(array $data): void
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Output JSON error response
     */
    private function jsonError(string $message, int $exitCode): int
    {
        $this->outputJson([
            'status' => 'error',
            'message' => $message,
            'exit_code' => $exitCode
        ]);
        
        return $exitCode;
    }
}