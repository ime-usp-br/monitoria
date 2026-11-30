<?php

namespace App\Console;

use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Models\Frequency;
use App\Models\MailTemplate;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\ScheduledEmailDispatch;
use App\Models\Selection;
use App\Services\SchoolTermService;
use App\Services\MailOutboxService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use App\Support\PublicLink;

class ScheduledTasks
{
    public const CLOSE_TERMS_LOCK = 'scheduler:close-terms';

    public function register(Schedule $schedule): void
    {
        // Heartbeat dedicado (DEC-20): independente do fechamento de períodos,
        // permite que `monitoria:health --scheduler-only` detecte o scheduler
        // parado em minutos.
        $schedule->call(fn () => $this->touchHeartbeat())
            ->name('monitoria:scheduler-heartbeat')
            ->everyMinute()
            ->withoutOverlapping(5);

        // O dead-man's switch NÃO é agendado aqui (DTC-007): se o scheduler
        // estiver parado, um alerta dentro dele também estaria. O serviço
        // `watchdog` do compose (cron/systemd no host) executa os alertas
        // fora deste processo.

        // Retenção e expurgo de dados pessoais (DOS-012 / RGN-013 / ETP-021).
        // Diário e idempotente; roda no mesmo lock de servidor do scheduler.
        $schedule->command('monitoria:purge-personal-data')
            ->name('monitoria:purge-personal-data')
            ->dailyAt('03:30')
            ->withoutOverlapping(120)
            ->onOneServer();

        // Poda operacional e lifecycle (DOS-022 / DTC-011): filas de
        // monitoramento, outbox terminal, failed_jobs, PDFs regeneráveis,
        // gráficos e rotação do replicado.log. Roda depois do expurgo legal
        // de PII para não competir com ele.
        $schedule->command('monitoria:prune-operational-data')
            ->name('monitoria:prune-operational-data')
            ->dailyAt('04:00')
            ->withoutOverlapping(120)
            ->onOneServer();

        $schedule->call(fn () => $this->runScheduledEmails())
            ->name('monitoria:scheduled-emails')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();

        // Varredura da outbox: linha `queued` cujo job se perdeu (processo
        // morto entre o commit e o dispatch) é reenfileirada, e linha `sending`
        // estagnada (processo morto durante o envio) é reaberta para `queued`.
        // O claim atômico do job evita envio duplicado mesmo se a linha receber
        // dois jobs.
        $schedule->call(fn () => $this->sweepMailOutbox())
            ->name('monitoria:mail-outbox-sweep')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();

        $schedule->call(fn () => $this->closeFinishedTerms())
            ->name('monitoria:close-finished-terms')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
    }

    public function runScheduledEmails(): void
    {
        $emails = MailTemplate::where('active', true)
            ->where('sending_frequency', '!=', 'Manual')
            ->whereIn('mail_class', array_keys(MailTemplate::MAIL_CLASSES))
            ->whereIn('sending_frequency', MailTemplate::sendingFrequencies())
            ->get();
        $from = now()->copy()->subMinutes($this->catchUpWindowMinutes());
        $to = now()->copy();

        foreach ($emails as $email) {
            $handled = [];

            // Retomada durável (FIS-002/DTC-007): o estado de pendência vive
            // no banco, não no cache, então sobrevive a restart do container.
            // Um disparo truncado é continuado mesmo que a ocorrência já não
            // esteja dentro da condição exata de data/hora.
            $pending = ScheduledEmailDispatch::where('mail_template_id', $email->getKey())
                ->where('status', ScheduledEmailDispatch::STATUS_PENDING)
                ->orderBy('scheduled_for')
                ->get();

            foreach ($pending as $dispatch) {
                $handled[$dispatch->period_key] = true;
                $this->dispatchScheduled($email, $dispatch->period_key, $dispatch->scheduled_for);
            }

            // Catch-up idempotente: qualquer ocorrência devida dentro da
            // janela de recuperação que ainda não foi concluída é disparada.
            // Se o scheduler ficou parado no minuto exato, a execução seguinte
            // recupera o e-mail sem duplicar (a conclusão é persistida).
            foreach ($this->dueOccurrences($email, $from, $to) as $occurrence) {
                $periodKey = $occurrence['period_key'];

                if (isset($handled[$periodKey])) {
                    continue;
                }

                $completed = ScheduledEmailDispatch::where('mail_template_id', $email->getKey())
                    ->where('period_key', $periodKey)
                    ->where('status', ScheduledEmailDispatch::STATUS_COMPLETED)
                    ->exists();

                if ($completed) {
                    continue;
                }

                $this->dispatchScheduled($email, $periodKey, $occurrence['scheduled_for']);
            }
        }
    }

