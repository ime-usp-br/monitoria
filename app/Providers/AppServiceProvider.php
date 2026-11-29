<?php

namespace App\Providers;

use App\Support\ProductionConfigValidator;
use App\Models\Course;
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

        ProductionConfigValidator::assertValid($this->app->isProduction(), [
            'app_env' => config('monitoria.app_env'),
            'app_debug' => (bool) config('app.debug'),
            'app_key' => (string) config('app.key'),
            'certificate_secretaria_email' => (string) config('certificate.secretaria_email'),
            'external_report_token' => (string) config('services.external_report.token'),
        ]);

        RateLimiter::for('authenticated', function (Request $request) {
            $maxAttempts = app()->environment('testing') || config('monitoria.e2e.disable_rate_limit') ? 1000 : 60;

            return Limit::perMinute($maxAttempts)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('public-evaluation', function (Request $request) {
            $selection = $request->input('selectionID', $request->input('selection_id', ''));

            $maxAttempts = config('monitoria.e2e.disable_rate_limit') ? 1000 : 10;

            return Limit::perMinute($maxAttempts)->by($request->ip().'|'.$selection);
        });

        RateLimiter::for('public-frequency', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        SchoolTerm::observe(ReportCacheObserver::class);
        SchoolClass::observe(ReportCacheObserver::class);
        Selection::observe(ReportCacheObserver::class);
        Course::observe(ReportCacheObserver::class);

        Schema::defaultStringLength(191);

        if (config('monitoria.force_https')) {
            URL::forceScheme('https');
        }
    }
}
