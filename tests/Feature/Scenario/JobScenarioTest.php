<?php

namespace Tests\Feature\Scenario;

use App\Jobs\ProcessGetSchoolClassesFromReplicado;
use App\Jobs\SendMailOutboxMessage;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Services\Replicado\ReplicadoUnavailableException;
use App\Services\SchoolClassImportService;
use App\Services\SchoolClassManagementService;
use App\Support\CorrelationId;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Tests\TestHelpers\ReplicadoStubs;

class JobScenarioTest extends ScenarioTestCase
{
    public function test_cen_job_001_process_school_classes_sincroniza_turmas()
    {
        $term = $this->createOpenTerm();

        $job = new ProcessGetSchoolClassesFromReplicado($term);
        $job->handle();

        // o stub do Replicado retorna uma turma MAC0110 ligada ao termo
        $class = SchoolClass::where('school_term_id', $term->id)->where('coddis', 'MAC0110')->first();
        $this->assertNotNull($class);
        $this->assertGreaterThan(0, $class->instructors()->count());
        $this->assertGreaterThan(0, $class->classschedules()->count());
    }

    public function test_cen_job_002_configuracao_do_job_de_turmas()
    {
        $term = $this->createOpenTerm();
        $job = new ProcessGetSchoolClassesFromReplicado($term);

        $this->assertSame(3600, $job->timeout);
        $this->assertSame(3600, $job->uniqueFor);
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);

        // O identificador de unicidade precisa derivar do período real; uma
        // constante (ou um prefixo sem o ID) bloquearia períodos distintos.
        $this->assertSame('schoolclasses:'.$term->getKey(), $job->uniqueId());

        $otherJob = new ProcessGetSchoolClassesFromReplicado($this->createClosedTerm());
        $this->assertNotSame($job->uniqueId(), $otherJob->uniqueId());

        $this->assertContains(\romanzipp\QueueMonitor\Traits\IsMonitored::class, class_uses(ProcessGetSchoolClassesFromReplicado::class));
    }

    public function test_cen_job_003_importacao_vazia_nao_divide_por_zero()
    {
        $this->app->instance(\App\Services\Replicado\ReplicadoService::class, new class extends \App\Services\Replicado\ReplicadoService {
            public function rows(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): array
            {
                return [];
            }
        });

        $term = $this->createOpenTerm();
        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $this->assertSame(0, SchoolClass::where('school_term_id', $term->id)->count());
    }

    public function test_cen_job_005_ctn_034_importacao_indisponivel_falha_sem_concluir_como_sucesso()
    {
        $term = $this->createOpenTerm();

        ReplicadoStubs::mode('unavailable');

        try {
            (new ProcessGetSchoolClassesFromReplicado($term))->handle();
            $this->fail('A indisponibilidade do Replicado deveria interromper a importação.');
        } catch (ReplicadoUnavailableException $exception) {
            $this->assertStringContainsString('indispon', strtolower($exception->getMessage()));
        }

        // A importação não conclui como sucesso e nenhuma turma em branco é criada.
        $this->assertSame(0, SchoolClass::where('school_term_id', $term->id)->count());
        $this->assertDatabaseMissing('school_classes', ['school_term_id' => $term->id]);
    }

    public function test_cen_job_004_importacao_preserva_vinculo_manual_de_instrutor()
    {
        $term = $this->createOpenTerm();

        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $class = SchoolClass::where('school_term_id', $term->id)->where('coddis', 'MAC0110')->firstOrFail();
        $manual = $this->createInstructor(['codpes' => 987654]);
        $class->instructors()->syncWithoutDetaching([$manual->id]);

        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $this->assertTrue($class->fresh()->instructors->contains('id', $manual->id));
    }

    public function test_cen_job_006_importacao_e_idempotente_e_nao_remove_vinculos(): void
    {
        $term = $this->createOpenTerm();

        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $class = SchoolClass::where('school_term_id', $term->id)->where('coddis', 'MAC0110')->firstOrFail();
        $manual = $this->createInstructor(['codpes' => 987655]);
        $class->instructors()->attach($manual->id);

        $classCount = SchoolClass::where('school_term_id', $term->id)->count();
        $instructorIds = $class->instructors()->get()->pluck('id')->sort()->values()->all();
        $scheduleIds = $class->classschedules()->get()->pluck('id')->sort()->values()->all();

        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $class->refresh();

        $this->assertSame($classCount, SchoolClass::where('school_term_id', $term->id)->count());
        $this->assertSame($instructorIds, $class->instructors()->get()->pluck('id')->sort()->values()->all());
        $this->assertSame($scheduleIds, $class->classschedules()->get()->pluck('id')->sort()->values()->all());
        $this->assertTrue($class->instructors->contains('id', $manual->id));
    }

    public function test_cen_job_007_importacao_usa_o_servico_unico(): void
    {
        $term = $this->createOpenTerm();

        $spy = new class(app(SchoolClassManagementService::class)) extends SchoolClassImportService {
            public int $calls = 0;

            public function importTerm(SchoolTerm $term, array $turmas, ?callable $onProgress = null): int
            {
                $this->calls++;

                return parent::importTerm($term, $turmas, $onProgress);
            }
        };

        $this->app->instance(SchoolClassImportService::class, $spy);

        (new ProcessGetSchoolClassesFromReplicado($term))->handle();

        $this->assertSame(1, $spy->calls);
        $this->assertGreaterThan(0, SchoolClass::where('school_term_id', $term->id)->count());
    }

    public function test_ctn_039_payload_da_fila_carrega_o_correlation_id_da_requisicao(): void
    {
        $original = config('queue.default');
        config(['queue.default' => 'database']);
        DB::table('jobs')->delete();

        $correlationId = 'trace-payload-01';
        CorrelationId::set($correlationId);

        try {
            SendMailOutboxMessage::dispatch(999999)->onConnection('database');

            $payload = json_decode((string) DB::table('jobs')->orderBy('id')->value('payload'), true);

            $this->assertIsArray($payload);
            $this->assertSame($correlationId, $payload['correlation_id'] ?? null);
        } finally {
            DB::table('jobs')->delete();
            config(['queue.default' => $original]);
            CorrelationId::reset();
        }
    }

    public function test_ctn_039_job_processing_reaproveita_correlation_id_do_payload(): void
    {
        CorrelationId::reset();

        $job = $this->createMock(\Illuminate\Contracts\Queue\Job::class);
        $job->method('payload')->willReturn(['correlation_id' => 'trace-listener-01']);

        (new \App\Listeners\AttachCorrelationIdToJob())->handle(new JobProcessing('database', $job));

        $this->assertSame('trace-listener-01', CorrelationId::current());

        CorrelationId::reset();
    }
}
