<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Scenario\ScenarioTestCase;

class InternalEndpointsSecurityTest extends ScenarioTestCase
{
    public function test_monitor_endpoint_is_forbidden_for_students_and_teachers(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->getJson('/monitor/getimportschoolclassesjob')
            ->assertForbidden();

        $this->actingAs($env['docente'])
            ->getJson('/monitor/getimportschoolclassesjob')
            ->assertForbidden();
    }

    public function test_monitor_endpoint_returns_minimal_dto_for_secretaria(): void
    {
        $env = $this->seedEnvironment();

        DB::table(config('queue-monitor.table'))->insert([
            'job_uuid' => null,
            'job_id' => 'job-1',
            'name' => 'App\\Jobs\\ProcessGetSchoolClassesFromReplicado',
            'queue' => 'default',
            'status' => 2,
            'attempt' => 1,
            'retried' => false,
            'progress' => 42,
            'started_at' => now(),
            'queued_at' => now(),
            'finished_at' => now(),
        ]);

        $resp = $this->actingAs($env['secretaria'])
            ->getJson('/monitor/getimportschoolclassesjob')
            ->assertOk();

        $resp->assertJsonStructure(['id', 'name', 'progress', 'status', 'failed']);
        $data = $resp->json();
        $this->assertSame(42, (int) $data['progress']);
        $this->assertArrayNotHasKey('exception', $data);
        $this->assertArrayNotHasKey('data', $data);
        $this->assertArrayNotHasKey('job_id', $data);
    }

    public function test_instructor_json_requires_permission_before_querying_replicado(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->getJson('/instructors?codpes='.$env['instructor']->codpes)
            ->assertForbidden();

        $this->actingAs($env['docente'])
            ->getJson('/instructors?codpes='.$env['instructor']->codpes)
            ->assertForbidden();
    }

    public function test_instructor_json_returns_only_codpes_and_nompes_for_secretaria(): void
    {
        $env = $this->seedEnvironment();

        $resp = $this->actingAs($env['secretaria'])
            ->getJson('/instructors?codpes='.$env['instructor']->codpes)
            ->assertOk();

        $resp->assertExactJson([
            'codpes' => (string) $env['instructor']->codpes,
            'nompes' => 'Professor Do Ime',
        ]);
    }

    public function test_elected_tutors_are_restricted_to_current_instructors_and_secretaria(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['docente'])
            ->get('/schoolclasses/'.$env['class']->id.'/electedTutors')
            ->assertOk();

        $this->actingAs($this->docente())
            ->get('/schoolclasses/'.$env['class']->id.'/electedTutors')
            ->assertForbidden();

        $this->actingAs($env['secretaria'])
            ->get('/schoolclasses/'.$env['class']->id.'/electedTutors')
            ->assertOk();
    }

    public function test_elected_tutors_missing_class_returns_not_found(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['secretaria'])
            ->get('/schoolclasses/999999/electedTutors')
            ->assertNotFound();
    }
}
