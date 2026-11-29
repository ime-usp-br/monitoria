<?php

namespace Tests\Feature\Scenario;

use App\Jobs\ProcessGetSchoolClassesFromReplicado;
use App\Models\SchoolClass;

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
        $this->assertSame(3600, (new ProcessGetSchoolClassesFromReplicado($this->createOpenTerm()))->timeout);
        $this->assertContains(\romanzipp\QueueMonitor\Traits\IsMonitored::class, class_uses(ProcessGetSchoolClassesFromReplicado::class));
    }
}