    /**
     * Executa o disparo e mantém a execução durável coerente: enquanto o lote
     * truncar, a linha fica `pending`; quando o teto deixa de truncar, a linha
     * é marcada `completed` para nunca reenviar o mesmo período.
     */
    private function dispatchScheduled(MailTemplate $email, ?string $periodKey = null, ?Carbon $scheduledFor = null): void
    {
        $this->sendEmail($email, $periodKey, $scheduledFor);
    }

    public function sweepMailOutbox(): void
    {
        app(MailOutboxService::class)->sweepOrphaned();
    }

    public function closeFinishedTerms(): void
    {
        $lock = Cache::lock(self::CLOSE_TERMS_LOCK, 300);

        if (! $lock->get()) {
            return;
        }

        try {
            app(SchoolTermService::class)->closeFinishedTerms();
            $this->touchHeartbeat();
        } finally {
            $lock->release();
        }
    }

    public function touchHeartbeat(): void
    {
        $path = storage_path('framework/scheduler.last-run');

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        @file_put_contents($path, now()->toIso8601String());
    }

    /**
     * Executa um disparo agendado e informa se ele foi truncado pelo teto de
     * destinatários (DTC-006 / CTN-039). O teto conta destinatários realmente
     * enfileirados (`wasRecentlyCreated`), então a reexecução dentro da mesma
     * janela de idempotência retoma os restantes em vez de repetir os já
     * enfileirados (FIS-002 / FIS-003).
     */
    public function sendEmail(MailTemplate $mailtemplate, ?string $periodKey = null, ?Carbon $scheduledFor = null): bool
    {
        $periodKey ??= $this->periodKeyFor($mailtemplate, now());
        $scheduledFor ??= now()->copy();

        try {
            $dispatch = ScheduledEmailDispatch::firstOrCreate(
                [
                    'mail_template_id' => $mailtemplate->getKey(),
                    'period_key' => $periodKey,
                ],
                [
                    'status' => ScheduledEmailDispatch::STATUS_PENDING,
                    'scheduled_for' => $scheduledFor,
                    'queued_count' => 0,
                ]
            );
        } catch (UniqueConstraintViolationException $exception) {
            // Corrida entre dois escritores (`schedule:run` manual em paralelo
            // ao `schedule:work`): o perdedor do INSERT concorrente recarrega a
            // linha gravada pelo vencedor em vez de abortar o laço de templates
            // (FIS-003). Mesmo padrão de `MailOutboxService::queue`.
            $dispatch = ScheduledEmailDispatch::where('mail_template_id', $mailtemplate->getKey())
                ->where('period_key', $periodKey)
                ->first();

            if (! $dispatch) {
                throw $exception;
            }
        }

        // O período já foi concluído por uma execução anterior (inclusive
        // antes de um restart): não reenfileira nenhum destinatário.
        if ($dispatch->isCompleted()) {
            return false;
        }

        $outbox = app(MailOutboxService::class);
        $cap = $this->batchCap();
        $created = 0;
        $stats = ['visited' => 0, 'total' => 0, 'truncated' => false];

        if ($mailtemplate->mail_class == 'NotifyInstructorAboutAttendanceRecord') {
            $frequencies = Frequency::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('year', now()->year);
            })->whereHas('schoolclass.selections', function ($query) {
                $query->where('sitatl', 'Ativo')
                    ->whereColumn('selections.school_class_id', 'frequencies.school_class_id');
            })->where('month', now()->month)->where('registered', false);

