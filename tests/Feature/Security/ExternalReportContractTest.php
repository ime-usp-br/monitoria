<?php

namespace Tests\Feature\Security;

use App\Models\SchoolTerm;
use App\Services\Reports\ReportData;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfRenderer;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Scenario\ScenarioTestCase;

class ExternalReportContractTest extends ScenarioTestCase
{
    private const TOKEN = 'token-primario-com-pelo-menos-32-bytes-abcdef';
    private const NEXT_TOKEN = 'token-de-rotacao-com-pelo-menos-32-bytes-abcdef';

    private function bindFakeReportPipeline(): void
    {
        $this->app->instance(ReportGraphService::class, new class extends ReportGraphService {
            public function generate(SchoolTerm $term): void
            {
            }
        });

        $this->app->instance(ReportPdfRenderer::class, new class extends ReportPdfRenderer {
            public function render(string $view, ReportData $data): string
            {
                return '%PDF-1.4 contrato '.$view;
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function configureTokens(): array
    {
        $this->app['config']->set('services.external_report.token', self::TOKEN);
        $this->app['config']->set('services.external_report.next_token', self::NEXT_TOKEN);

        return $this->seedEnvironment();
    }

    public function test_contrato_versionado_usa_o_mesmo_envelope_no_sucesso_e_no_erro(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        $success = $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1');

        $success->assertOk();
        $success->assertJson([
            'contract_version' => 'v1',
            'status' => true,
            'message' => 'Relatório gerado com sucesso.',
            'error' => null,
        ]);

        $successJson = $success->json();
        $this->assertIsString($successJson['data']['report']);
        $this->assertSame((int) $env['term']->getKey(), $successJson['data']['school_term_id']);

        $error = $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/v1/reports/external?periodo=1');

        $error->assertStatus(422);
        $error->assertJson([
            'contract_version' => 'v1',
            'status' => false,
            'message' => 'Não foi encontrado o ano.',
            'data' => null,
            'error' => [
                'code' => 'missing_year',
                'message' => 'Não foi encontrado o ano.',
            ],
        ]);

        $this->assertSame(array_keys($successJson), array_keys($error->json()));
    }

    public function test_producao_exige_bearer_e_recusa_token_em_query(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        $this->app['env'] = 'production';

        $query = $this->get('/v1/reports/external?token='.self::TOKEN.'&ano='.$env['term']->year.'&periodo=1');

        $query->assertStatus(401);
        $query->assertJson([
            'contract_version' => 'v1',
            'status' => false,
            'message' => 'Autenticação via Authorization: Bearer é obrigatória.',
            'data' => null,
            'error' => [
                'code' => 'bearer_required',
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertJson(['status' => true]);
    }

    public function test_dupla_credencial_aceita_a_credencial_de_rotacao(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        $this->withHeader('Authorization', 'Bearer '.self::NEXT_TOKEN)
            ->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->flushHeaders();

        $this->get('/v1/reports/external?token=invalido&ano='.$env['term']->year.'&periodo=1')
            ->assertStatus(401)
            ->assertJson(['status' => false, 'error' => ['code' => 'invalid_token']]);
    }

    public function test_janela_de_depreciacao_em_producao_emite_sunset_ao_aceitar_query(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        $sunset = 'Tue, 31 Mar 2027 23:59:59 GMT';

        $this->app['env'] = 'production';
        $this->app['config']->set('monitoria.report.external_allow_query_token', true);
        $this->app['config']->set('monitoria.report.external_sunset', $sunset);

        $this->get('/v1/reports/external?token='.self::TOKEN.'&ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertHeader('Sunset', $sunset)
            ->assertHeader('Deprecation', 'true')
            ->assertJson(['status' => true]);
    }

    public function test_rota_legada_e_depreciada_e_emite_sunset(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        $sunset = 'Tue, 31 Mar 2027 23:59:59 GMT';
        $this->app['config']->set('monitoria.report.external_sunset', $sunset);

        $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/reports/external?ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertHeader('Sunset', $sunset)
            ->assertHeader('Deprecation', 'true')
            ->assertJson(['status' => true, 'contract_version' => 'v1']);
    }

    public function test_uso_por_credencial_e_registrado_para_medir_a_transicao(): void
    {
        $env = $this->configureTokens();
        $this->bindFakeReportPipeline();

        Log::spy();

        $this->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->get('/v1/reports/external?ano='.$env['term']->year.'&periodo=1')
            ->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context) => $message === 'external_report.credential_used'
                && ($context['credential'] ?? null) === 'bearer'
                && ($context['slot'] ?? null) === 'primary'
                && ($context['accepted'] ?? null) === true);

        $this->flushHeaders();

        $this->get('/v1/reports/external?token='.self::NEXT_TOKEN.'&ano='.$env['term']->year.'&periodo=1')
            ->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context) => $message === 'external_report.credential_used'
                && ($context['credential'] ?? null) === 'query'
                && ($context['slot'] ?? null) === 'next'
                && ($context['accepted'] ?? null) === true);
    }

    public function test_especificacao_openapi_documenta_versao_seguranca_e_envelope(): void
    {
        $path = base_path('docs/openapi/report-external.yaml');

        $this->assertFileExists($path);

        $spec = (string) file_get_contents($path);

        $this->assertStringContainsString('/v1/reports/external', $spec);
        $this->assertStringContainsString('bearerAuth', $spec);
        $this->assertStringContainsString('ExternalReportEnvelope', $spec);
        $this->assertStringContainsString('Sunset', $spec);
        $this->assertStringContainsString('contract_version', $spec);
    }
}
