<?php

namespace Tests\Feature\Security;

use App\Models\SelfEvaluation;
use App\Support\PublicLink;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Scenario\ScenarioTestCase;

class PublicLinkSecurityTest extends ScenarioTestCase
{
    protected function fixture(): array
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        return ['env' => $env, 'selection' => $selection];
    }

    private function payload($selection): array
    {
        return [
            'selection_id' => $selection->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'workload' => 1,
        ];
    }

    public function test_link_expirado_e_recusado(): void
    {
        $fixture = $this->fixture();

        $url = URL::temporarySignedRoute('selfevaluations.create', now()->subMinute(), [
            'selectionID' => $fixture['selection']->id,
        ]);

        $this->get($url)->assertForbidden();
    }

    public function test_janela_de_avaliacao_fechada_bloqueia_store(): void
    {
        $fixture = $this->fixture();
        $fixture['env']['term']->update([
            'start_date_evaluations' => now()->subDays(30)->format('d/m/Y'),
            'end_date_evaluations' => now()->subDays(20)->format('d/m/Y'),
        ]);

        $this->from('/')
            ->post(PublicLink::selfEvaluationStore($fixture['selection']), $this->payload($fixture['selection']))
            ->assertRedirect('/');

        $this->assertSessionHasWarningContaining('encerrado');
        $this->assertSame(0, SelfEvaluation::count());
    }

    public function test_monitoria_inelegivel_bloqueia_store(): void
    {
        $fixture = $this->fixture();
        $fixture['selection']->update(['sitatl' => 'Concluido']);

        $this->from('/')
            ->post(PublicLink::selfEvaluationStore($fixture['selection']), $this->payload($fixture['selection']))
            ->assertRedirect('/');

        $this->assertSessionHasWarningContaining('status');
        $this->assertSame(0, SelfEvaluation::count());
    }

    public function test_store_publico_sem_assinatura_e_recusado(): void
    {
        $fixture = $this->fixture();

        $this->post('/selfevaluations', $this->payload($fixture['selection']))->assertForbidden();
    }

    public function test_uso_unico_bloqueia_segunda_submissao_publica(): void
    {
        $fixture = $this->fixture();
        $url = PublicLink::selfEvaluationStore($fixture['selection']);

        $this->post($url, $this->payload($fixture['selection']))->assertRedirect('/');
        $this->post($url, $this->payload($fixture['selection']))->assertRedirect('/');

        $this->assertSame(1, SelfEvaluation::count());
        $this->assertSessionHasWarningContaining('já foi enviada');
    }

    public function test_throttle_publico_retorna_429(): void
    {
        $fixture = $this->fixture();
        $url = PublicLink::selfEvaluationCreate($fixture['selection']);

        for ($i = 0; $i < 10; $i++) {
            $this->get($url)->assertOk();
        }

        $this->get($url)->assertStatus(429);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openRedirectProvider')]
    public function test_login_rejeita_open_redirect(string $redirect, bool $allowed): void
    {
        $this->get('/login?redirect='.rawurlencode($redirect));

        $this->assertSame(
            [$allowed ? $redirect : '/'],
            session('senhaunica-socialite.redirect')
        );
    }

    public static function openRedirectProvider(): array
    {
        return [
            'caminho interno' => ['/users', true],
            'url absoluta' => ['https://evil.example', false],
            'scheme relative' => ['//evil.example', false],
            'percent encoded' => ['/%2F%2Fevil.example', false],
            'javascript' => ['javascript:alert(1)', false],
            'barra invertida' => ['/\\evil.example', false],
        ];
    }
}
