<?php

namespace App\Providers;

use App\Support\ProductionConfigValidator;
use App\Support\CorrelationId;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Observers\ReportCacheObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Suporte E2E (E2eSeed/FakeReplicadoDb/FreezeE2eClock) vive fora de
        // app/ e só é registrado em testing com E2E_MODE=true. Em produção o
        // namespace Tests\ não é autoloadável (composer install --no-dev).
        if ($this->app->environment('testing')
            && filter_var(config('monitoria.e2e.mode'), FILTER_VALIDATE_BOOLEAN)) {
            $this->app->register(\Tests\Support\E2e\E2eServiceProvider::class);
        }

        // Garante que o log do uspdev/replicado aponte para um local gravável
        // e SEMPRE absoluto. Em deploy sem Docker o CWD do worker varia
        // (supervisor inicia de /), então um caminho relativo como
        // storage/logs/replicado.log cairia em /storage/... e voltaria a dar
        // "Permission denied". O valor vem de config/monitoria.php para
        // funcionar com config:cache, mas é convertido para absoluto.
        $replicadoLog = config('monitoria.replicado.pathlog');
        if (empty($replicadoLog)) {
            $replicadoLog = storage_path('logs/replicado.log');
        } elseif (!$this->isAbsolutePath($replicadoLog)) {
            $replicadoLog = base_path($replicadoLog);
        }
        if (!is_dir(dirname($replicadoLog))) {
            @mkdir(dirname($replicadoLog), 0775, true);
        }
        if (!file_exists($replicadoLog)) {
            @touch($replicadoLog);
            @chmod($replicadoLog, 0664);
        }
        putenv('REPLICADO_PATHLOG=' . $replicadoLog);
    }

    private function bulkheadKey(Request $request): string
    {
        $actor = $request->user()?->id ?: $request->ip();
        $route = $request->route()?->getName() ?: $request->path();

        return $actor.'|'.$route;
    }

    protected function isAbsolutePath(string $path): bool
    {
        return $path[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Paginator::useBootstrap();

        // Correlação HTTP -> job (DOS-018 / DTC-007): o id criado pelo
        // middleware viaja no payload da fila e é relido por
        // `AttachCorrelationIdToJob`. Sem requisição de origem (scheduler),
        // o job permanece como raiz do próprio trace.
        Queue::createPayloadUsing(function (): array {
            $correlationId = CorrelationId::current();

            return $correlationId === null ? [] : ['correlation_id' => $correlationId];
        });

        $defaultConnection = (string) config('database.default');
        $defaultDatabase = (array) config('database.connections.'.$defaultConnection, []);

        ProductionConfigValidator::assertValid($this->app->isProduction(), [
            'app_env' => config('monitoria.app_env'),
            'app_debug' => (bool) config('app.debug'),
            'app_key' => (string) config('app.key'),
            'certificate_secretaria_email' => (string) config('certificate.secretaria_email'),
            'external_report_token' => (string) config('services.external_report.token'),
            'app_url' => (string) config('app.url'),
            'force_https' => (bool) config('monitoria.force_https'),
            'senhaunica_dev' => config('senhaunica.dev'),
            'senhaunica_debug' => (bool) config('senhaunica.debug'),
            'senhaunica_disable_loginas' => (bool) config('senhaunica.disableLoginas'),
            'trusted_proxies' => (array) config('monitoria.trusted_proxies', []),
            'mail_encryption' => config('mail.mailers.smtp.encryption'),
            'db_driver' => (string) ($defaultDatabase['driver'] ?? ''),
            'db_options' => (array) ($defaultDatabase['options'] ?? []),
            'db_sslmode' => (string) ($defaultDatabase['sslmode'] ?? ''),
        ]);

        // Bulkhead por rota (DOS-006 / DTC-003): cada rota possui seu próprio
        // balde, limitado por usuário/IP. Uma rota lenta não consome o teto
        // das demais nem esgota todos os workers PHP-FPM.
        RateLimiter::for('authenticated', function (Request $request) {
            $limit = app()->environment('testing') || config('monitoria.e2e.disable_rate_limit')
                ? 1000
                : (int) config('monitoria.bulkhead.authenticated_per_minute', 60);

            return Limit::perMinute($limit)->by($this->bulkheadKey($request));
        });

        RateLimiter::for('public-evaluation', function (Request $request) {
            $selection = $request->input('selectionID', $request->input('selection_id', ''));

            $limit = config('monitoria.e2e.disable_rate_limit')
                ? 1000
                : (int) config('monitoria.bulkhead.public_evaluation_per_minute', 10);

            return Limit::perMinute($limit)->by($this->bulkheadKey($request).'|'.$selection);
        });

        RateLimiter::for('public-frequency', function (Request $request) {
            $limit = config('monitoria.e2e.disable_rate_limit')
                ? 1000
                : (int) config('monitoria.bulkhead.public_frequency_per_minute', 20);

            return Limit::perMinute($limit)->by($this->bulkheadKey($request));
        });

        SchoolTerm::observe(ReportCacheObserver::class);
        SchoolClass::observe(ReportCacheObserver::class);
        Selection::observe(ReportCacheObserver::class);
        Course::observe(ReportCacheObserver::class);
        Enrollment::observe(ReportCacheObserver::class);
        Requisition::observe(ReportCacheObserver::class);

        Schema::defaultStringLength(191);

        if (config('monitoria.force_https')) {
            URL::forceScheme('https');
        }
    }
}
