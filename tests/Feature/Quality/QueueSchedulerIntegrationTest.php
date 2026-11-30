<?php

namespace Tests\Feature\Quality;

use App\Enums\SchoolTermStatus;
use App\Jobs\GenerateReportPdf;
use App\Jobs\ProcessGetSchoolClassesFromReplicado;
use App\Jobs\SendMailOutboxMessage;
use App\Mail\NotifySelectStudent;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Models\ReportGeneration;
use App\Services\MailOutboxService;
use App\Services\Reports\ReportData;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfRenderer;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Feature\Scenario\ScenarioTestCase;
use Tests\Support\QueueProbeJob;

class QueueSchedulerIntegrationTest extends ScenarioTestCase
{
    public function test_fila_database_executa_job_real_com_queue_work_once(): void
    {
        config(['queue.default' => 'database']);
        QueueProbeJob::$executions = 0;

        QueueProbeJob::dispatch();

        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])
            ->assertExitCode(0);

        $this->assertSame(1, QueueProbeJob::$executions);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /**
     * DTC-013 / P0 — a fila `database` não é `sync`: um job real de importação
     * disparado pela aplicação só é executado quando um worker dedicado
     * consome a fila `import` (mesma invocação do entrypoint de produção).
     */
    public function test_p0_fila_database_executa_importacao_real_com_worker_dedicado(): void
    {
        config(['queue.default' => 'database']);
        $term = $this->createOpenTerm();

        $this->assertSame(0, \App\Models\SchoolClass::where('school_term_id', $term->id)->count());

        ProcessGetSchoolClassesFromReplicado::dispatch($term);

        $this->assertDatabaseHas('jobs', ['queue' => 'import']);

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1, '--queue' => 'import'])
            ->assertExitCode(0);

        $this->assertGreaterThan(0, \App\Models\SchoolClass::where('school_term_id', $term->id)->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_fila_database_executa_geracao_assincrona_de_relatorio(): void
    {
        config(['queue.default' => 'database']);

        $this->app->instance(ReportGraphService::class, new class extends ReportGraphService {
            public function generate(\App\Models\SchoolTerm $term): void
            {
            }
        });

        $this->app->instance(ReportPdfRenderer::class, new class extends ReportPdfRenderer {
            public function render(string $view, ReportData $data): string
            {
                return '%PDF-1.4 relatorio-queue';
            }
        });

        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk()
            ->assertJson(['state' => ReportGeneration::STATUS_GENERATING]);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'reports']);
        $this->assertDatabaseHas('report_generations', [
            'id' => $response->json('generation'),
            'status' => ReportGeneration::STATUS_GENERATING,
        ]);

        // Invocação idêntica ao worker dedicado de documentos
        // (docker/entrypoint.sh): consome a fila `reports`.
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1, '--queue' => 'reports'])
            ->assertExitCode(0);

        $generation = ReportGeneration::findOrFail($response->json('generation'));

        $this->assertSame(ReportGeneration::STATUS_READY, $generation->status);
        $this->assertTrue(File::exists($generation->absolutePath()));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_fila_database_executa_geracao_assincrona_de_atestado(): void
    {
        config(['queue.default' => 'database']);

        $laratex = Mockery::mock('overload:Ismaelw\LaraTeX\LaraTeX');
        $laratex->shouldReceive('with')->andReturnSelf();
        $laratex->shouldReceive('savePdf')->andReturnUsing(function (string $path): bool {
            file_put_contents($path, '%PDF-1.4 atestado-queue');

            return true;
        });

        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id, 'sitatl' => 'Concluido']);
        $this->createFrequency(['selection_id' => $selection->id, 'month' => 6, 'registered' => true]);
        MailTemplate::create([
            'name' => 'Template Atestado Queue',
            'description' => 'desc',
            'mail_class' => 'NotifyCertificateRequest',
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Solicitação',
            'body' => '<p>Corpo</p>',
        ]);

        $response = $this->actingAs($env['secretaria'])
            ->post('/certificates/'.$selection->id.'/generate')
            ->assertOk();

        $this->assertDatabaseHas('jobs', ['queue' => 'reports']);

        // Mesma invocação do worker dedicado de documentos do entrypoint.
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1, '--queue' => 'reports'])
            ->assertExitCode(0);

        $generation = ReportGeneration::findOrFail($response->json('generation'));

        $this->assertSame(ReportGeneration::STATUS_READY, $generation->status);
        $this->assertTrue(File::exists($generation->absolutePath()));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_readiness_falha_quando_fila_indisponivel_e_up_continua_liveness(): void
    {
        $original = config('queue.default');

        config(['queue.default' => 'driver-inexistente']);

        try {
            $this->get('/up')->assertOk();

            $this->get('/ready')
                ->assertStatus(503)
                ->assertJsonPath('ready', false)
                ->assertJsonPath('checks.1.name', 'fila')
                ->assertJsonPath('checks.1.ok', false);

            $this->artisan('monitoria:health --readiness')->assertExitCode(1);
        } finally {
            config(['queue.default' => $original]);
        }
    }

    /**
     * CTN-039 — uma importação longa na fila `import` não consome o worker de
     * e-mail: o worker de `mail` processa a outbox mesmo com a importação
     * pendente.
     */
    public function test_ctn_039_worker_de_email_nao_e_bloqueado_por_importacao_longa(): void
    {
        config(['queue.default' => 'database']);
        Mail::fake();

        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $template = MailTemplate::create([
            'name' => 'Template CTN-039',
            'description' => 'desc',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Assunto',
            'body' => '<p>Corpo</p>',
        ]);

        $outbox = app(MailOutboxService::class)->queue(
            new NotifySelectStudent($selection->student, $selection->schoolclass, $template),
            'ctn039@ime.usp.br',
            null,
            'ctn-039-mail'
        );

        QueueProbeJob::$executions = 0;
        QueueProbeJob::dispatch()->onQueue('import');

        $this->assertDatabaseHas('jobs', ['queue' => 'import']);
        // A própria outbox já foi despachada para a fila `mail` pelo serviço.
        $this->assertDatabaseHas('jobs', ['queue' => 'mail']);

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1, '--queue' => 'mail'])
            ->assertExitCode(0);

        Mail::assertQueued(NotifySelectStudent::class, 1);
        $this->assertSame(0, QueueProbeJob::$executions);
        $this->assertDatabaseHas('jobs', ['queue' => 'import']);
        $this->assertDatabaseMissing('jobs', ['queue' => 'mail']);
        $this->assertSame(MailOutbox::STATUS_SENDING, $outbox->fresh()->status);
    }

    /**
     * CTN-039 — cada job é despachado na fila do seu domínio.
     */
    public function test_ctn_039_jobs_usam_filas_dedicadas(): void
    {
        $term = $this->createOpenTerm();

        $this->assertSame('mail', (new SendMailOutboxMessage(1))->queue);
        $this->assertSame('import', (new ProcessGetSchoolClassesFromReplicado($term))->queue);
        $this->assertSame('reports', (new GenerateReportPdf(1))->queue);

        config(['queue.default' => 'database']);

        ProcessGetSchoolClassesFromReplicado::dispatch($term);
        GenerateReportPdf::dispatch(1);
        SendMailOutboxMessage::dispatch(1);

        $this->assertDatabaseHas('jobs', ['queue' => 'import']);
        $this->assertDatabaseHas('jobs', ['queue' => 'reports']);
        $this->assertDatabaseHas('jobs', ['queue' => 'mail']);
    }

    public function test_schedule_run_executa_fechamento_e_heartbeat_reais(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 15, 12, 0));

        try {
            $term = $this->createOpenTerm([
                'finished_at' => now()->subDay()->format('d/m/Y'),
            ]);

            $this->artisan('schedule:run')->assertExitCode(0);

            $this->assertSame(SchoolTermStatus::Encerrado->value, $term->fresh()->status);
            $this->assertFileExists(storage_path('framework/scheduler.last-run'));

            $this->artisan('monitoria:health --scheduler-only')->assertExitCode(0);
        } finally {
            Carbon::setTestNow();
            Queue::clearResolvedInstances();
        }
    }
}
