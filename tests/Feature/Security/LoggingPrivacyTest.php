<?php

namespace Tests\Feature\Security;

use App\Mail\NotifyTechnicalAlert;
use App\Services\TechnicalAlertService;
use App\Support\SentryScrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\UserDataBag;
use Tests\TestCase;

class LoggingPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_resposta_expoe_x_request_id_gerado(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $header = (string) $response->headers->get('X-Request-Id');

        $this->assertTrue(Str::isUuid($header), "X-Request-Id inesperado: {$header}");
    }

    public function test_aceita_e_reutiliza_correlation_id_sanitizado(): void
    {
        $response = $this->withHeader('X-Request-Id', 'abc12345-ok')->get('/up');

        $this->assertSame('abc12345-ok', $response->headers->get('X-Request-Id'));
    }

    public function test_descarta_correlation_id_invalido(): void
    {
        $response = $this->withHeader('X-Request-Id', '<script>alert(1)</script>')->get('/up');

        $this->assertNotSame('<script>alert(1)</script>', $response->headers->get('X-Request-Id'));
        $this->assertTrue(Str::isUuid((string) $response->headers->get('X-Request-Id')));
    }

    public function test_sentry_nao_envia_pii_nem_sql(): void
    {
        $this->assertFalse(config('sentry.send_default_pii'));
        $this->assertFalse(config('sentry.breadcrumbs.sql_queries'));
        $this->assertFalse(config('sentry.breadcrumbs.sql_bindings'));
        $this->assertFalse(config('sentry.tracing.sql_queries'));

        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://exemplo.test/usuarios',
            'data' => ['cpf' => '123.456.789-00'],
            'cookies' => ['session' => 'segredo'],
            'headers' => ['Authorization' => 'Bearer segredo'],
        ]);
        $event->setUser(new UserDataBag(1234567, 'pessoa@example.com', '10.0.0.1'));
        $event->setExtra(['codpes' => 1234567]);
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'sql', 'select * from users where codpes = ?', ['bindings' => [1234567]]),
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http', 'GET /up'),
        ]);

        $scrubbed = SentryScrubber::beforeSend($event);

        $this->assertNotNull($scrubbed);
        $this->assertSame([], $scrubbed->getRequest());
        $this->assertNull($scrubbed->getUser());
        $this->assertSame([], $scrubbed->getExtra());

        $breadcrumbs = $scrubbed->getBreadcrumbs();
        $this->assertCount(1, $breadcrumbs);
        $this->assertSame('http', $breadcrumbs[0]->getCategory());
    }

    public function test_configuracao_de_logs_usa_rotacao_diaria_e_canal_de_alertas(): void
    {
        $this->assertSame('daily', config('logging.channels.daily.driver'));
        $this->assertGreaterThanOrEqual(30, (int) config('logging.channels.daily.days'));
        $this->assertLessThanOrEqual(90, (int) config('logging.channels.daily.days'));
        $this->assertSame('daily', config('logging.channels.alerts.driver'));
        $this->assertContains('daily', config('logging.channels.stack.channels'));
    }

    public function test_erro_500_envia_alerta_tecnico_sem_payload(): void
    {
        config([
            'monitoria.alerts.email' => 'tech@example.com',
            'monitoria.alerts.dedupe_minutes' => 15,
        ]);
        Mail::fake();

        Route::get('/__alerta-500', function () {
            throw new RuntimeException('falha de teste');
        });

        $this->get('/__alerta-500')->assertStatus(500);

        Mail::assertSent(NotifyTechnicalAlert::class, function (NotifyTechnicalAlert $mail): bool {
            return $mail->title === 'Erro 500 na aplicação'
                && str_contains((string) ($mail->details['exception'] ?? ''), 'RuntimeException')
                && ! array_key_exists('payload', $mail->details)
                && ! array_key_exists('cookies', $mail->details);
        });
    }

    public function test_job_falho_gera_alerta_deduplicado(): void
    {
        config(['monitoria.alerts.email' => 'tech@example.com']);
        Mail::fake();

        $alerts = app(TechnicalAlertService::class);
        $alerts->reportFailedJob('App\\Jobs\\ExemploJob', 'database', 'default', new RuntimeException('falha'));
        $alerts->reportFailedJob('App\\Jobs\\ExemploJob', 'database', 'default', new RuntimeException('falha'));

        Mail::assertSent(NotifyTechnicalAlert::class, 1);
    }
}
