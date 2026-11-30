<?php

namespace Tests\Feature\Security;

use App\Mail\NotifyTechnicalAlert;
use App\Mail\Outbox\MailOutboxPayload;
use App\Models\MailOutbox;
use App\Logging\JsonFormatter;
use App\Services\HealthCheckService;
use App\Services\TechnicalAlertService;
use App\Support\SentryScrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Monolog\Level;
use Monolog\LogRecord;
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

    public function test_canais_principais_emitem_json_estruturado(): void
    {
        foreach (['single', 'daily', 'alerts', 'stderr'] as $channel) {
            $this->assertSame(
                JsonFormatter::class,
                config("logging.channels.{$channel}.formatter"),
                "O canal {$channel} deve emitir JSON."
            );
        }
    }

    public function test_logs_json_removem_pii_e_preservam_correlation_id(): void
    {
        $line = (new JsonFormatter())->format(new LogRecord(
            now()->toDateTimeImmutable(),
            'test',
            Level::Info,
            'Falha ao enviar para joao@example.com',
            [
                'recipient' => 'maria@example.com',
                'cpf' => '123.456.789-00',
                'codpes' => '1234567',
                'correlation_id' => 'trace-abc12345',
                'nested' => ['email' => 'nested@example.com', 'mensagem' => 'contato joao@example.com'],
                'exception' => new RuntimeException('falha para erro@example.com'),
            ],
        ));

        $decoded = json_decode(trim($line), true);

        $this->assertSame('trace-abc12345', $decoded['context']['correlation_id']);
        $this->assertSame('[redacted]', $decoded['context']['recipient']);
        $this->assertSame('[redacted]', $decoded['context']['cpf']);
        $this->assertSame('[redacted]', $decoded['context']['codpes']);
        $this->assertSame('[redacted]', $decoded['context']['nested']['email']);
        $this->assertStringNotContainsString('maria@example.com', $line);
        $this->assertStringNotContainsString('joao@example.com', $line);
        $this->assertStringNotContainsString('123.456.789-00', $line);
        $this->assertStringNotContainsString('nested@example.com', $line);
        $this->assertStringNotContainsString('erro@example.com', $line);
    }

    public function test_middleware_registra_latencia_e_correlation_id_em_log_estruturado(): void
    {
        Log::spy();

        $this->withHeader('X-Request-Id', 'trace-log-01')
            ->get('/up')
            ->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context): bool => $message === 'http_request'
                && isset($context['duration_ms'])
                && ($context['status'] ?? null) === 200)
            ->once();
    }

    public function test_health_expoe_golden_signals_de_latencia_erro_e_saturacao(): void
    {
        $names = array_column(app(HealthCheckService::class)->run(), 'name');

        $this->assertContains('latência', $names);
        $this->assertContains('fila', $names);
        $this->assertContains('failed_jobs', $names);
        $this->assertContains('outbox', $names);
    }

    public function test_erro_500_envia_alerta_tecnico_sem_payload(): void
    {
        config([
            'monitoria.alerts.email' => 'tech@example.com',
            'monitoria.alerts.dedupe_minutes' => 15,
        ]);
        Route::get('/__alerta-500', function () {
            throw new RuntimeException('falha de teste');
        });

        $this->get('/__alerta-500')->assertStatus(500);

        $outbox = MailOutbox::where('mailable', NotifyTechnicalAlert::class)
            ->where('recipient', 'tech@example.com')
            ->firstOrFail();

        $mail = MailOutboxPayload::fromStored(
            $outbox->payload,
            $outbox->payload_version,
            $outbox->mailable
        )->restoreMailable();

        $this->assertInstanceOf(NotifyTechnicalAlert::class, $mail);
        $this->assertSame('Erro 500 na aplicação', $mail->title);
        $this->assertStringContainsString('RuntimeException', (string) ($mail->details['exception'] ?? ''));
        $this->assertArrayNotHasKey('payload', $mail->details);
        $this->assertArrayNotHasKey('cookies', $mail->details);
    }

    public function test_job_falho_gera_alerta_deduplicado(): void
    {
        config(['monitoria.alerts.email' => 'tech@example.com']);

        $alerts = app(TechnicalAlertService::class);
        $alerts->reportFailedJob('App\\Jobs\\ExemploJob', 'database', 'default', new RuntimeException('falha'));
        $alerts->reportFailedJob('App\\Jobs\\ExemploJob', 'database', 'default', new RuntimeException('falha'));

        $this->assertSame(1, MailOutbox::where('mailable', NotifyTechnicalAlert::class)->count());
    }

    public function test_producao_nunca_usa_log_level_debug(): void
    {
        $keys = ['APP_ENV', 'LOG_LEVEL'];
        $original = [];

        foreach ($keys as $key) {
            $original[$key] = [
                'getenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
            ];
        }

        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        $_ENV['LOG_LEVEL'] = $_SERVER['LOG_LEVEL'] = 'debug';
        putenv('APP_ENV=production');
        putenv('LOG_LEVEL=debug');

        try {
            $config = require base_path('config/logging.php');
        } finally {
            foreach ($keys as $key) {
                $state = $original[$key];

                if ($state['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['getenv']);
                }

                if ($state['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $state['env'];
                }

                if ($state['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $state['server'];
                }
            }
        }

        foreach (['single', 'daily', 'stderr', 'papertrail', 'syslog', 'errorlog'] as $channel) {
            $this->assertSame(
                'warning',
                $config['channels'][$channel]['level'],
                "O canal {$channel} não pode operar em debug em produção."
            );
        }

        $this->assertNotSame('debug', $config['channels']['slack']['level']);
    }

    public function test_alerta_tecnico_sanitiza_credenciais_e_quebras_de_linha(): void
    {
        config(['monitoria.alerts.email' => 'tech@example.com']);

        app(TechnicalAlertService::class)->notify(
            'Falha de teste',
            [
                'message' => "Falhou em https://usuario:senha@smtp.example.test/erro?token=segredo\nSegunda linha",
            ],
            'sanitize-alert-test'
        );

        $outbox = MailOutbox::where('mailable', NotifyTechnicalAlert::class)
            ->where('recipient', 'tech@example.com')
            ->latest('id')
            ->firstOrFail();

        $mail = MailOutboxPayload::fromStored(
            $outbox->payload,
            $outbox->payload_version,
            $outbox->mailable
        )->restoreMailable();

        $message = (string) $mail->details['message'];

        $this->assertStringNotContainsString('token=segredo', $message);
        $this->assertStringNotContainsString('usuario:senha@', $message);
        $this->assertStringNotContainsString("\n", $message);
        $this->assertStringContainsString('https://smtp.example.test/erro', $message);
    }
}
