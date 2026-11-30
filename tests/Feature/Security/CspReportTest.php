<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CspReportTest extends TestCase
{
    public function test_endpoint_de_relatorio_csp_aceita_payload_e_registra(): void
    {
        Log::spy();

        $this->postJson('/csp-report', [
            'csp-report' => [
                'document-uri' => 'https://example.test/',
                'violated-directive' => "script-src 'self'",
            ],
        ])->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'csp_report'
                && ($context['report']['violated-directive'] ?? null) === "script-src 'self'");
    }

    public function test_endpoint_de_relatorio_csp_remove_query_string_e_ignora_payload_grande(): void
    {
        Log::spy();

        $this->postJson('/csp-report', [
            'csp-report' => [
                'document-uri' => 'https://example.test/page?token=secret',
                'blocked-uri' => 'https://example.test/app.js?x=1',
                'violated-directive' => "script-src 'self'",
            ],
        ])->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function ($message, $context) {
                return $message === 'csp_report'
                    && ($context['report']['document-uri'] ?? null) === 'https://example.test/page'
                    && ($context['report']['blocked-uri'] ?? null) === 'https://example.test/app.js';
            });
    }

    public function test_endpoint_de_relatorio_csp_remove_userinfo_da_url(): void
    {
        Log::spy();

        $this->postJson('/csp-report', [
            'csp-report' => [
                'document-uri' => 'https://usuario:senha@example.test/page?token=secret',
                'violated-directive' => "script-src 'self'",
            ],
        ])->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'csp_report'
                && ($context['report']['document-uri'] ?? null) === 'https://example.test/page');
    }

    public function test_endpoint_de_relatorio_csp_ignora_payload_grande(): void
    {
        Log::spy();

        $this->call(
            'POST',
            '/csp-report',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/csp-report'],
            str_repeat('x', 16385)
        )->assertNoContent();

        Log::shouldNotHaveReceived('warning');
    }

    public function test_endpoint_de_relatorio_csp_registra_json_invalido_de_forma_observavel(): void
    {
        Log::spy();

        $this->call(
            'POST',
            '/csp-report',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{not-json'
        )->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'csp_report_invalid'
                && ($context['reason'] ?? null) === 'invalid_json');
    }

    public function test_endpoint_de_relatorio_csp_recusa_content_type_desconhecido(): void
    {
        Log::spy();

        $this->call(
            'POST',
            '/csp-report',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            json_encode(['csp-report' => ['document-uri' => 'https://example.test/']])
        )->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'csp_report_invalid'
                && ($context['reason'] ?? null) === 'unsupported_content_type');
    }

    public function test_endpoint_de_relatorio_csp_recusa_schema_sem_campo_reconhecido(): void
    {
        Log::spy();

        $this->postJson('/csp-report', ['foo' => 'bar'])->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'csp_report_invalid'
                && ($context['reason'] ?? null) === 'invalid_schema');
    }

    public function test_endpoint_de_relatorio_csp_aceita_reporting_api(): void
    {
        Log::spy();

        $this->call(
            'POST',
            '/csp-report',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/reports+json'],
            json_encode([[
                'type' => 'csp-violation',
                'body' => [
                    'document-uri' => 'https://example.test/page?token=secret',
                    'violated-directive' => "script-src 'self'",
                ],
            ]])
        )->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'csp_report'
                && ($context['report']['document-uri'] ?? null) === 'https://example.test/page');
    }

    public function test_relatorio_csp_descarta_campos_desconhecidos_e_quebras_de_linha(): void
    {
        Log::spy();

        $this->postJson('/csp-report', [
            'csp-report' => [
                'document-uri' => 'https://example.test/page',
                'violated-directive' => "script-src 'self'\nX-Log-Injected: true",
                'campo-injetado' => 'token=segredo',
            ],
        ])->assertNoContent();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function ($message, $context) {
                $report = $context['report'] ?? [];

                return $message === 'csp_report'
                    && ! array_key_exists('campo-injetado', $report)
                    && ! str_contains((string) ($report['violated-directive'] ?? ''), "\n");
            });
    }

    public function test_cors_usa_somente_app_url(): void
    {
        $origins = config('cors.allowed_origins');

        $this->assertNotContains('*', $origins);
        $this->assertContains(rtrim((string) config('app.url'), '/'), $origins);
    }
}