            $stats = $this->eachBatched($frequencies, function (Frequency $frequency) use ($outbox, $mailtemplate, $scheduledFor, &$created, $cap) {
                $ativa = $frequency->schoolclass->selections()
                    ->where('student_id', $frequency->student_id)
                    ->where('sitatl', 'Ativo')
                    ->exists();

                if (! $ativa) {
                    return;
                }

                $link = PublicLink::frequencyShow($frequency->schoolclass, $frequency->student->id);

                foreach ($frequency->schoolclass->instructors as $instructor) {
                    if (! $instructor->codema) {
                        continue;
                    }

                    if ($created >= $cap) {
                        return false;
                    }

                    $row = $outbox->queue(
                        new NotifyInstructorAboutAttendanceRecord($frequency, $link, $mailtemplate, $instructor),
                        $instructor->codema,
                        null,
                        $this->idempotencyKey(
                            NotifyInstructorAboutAttendanceRecord::class,
                            $instructor->codema,
                            'frequency:'.$frequency->getKey().':instructor:'.$instructor->codpes.':'.$mailtemplate->getKey(),
                            $mailtemplate,
                            $scheduledFor
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifyInstructorAboutSelectAssistant') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections');

            $stats = $this->eachBatched($schoolclasses, function (SchoolClass $schoolclass) use ($outbox, $mailtemplate, $scheduledFor, &$created, $cap) {
                foreach ($schoolclass->instructors as $instructor) {
                    if (! $instructor->codema) {
                        continue;
                    }

                    if ($created >= $cap) {
                        return false;
                    }

                    $row = $outbox->queue(
                        new NotifyInstructorAboutSelectAssistant($schoolclass, $mailtemplate),
                        $instructor->codema,
                        null,
                        $this->idempotencyKey(
                            NotifyInstructorAboutSelectAssistant::class,
                            $instructor->codema,
                            'schoolclass:'.$schoolclass->getKey().':instructor:'.$instructor->codpes.':'.$mailtemplate->getKey(),
                            $mailtemplate,
                            $scheduledFor
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifySelectStudent') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections');

            $stats = $this->eachBatched($schoolclasses, function (SchoolClass $schoolclass) use ($outbox, $mailtemplate, $scheduledFor, &$created, $cap) {
                foreach ($schoolclass->selections as $selection) {
                    if (! $selection->student?->codema) {
                        continue;
                    }

                    if ($created >= $cap) {
                        return false;
                    }

                    $row = $outbox->queue(
                        new NotifySelectStudent($selection->student, $schoolclass, $mailtemplate),
                        $selection->student->codema,
                        null,
                        $this->idempotencyKey(
                            NotifySelectStudent::class,
                            $selection->student->codema,
                            'selection:'.$selection->getKey().':'.$mailtemplate->getKey(),
                            $mailtemplate,
                            $scheduledFor
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifyStudentAboutSelfEvaluation') {
            $selections = Selection::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('id', SchoolTerm::getSchoolTermInEvaluationPeriod()->id ?? '');
            })->where('sitatl', 'Ativo')->doesntHave('selfevaluation');

            $stats = $this->eachBatched($selections, function (Selection $selection) use ($outbox, $mailtemplate, $scheduledFor, &$created, $cap) {
                if (! $selection->student?->codema) {
                    return;
                }

                if ($created >= $cap) {
                    return false;
                }

                $row = $outbox->queue(
                    new NotifyStudentAboutSelfEvaluation(
                        $selection,
                        PublicLink::selfEvaluationCreate($selection),
                        $mailtemplate
                    ),
                    $selection->student->codema,
                    null,
                    $this->idempotencyKey(
                        NotifyStudentAboutSelfEvaluation::class,
                        $selection->student->codema,
                        'selection:'.$selection->getKey().':'.$mailtemplate->getKey(),
                        $mailtemplate,
                        $scheduledFor
                    )
                );

                if ($row->wasRecentlyCreated) {
                    $created++;
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifyInstructorAboutEvaluation') {
            $selections = Selection::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('id', SchoolTerm::getSchoolTermInEvaluationPeriod()->id ?? '');
            })->where('sitatl', 'Ativo')->doesntHave('instructorevaluation');

            $stats = $this->eachBatched($selections, function (Selection $selection) use ($outbox, $mailtemplate, $scheduledFor, &$created, $cap) {
                $link = PublicLink::instructorEvaluationCreate($selection);

                foreach ($selection->schoolclass->instructors as $instructor) {
                    if (! $instructor->codema) {
                        continue;
                    }

                    if ($created >= $cap) {
                        return false;
                    }

                    $row = $outbox->queue(
                        new NotifyInstructorAboutEvaluation($selection, $link, $mailtemplate, $instructor),
                        $instructor->codema,
                        null,
                        $this->idempotencyKey(
                            NotifyInstructorAboutEvaluation::class,
                            $instructor->codema,
                            'selection:'.$selection->getKey().':instructor:'.$instructor->codpes.':'.$mailtemplate->getKey(),
                            $mailtemplate,
                            $scheduledFor
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        }

        if ($stats['truncated']) {
            // Sem rastro, os destinatários excedentes ficariam perdidos para
            // frequências 'Única'/'Mensal', cuja condição de data/hora só vale
            // por um minuto (FIS-002).
            Log::warning('Disparo agendado truncado no teto de destinatários; o restante será retomado na mesma janela de idempotência.', [
                'mail_template_id' => $mailtemplate->getKey(),
                'mail_class' => $mailtemplate->mail_class,
                'sending_frequency' => $mailtemplate->sending_frequency,
                'visited' => $stats['visited'],
                'total' => $stats['total'],
                'created' => $created,
                'cap' => $cap,
            ]);
        }

        $dispatch->update([
            'status' => $stats['truncated']
                ? ScheduledEmailDispatch::STATUS_PENDING
                : ScheduledEmailDispatch::STATUS_COMPLETED,
            'completed_at' => $stats['truncated'] ? null : now(),
            'queued_count' => $dispatch->queued_count + $created,
        ]);

        return $stats['truncated'];
    }

    /**
     * Processa uma consulta em blocos com teto explícito de destinatários
     * (DTC-006/CTN-039).
     *
     * O callback recebe um registro por vez e retorna `false` para interromper
     * o chunking (teto atingido); assim uma execução nunca carrega a coleção
     * inteira nem ultrapassa `queue.batch.max_per_dispatch` destinatários.
     *
     * @return array{visited: int, total: int, truncated: bool}
     */
    private function eachBatched($query, callable $callback): array
    {
        $chunkSize = max(1, (int) config('queue.batch.chunk_size', 100));
        $visited = 0;
        $stopped = false;
        $total = (clone $query)->count();

        $query->chunkById($chunkSize, function ($rows) use (&$visited, &$stopped, $callback) {
            foreach ($rows as $row) {
                $visited++;

                if ($callback($row) === false) {
                    $stopped = true;
                    return false;
                }
            }

            return true;
        });

        return [
            'visited' => $visited,
            'total' => $total,
            'truncated' => $stopped,
        ];
    }

    private function batchCap(): int
    {
        return max(1, (int) config('queue.batch.max_per_dispatch', 500));
    }

    /**
     * Janela de recuperação de ocorrências perdidas (DTC-007). O scheduler
     * pode ter ficado parado durante o minuto exato do disparo; dentro desta
     * janela a ocorrência é recuperada uma única vez.
     */
    private function catchUpWindowMinutes(): int
    {
        return max(0, (int) config('monitoria.scheduled_email.catch_up_minutes', 1440));
    }

    /**
     * Janela de idempotência derivada do instante nominal da ocorrência, não
     * do relógio da execução (FIS-001/FIS-002). Assim a retomada de uma
     * pendência criada no dia/mês anterior reutiliza exatamente as chaves dos
     * destinatários já enfileirados, sem duplicar envios (CTN-039/DTC-007).
     */
    private function idempotencyWindow(MailTemplate $template, Carbon $at): string
    {
        return match ($template->sending_frequency) {
            'Mensal' => $at->format('Y-m'),
            'Única' => 'once',
            default => $at->format('Y-m-d'),
        };
    }

    private function periodKeyFor(MailTemplate $template, Carbon $at): string
    {
        return match ($template->sending_frequency) {
            'Mensal' => 'monthly:'.$at->format('Y-m'),
            'Única' => 'once',
            default => $at->format('Y-m-d'),
        };
    }

    /**
     * Ocorrências devidas no intervalo, com chave de idempotência e instante
     * nominal. A busca por período (e não por igualdade de minuto) é o que
     * permite catch-up após uma parada do scheduler.
     *
     * @return array<int, array{period_key: string, scheduled_for: Carbon}>
     */
    private function dueOccurrences(MailTemplate $template, Carbon $from, Carbon $to): array
    {
        $occurrences = [];

        if ($template->sending_frequency === 'Única') {
            $at = $this->occurrenceAt($template->sending_date, $template->sending_hour);

            if ($at !== null && $this->isWithin($at, $from, $to)) {
                $occurrences[$this->periodKeyFor($template, $at)] = [
                    'period_key' => $this->periodKeyFor($template, $at),
                    'scheduled_for' => $at,
                ];
            }

            return array_values($occurrences);
        }

        if ($template->sending_frequency === 'Mensal') {
            $configuredDay = (int) $template->sending_date;

            if ($configuredDay < 1) {
                return [];
            }

            $cursor = $from->copy()->startOfDay();
            $end = $to->copy()->endOfDay();

            while ($cursor->lessThanOrEqualTo($end)) {
                $day = min($configuredDay, $cursor->daysInMonth);
                $at = $this->occurrenceAt($cursor->copy()->day($day)->format('d/m/Y'), $template->sending_hour);

                if ($at !== null && $this->isWithin($at, $from, $to)) {
                    $key = $this->periodKeyFor($template, $at);
                    $occurrences[$key] = ['period_key' => $key, 'scheduled_for' => $at];
                }

                $cursor->addDay();
            }

            return array_values($occurrences);
        }

        $days = (int) $template->sending_date;

        if ($template->sending_frequency === 'Inicio do período de avaliação') {
            $terms = SchoolTerm::whereDate('start_date_evaluations', '>=', $from->copy()->subDays($days)->toDateString())
                ->whereDate('start_date_evaluations', '<=', $to->copy()->subDays($days)->toDateString())
                ->get();

            foreach ($terms as $term) {
                $base = $this->parseDate($term->start_date_evaluations);

                if ($base === null) {
                    continue;
                }

                $at = $this->withHour($base->addDays($days), $template->sending_hour);

                if ($at !== null && $this->isWithin($at, $from, $to)) {
                    $key = $this->periodKeyFor($template, $at);
                    $occurrences[$key] = ['period_key' => $key, 'scheduled_for' => $at];
                }
            }

            return array_values($occurrences);
        }

        if ($template->sending_frequency === 'Final do período de avaliação') {
            $terms = SchoolTerm::whereDate('end_date_evaluations', '>=', $from->copy()->addDays($days)->toDateString())
                ->whereDate('end_date_evaluations', '<=', $to->copy()->addDays($days)->toDateString())
                ->get();

            foreach ($terms as $term) {
                $base = $this->parseDate($term->end_date_evaluations);

                if ($base === null) {
                    continue;
                }

                $at = $this->withHour($base->subDays($days), $template->sending_hour);

                if ($at !== null && $this->isWithin($at, $from, $to)) {
                    $key = $this->periodKeyFor($template, $at);
                    $occurrences[$key] = ['period_key' => $key, 'scheduled_for' => $at];
                }
            }

            return array_values($occurrences);
        }

        return [];
    }

    private function occurrenceAt(?string $date, ?string $hour): ?Carbon
    {
        $base = $this->parseDate($date);

        return $base === null ? null : $this->withHour($base, $hour);
    }

    /**
     * A accessor de `SchoolTerm` devolve `d/m/Y` (não um Carbon): a conversão
     * precisa ser explícita para o catch-up de períodos de avaliação.
     */
    private function parseDate(?string $date): ?Carbon
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d/m/Y', trim($date), config('app.timezone'))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function withHour(Carbon $date, ?string $hour): ?Carbon
    {
        if ($hour === null || ! preg_match('/^(\d{1,2}):(\d{2})$/', trim($hour), $matches)) {
            return null;
        }

        return $date->setTime((int) $matches[1], (int) $matches[2], 0);
    }

    private function isWithin(Carbon $at, Carbon $from, Carbon $to): bool
    {
        // A borda inferior é aberta: uma ocorrência exatamente no limite da
        // janela já é considerada vencida (a execução do período anterior é
        // quem deveria tê-la disparado), evitando reenvio por deslocamento de
        // exatamente 24h em frequências diárias/mensais.
        return $at->greaterThan($from) && $at->lessThanOrEqualTo($to);
    }

    private function idempotencyKey(string $mailClass, string $recipient, string $scope, MailTemplate $template, ?Carbon $scheduledFor = null): string
    {
        // A janela evita que uma frequência legítima (mensal/diária) seja
        // bloqueada para sempre pela idempotência, mas mantém a reexecução do
        // mesmo disparo sem duplicar envios (CTN-038). É calculada a partir do
        // instante nominal da ocorrência para que uma retomada após a virada de
        // dia/mês reencontre as linhas já enfileiradas (FIS-001/FIS-002).
        return 'scheduled:'.hash('sha256', implode('|', [
            $mailClass,
            $recipient,
            $scope,
            $this->idempotencyWindow($template, $scheduledFor ?? now()->copy()),
        ]));
    }
}
