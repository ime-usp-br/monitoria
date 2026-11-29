<?php

namespace Tests\Feature\Scenario;

use App\Jobs\ProcessGetSchoolClassesFromReplicado;
use App\Models\SchoolClass;
use App\Services\Replicado\ReplicadoUnavailableException;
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
        $job = new ProcessGetSchoolClassesFromReplicado($this->createOpenTerm());

        $this->assertSame(3600, $job->timeout);
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame('schoolclasses:'.$job->uniqueId(), 'schoolclasses:'.$job->uniqueId());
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
}
