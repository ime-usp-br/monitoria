<?php

namespace Tests\Feature\Security;

use App\Models\SchoolTerm;
use App\Services\Reports\ReportGraphService;
use Tests\Feature\Scenario\ScenarioTestCase;

class ReportGenerationTest extends ScenarioTestCase
{
    public function test_falha_do_python_interrompe_a_geracao_do_relatorio(): void
    {
        $env = $this->seedEnvironment();

        config(['monitoria.report.python_cmd' => '/bin/false']);

        $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertStatus(500);
    }

    public function test_falha_na_geracao_externa_usa_o_mesmo_envelope_do_sucesso(): void
    {
        $env = $this->seedEnvironment();

        config([
            'services.external_report.token' => 'token-primario-com-pelo-menos-32-bytes-abcdef',
            'monitoria.report.external_version' => 'v1',
        ]);

        $this->app->instance(ReportGraphService::class, new class extends ReportGraphService {
            public function generate(SchoolTerm $term): void
            {
                throw new \RuntimeException('falha controlada de geração');
            }
        });

        $response = $this->withHeader(
            'Authorization',
            'Bearer token-primario-com-pelo-menos-32-bytes-abcdef'
        )->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1');

        $response->assertStatus(500);
        $response->assertJson([
            'contract_version' => 'v1',
            'status' => false,
            'message' => 'Não foi possível gerar o relatório externo.',
            'data' => null,
            'error' => [
                'code' => 'report_generation_failed',
                'message' => 'Não foi possível gerar o relatório externo.',
            ],
        ]);

        $payload = $response->json();

        $this->assertSame(
            ['contract_version', 'status', 'message', 'data', 'error'],
            array_keys($payload)
        );
    }
}
