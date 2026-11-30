<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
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

    public function test_ctn_021_impersonacao_e_recusada_em_producao(): void
    {
        $env = $this->seedEnvironment();
        $originalEnv = $this->app['env'];

        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);

        try {
            $this->actingAs($env['admin'])->post('/loginas', [
                'codpes' => $env['aluno']->codpes,
                'reason' => 'Tentativa em produção',
                'expires_at' => now()->addMinutes(10)->toDateTimeString(),
            ])->assertForbidden();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $denied = AuditLog::query()
            ->where('action', AuditLogger::IMPERSONATION_DENIED)
            ->latest('id')
            ->first();

        $this->assertNotNull($denied);
        $this->assertSame('production_disabled', $denied->after['reason']);
    }

    public function test_ctn_022_impersonacao_excepcional_registra_inicio_e_fim(): void
    {
        $env = $this->seedEnvironment();
        $admin = $env['admin'];
        $target = $env['aluno'];

        $this->createSenhaunicaHierarchy();

        $admin->givePermissionTo(Permission::findByName('admin', 'senhaunica'));
        $target->givePermissionTo(Permission::findByName('user', 'senhaunica'));

        $expiresAt = now()->addMinutes(10)->startOfMinute();

        $this->actingAs($admin)->post('/loginas', [
            'codpes' => $target->codpes,
            'reason' => 'Suporte solicitado pelo aluno',
            'expires_at' => $expiresAt->toDateTimeString(),
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($target->fresh());

        $start = AuditLog::query()
            ->where('action', AuditLogger::IMPERSONATION_STARTED)
            ->latest('id')
            ->first();

        $this->assertNotNull($start);
        $this->assertSame($admin->id, $start->actor_id);
        $this->assertSame((string) $admin->codpes, (string) $start->actor_codpes);
        $this->assertSame((string) $target->codpes, $start->after['target_codpes']);
        $this->assertSame((string) $target->id, (string) $start->after['target_id']);
        $this->assertSame('Suporte solicitado pelo aluno', $start->after['reason']);
        $this->assertTrue(Carbon::parse($start->after['expires_at'])->equalTo($expiresAt));

        $this->get('/undologinas')->assertRedirect('/');

        $this->assertAuthenticatedAs($admin->fresh());

        $end = AuditLog::query()
            ->where('action', AuditLogger::IMPERSONATION_ENDED)
            ->latest('id')
            ->first();

        $this->assertNotNull($end);
        $this->assertSame($admin->id, $end->actor_id);
        $this->assertSame((string) $target->codpes, $end->after['target_codpes']);
        $this->assertSame('Suporte solicitado pelo aluno', $end->after['reason']);
        $this->assertTrue(Carbon::parse($end->after['expires_at'])->equalTo($expiresAt));
        $this->assertNotNull($end->after['ended_at']);
    }

    public function test_ctn_022_impersonacao_de_administrador_e_recusada(): void
    {
        $env = $this->seedEnvironment();
        $otherAdmin = $this->admin();

        $this->createSenhaunicaHierarchy();
        $env['admin']->givePermissionTo(Permission::findByName('admin', 'senhaunica'));

        $this->actingAs($env['admin'])->post('/loginas', [
            'codpes' => $otherAdmin->codpes,
            'reason' => 'Tentativa de alvo administrador',
            'expires_at' => now()->addMinutes(10)->toDateTimeString(),
        ])->assertForbidden();

        $denied = AuditLog::query()
            ->where('action', AuditLogger::IMPERSONATION_DENIED)
            ->latest('id')
            ->first();

        $this->assertNotNull($denied);
        $this->assertSame('administrator_target', $denied->after['reason']);
    }

    public function test_leitura_da_auditoria_e_restrita_e_registrada(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])->get('/audit')->assertForbidden();

        $this->actingAs($env['admin'])->get('/audit')->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::AUDIT_VIEWED,
            'actor_id' => $env['admin']->id,
        ]);

        $this->actingAs($env['secretaria'])->get('/audit')->assertOk();
    }

    private function createSenhaunicaHierarchy(): void
    {
        foreach (User::$permissoesHierarquia as $permission) {
            Permission::findOrCreate($permission, 'senhaunica');
        }
    }
}
