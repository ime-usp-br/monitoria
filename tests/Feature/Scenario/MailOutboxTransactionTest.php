<?php

namespace Tests\Feature\Scenario;

use App\Jobs\SendMailOutboxMessage;
use App\Mail\NotifySelectStudent;
use App\Models\MailOutbox;
use App\Models\MailTemplate;
use App\Services\MailOutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * CTN-038 — outbox atômica e idempotente (DOS-016 / INV-006 / DTC-005).
 */
class MailOutboxTransactionTest extends ScenarioTestCase
{
    private function template(): MailTemplate
    {
        return MailTemplate::create([
            'name' => 'Template Outbox '.mt_rand(1000, 9999),
            'description' => 'Teste transacional',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Manual',
            'sending_date' => null,
            'sending_hour' => null,
            'active' => true,
            'subject' => 'Assunto {{ $student->nompes ?? "aluno" }}',
            'body' => '<p>Corpo {{ $student->nompes ?? "aluno" }}</p>',
        ]);
    }

    private function mailable(array $env, MailTemplate $template): NotifySelectStudent
    {
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        return new NotifySelectStudent($selection->student, $selection->schoolclass, $template);
    }

    public function test_rollback_apos_gravacao_nao_produz_envio_nem_linha_orfa(): void
    {
        $env = $this->seedEnvironment();
        $template = $this->template();
        Mail::fake();

        $failed = false;

        try {
            DB::transaction(function () use ($env, $template) {
                app(MailOutboxService::class)->queue(
                    $this->mailable($env, $template),
                    'rollback@ime.usp.br',
                    null,
                    'ctn-038-rollback'
                );

                // A linha existe dentro da transação; o dispatch foi agendado
                // para o pós-commit.
                $this->assertDatabaseHas('mail_outbox', [
                    'idempotency_key' => 'ctn-038-rollback',
                    'status' => MailOutbox::STATUS_QUEUED,
                ]);

                throw new RuntimeException('falha antes do commit');
            });
        } catch (RuntimeException $exception) {
            $failed = $exception->getMessage() === 'falha antes do commit';
        }

        $this->assertTrue($failed);
        $this->assertDatabaseMissing('mail_outbox', ['idempotency_key' => 'ctn-038-rollback']);
        $this->assertSame(0, MailOutbox::count());
        Mail::assertNothingQueued();
    }

    public function test_mesma_idempotency_key_grava_uma_linha_e_envia_uma_vez(): void
    {
        $env = $this->seedEnvironment();
        $template = $this->template();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $mailable = new NotifySelectStudent($selection->student, $selection->schoolclass, $template);

        Mail::fake();
        Queue::fake();

        $service = app(MailOutboxService::class);

        $first = $service->queue($mailable, 'unico@ime.usp.br', null, 'ctn-038-same-key');
        $second = $service->queue($mailable, 'unico@ime.usp.br', null, 'ctn-038-same-key');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, MailOutbox::count());
        $this->assertSame(MailOutbox::STATUS_QUEUED, $first->fresh()->status);
        $this->assertSame(1, $first->fresh()->payload_version);
        Queue::assertPushed(SendMailOutboxMessage::class, 1);

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifySelectStudent::class, 1);
        $this->assertSame(MailOutbox::STATUS_SENDING, $first->fresh()->status);
        $this->assertSame(1, $first->fresh()->attempts);
    }

    public function test_dois_workers_reclamam_a_mesma_linha_e_apenas_um_envia(): void
    {
        $env = $this->seedEnvironment();
        $template = $this->template();
        Mail::fake();
        Queue::fake();

        $outbox = app(MailOutboxService::class)->queue(
            $this->mailable($env, $template),
            'worker@ime.usp.br',
            null,
            'ctn-038-worker'
        );

        $workerA = new SendMailOutboxMessage((int) $outbox->id);
        $workerB = new SendMailOutboxMessage((int) $outbox->id);

        $workerA->handle(app(MailOutboxService::class));
        $workerB->handle(app(MailOutboxService::class));

        Mail::assertQueued(NotifySelectStudent::class, 1);

        $outbox->refresh();
        $this->assertSame(MailOutbox::STATUS_SENDING, $outbox->status);
        $this->assertSame(1, $outbox->attempts);
    }

    public function test_varredura_reenfileira_linha_queued_sem_job(): void
    {
        $env = $this->seedEnvironment();
        $template = $this->template();
        Mail::fake();
        Queue::fake();

        $outbox = app(MailOutboxService::class)->queue(
            $this->mailable($env, $template),
            'orfao@ime.usp.br',
            null,
            'ctn-038-orphan'
        );

        DB::table('mail_outbox')->where('id', $outbox->id)->update([
            'updated_at' => now()->subMinutes(10),
        ]);

        $this->assertSame(1, app(MailOutboxService::class)->sweepOrphaned(120));
        $this->assertSame(1, MailOutbox::where('status', MailOutbox::STATUS_QUEUED)->count());
        Queue::assertPushed(SendMailOutboxMessage::class, 2);
    }

    public function test_varredura_recupera_worker_morto_em_sending_sem_duplicar_envio(): void
    {
        $env = $this->seedEnvironment();
        $template = $this->template();
        Mail::fake();
        Queue::fake();

        $outbox = app(MailOutboxService::class)->queue(
            $this->mailable($env, $template),
            'morto@ime.usp.br',
            null,
            'ctn-038-stale-sending'
        );

        // Simula worker morto entre o claim (queued -> sending) e o envio: a
        // linha fica presa em `sending` e o evento de falha nunca dispara.
        DB::table('mail_outbox')->where('id', $outbox->id)->update([
            'status' => MailOutbox::STATUS_SENDING,
            'attempts' => 1,
            'updated_at' => now()->subMinutes(15),
        ]);

        $this->assertSame(1, app(MailOutboxService::class)->sweepOrphaned(120, 600));
        $this->assertSame(MailOutbox::STATUS_QUEUED, $outbox->fresh()->status);
        Queue::assertPushed(SendMailOutboxMessage::class, 2);

        $this->runQueuedOutboxJobs();

        Mail::assertQueued(NotifySelectStudent::class, 1);
        $this->assertSame(MailOutbox::STATUS_SENDING, $outbox->fresh()->status);

        // Worker duplicado não reclama a linha já reclamada: sem segundo envio.
        (new SendMailOutboxMessage((int) $outbox->id))->handle(app(MailOutboxService::class));
        Mail::assertQueued(NotifySelectStudent::class, 1);
        // Um único claim após a recuperação (1 do worker morto + 1 do vivo).
        $this->assertSame(2, $outbox->fresh()->attempts);
    }

    public function test_envio_direto_fora_da_outbox_nao_existe(): void
    {
        $violations = [];

        foreach (File::allFiles(app_path()) as $file) {
            $path = $file->getRealPath();
            $contents = file_get_contents($path);

            if (! preg_match_all('/Mail::to\([^\n]*\)->queue\(/', (string) $contents)) {
                continue;
            }

            if (! str_ends_with($path, 'app/Jobs/SendMailOutboxMessage.php')) {
                $violations[] = $path;
            }
        }

        $this->assertSame([], $violations, 'Envio direto fora do worker da outbox: '.implode(', ', $violations));
    }
}
