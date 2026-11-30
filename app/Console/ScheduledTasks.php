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
use App\Models\Selection;
use App\Services\SchoolTermClosureService;
use App\Services\MailOutboxService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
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

        $schedule->command('monitoria:alerts')
            ->name('monitoria:alerts')
            ->hourly()
            ->withoutOverlapping(30);

        // Retenção e expurgo de dados pessoais (DOS-012 / RGN-013 / ETP-021).
        // Diário e idempotente; roda no mesmo lock de servidor do scheduler.
        $schedule->command('monitoria:purge-personal-data')
            ->name('monitoria:purge-personal-data')
            ->dailyAt('03:30')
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
        $emails = MailTemplate::where('active', true)->where('sending_frequency', '!=', 'Manual')->get();

        foreach ($emails as $email) {
            // Retomada determinística (FIS-002): um disparo truncado no teto de
            // destinatários fica marcado como pendente dentro da sua janela de
            // idempotência e é continuado nas execuções seguintes, mesmo que a
            // condição de data/hora já não esteja mais satisfeita.
            if ($this->isPending($email)) {
                $this->dispatchScheduled($email);
                continue;
            }

            if ($email->sending_frequency == 'Única') {
                if ($this->isDueOnDate($email->sending_date, $email->sending_hour)) {
                    $this->dispatchScheduled($email);
                }
            } elseif ($email->sending_frequency == 'Mensal') {
                if ((int) now()->day === min((int) $email->sending_date, now()->daysInMonth) && now()->format('H:i') === $email->sending_hour) {
                    $this->dispatchScheduled($email);
                }
            } elseif ($email->sending_frequency == 'Inicio do período de avaliação') {
                $days = (int) $email->sending_date;
                $schoolterms = SchoolTerm::whereDate('start_date_evaluations', '>=', now()->subDays($days)->toDateString())->get();

                foreach ($schoolterms as $st) {
                    $day = Carbon::createFromFormat('d/m/Y', $st->start_date_evaluations)->addDays($days)->format('d/m/Y');
                    if ($this->isDueOnDate($day, $email->sending_hour)) {
                        $this->dispatchScheduled($email);
                    }
                }
            } elseif ($email->sending_frequency == 'Final do período de avaliação') {
                $days = (int) $email->sending_date;
                $schoolterms = SchoolTerm::whereDate('end_date_evaluations', '>=', now()->addDays($days)->toDateString())->get();

                foreach ($schoolterms as $st) {
                    $day = Carbon::createFromFormat('d/m/Y', $st->end_date_evaluations)->subDays($days)->format('d/m/Y');
                    if ($this->isDueOnDate($day, $email->sending_hour)) {
                        $this->dispatchScheduled($email);
                    }
                }
            }
        }
    }

    /**
     * Executa o disparo e mantém o marcador de retomada coerente: enquanto o
     * lote truncar, a janela fica pendente; quando o teto deixa de truncar,
     * a pendência é limpa.
     */
    private function dispatchScheduled(MailTemplate $email): void
    {
        if ($this->sendEmail($email)) {
            $this->markPending($email);
        } else {
            $this->clearPending($email);
        }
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
            app(SchoolTermClosureService::class)->closeFinishedTerms();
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
    public function sendEmail(MailTemplate $mailtemplate): bool
    {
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

            $stats = $this->eachBatched($frequencies, function (Frequency $frequency) use ($outbox, $mailtemplate, &$created, $cap) {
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
                            $mailtemplate
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifyInstructorAboutSelectAssistant') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections');

            $stats = $this->eachBatched($schoolclasses, function (SchoolClass $schoolclass) use ($outbox, $mailtemplate, &$created, $cap) {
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
                            $mailtemplate
                        )
                    );

                    if ($row->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });
        } elseif ($mailtemplate->mail_class == 'NotifySelectStudent') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections');

            $stats = $this->eachBatched($schoolclasses, function (SchoolClass $schoolclass) use ($outbox, $mailtemplate, &$created, $cap) {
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
                            $mailtemplate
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

            $stats = $this->eachBatched($selections, function (Selection $selection) use ($outbox, $mailtemplate, &$created, $cap) {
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
                        $mailtemplate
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

            $stats = $this->eachBatched($selections, function (Selection $selection) use ($outbox, $mailtemplate, &$created, $cap) {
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
                            $mailtemplate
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

    private function pendingKey(MailTemplate $template): string
    {
        return 'monitoria:scheduled-pending:'.$template->getKey().':'.$this->idempotencyWindow($template);
    }

    private function markPending(MailTemplate $template): void
    {
        Cache::put($this->pendingKey($template), true, $this->pendingTtl($template));
    }

    private function clearPending(MailTemplate $template): void
    {
        Cache::forget($this->pendingKey($template));
    }

    private function isPending(MailTemplate $template): bool
    {
        return (bool) Cache::get($this->pendingKey($template), false);
    }

    private function pendingTtl(MailTemplate $template): \DateTimeInterface
    {
        return match ($template->sending_frequency) {
            'Mensal' => now()->endOfMonth(),
            'Única' => now()->addYear(),
            default => now()->endOfDay(),
        };
    }

    private function idempotencyWindow(MailTemplate $template): string
    {
        return match ($template->sending_frequency) {
            'Mensal' => now()->format('Y-m'),
            'Única' => 'once',
            default => now()->format('Y-m-d'),
        };
    }

    private function idempotencyKey(string $mailClass, string $recipient, string $scope, MailTemplate $template): string
    {
        // A janela evita que uma frequência legítima (mensal/diária) seja
        // bloqueada para sempre pela idempotência, mas mantém a reexecução do
        // mesmo disparo sem duplicar envios (CTN-038).
        return 'scheduled:'.hash('sha256', implode('|', [$mailClass, $recipient, $scope, $this->idempotencyWindow($template)]));
    }


    private function isDueOnDate(?string $date, ?string $hour): bool
    {
        return now()->format('d/m/Y') === $date && now()->format('H:i') === $hour;
    }
}
