<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_rotas_protegidas_redirecionam_anonimo_para_login(): void
    {
        foreach (['/users', '/schoolclasses', '/tutors', '/reports', '/certificates'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_home_e_publica(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_endpoint_json_protegido_retorna_401(): void
    {
        $this->getJson('/students?codpes=123')->assertStatus(401);
        $this->getJson('/instructors?codpes=123')->assertStatus(401);
    }

    public function test_ctn_021_impersonacao_e_recusada_em_producao(): void
    {
        $user = $this->createPlainUser();
        $originalEnv = $this->app['env'];

        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);

        try {
            $this->actingAs($user)->post('/loginas', [
                'codpes' => 123456,
                'reason' => 'Suporte em produção',
                'expires_at' => now()->addMinutes(10)->toDateTimeString(),
            ])->assertForbidden();

            $this->actingAs($user)->get('/undologinas')->assertForbidden();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::IMPERSONATION_DENIED,
        ]);
    }

    public function test_view_auxiliar_de_loginas_e_recusada_quando_desabilitada(): void
    {
        $user = $this->createPlainUser();

        config(['senhaunica.disableLoginas' => true]);

        try {
            $this->actingAs($user)->get('/users/loginas')->assertNotFound();
        } finally {
            config(['senhaunica.disableLoginas' => false]);
        }
    }

    private function createPlainUser(): User
    {
        return User::withoutAutomaticRoleSync(fn () => User::factory()->create([
            'codpes' => (string) mt_rand(1000000, 9999999),
        ]));
    }
}
