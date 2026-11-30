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
            if ($email->sending_frequency == 'Única') {
                if ($this->isDueOnDate($email->sending_date, $email->sending_hour)) {
                    $this->sendEmail($email);
                }
            } elseif ($email->sending_frequency == 'Mensal') {
                if ((int) now()->day === min((int) $email->sending_date, now()->daysInMonth) && now()->format('H:i') === $email->sending_hour) {
                    $this->sendEmail($email);
                }
            } elseif ($email->sending_frequency == 'Inicio do período de avaliação') {
                $days = (int) $email->sending_date;
                $schoolterms = SchoolTerm::whereDate('start_date_evaluations', '>=', now()->subDays($days)->toDateString())->get();

                foreach ($schoolterms as $st) {
                    $day = Carbon::createFromFormat('d/m/Y', $st->start_date_evaluations)->addDays($days)->format('d/m/Y');
                    if ($this->isDueOnDate($day, $email->sending_hour)) {
                        $this->sendEmail($email);
                    }
                }
            } elseif ($email->sending_frequency == 'Final do período de avaliação') {
                $days = (int) $email->sending_date;
                $schoolterms = SchoolTerm::whereDate('end_date_evaluations', '>=', now()->addDays($days)->toDateString())->get();

                foreach ($schoolterms as $st) {
                    $day = Carbon::createFromFormat('d/m/Y', $st->end_date_evaluations)->subDays($days)->format('d/m/Y');
                    if ($this->isDueOnDate($day, $email->sending_hour)) {
                        $this->sendEmail($email);
                    }
                }
            }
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

    public function sendEmail(MailTemplate $mailtemplate): void
    {
        $outbox = app(MailOutboxService::class);

        if ($mailtemplate->mail_class == 'NotifyInstructorAboutAttendanceRecord') {
            $frequencies = Frequency::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('year', now()->year);
            })->whereHas('schoolclass.selections', function ($query) {
                $query->where('sitatl', 'Ativo')
                    ->whereColumn('selections.school_class_id', 'frequencies.school_class_id');
            })->where('month', now()->month)->where('registered', false)->get();

            foreach ($frequencies as $frequency) {
                $ativa = $frequency->schoolclass->selections()
                    ->where('student_id', $frequency->student_id)
                    ->where('sitatl', 'Ativo')
                    ->exists();

                if (! $ativa) {
                    continue;
                }

                $link = PublicLink::frequencyShow($frequency->schoolclass, $frequency->student->id);

                foreach ($frequency->schoolclass->instructors as $instructor) {
                    if ($instructor->codema) {
                        $outbox->queue(
                            new NotifyInstructorAboutAttendanceRecord($frequency, $link, $mailtemplate, $instructor),
                            $instructor->codema
                        );
                    }
                }
            }
        } elseif ($mailtemplate->mail_class == 'NotifyInstructorAboutSelectAssistant') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections')->get();

            foreach ($schoolclasses as $schoolclass) {
                foreach ($schoolclass->instructors as $instructor) {
                    if ($instructor->codema) {
                        $outbox->queue(new NotifyInstructorAboutSelectAssistant($schoolclass, $mailtemplate), $instructor->codema);
                    }
                }
            }
        } elseif ($mailtemplate->mail_class == 'NotifySelectStudent') {
            $schoolclasses = SchoolClass::whereInOpenSchoolTerm()->whereHas('selections')->get();

            foreach ($schoolclasses as $schoolclass) {
                foreach ($schoolclass->selections as $selection) {
                    if ($selection->student?->codema) {
                        $outbox->queue(
                            new NotifySelectStudent($selection->student, $schoolclass, $mailtemplate),
                            $selection->student->codema
                        );
                    }
                }
            }
        } elseif ($mailtemplate->mail_class == 'NotifyStudentAboutSelfEvaluation') {
            $selections = Selection::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('id', SchoolTerm::getSchoolTermInEvaluationPeriod()->id ?? '');
            })->where('sitatl', 'Ativo')->doesntHave('selfevaluation')->get();

            foreach ($selections as $selection) {
                if ($selection->student?->codema) {
                    $outbox->queue(
                        new NotifyStudentAboutSelfEvaluation(
                            $selection,
                            PublicLink::selfEvaluationCreate($selection),
                            $mailtemplate
                        ),
                        $selection->student->codema
                    );
                }
            }
        } elseif ($mailtemplate->mail_class == 'NotifyInstructorAboutEvaluation') {
            $selections = Selection::whereHas('schoolclass.schoolterm', function ($query) {
                $query->where('id', SchoolTerm::getSchoolTermInEvaluationPeriod()->id ?? '');
            })->where('sitatl', 'Ativo')->doesntHave('instructorevaluation')->get();

            foreach ($selections as $selection) {
                $link = PublicLink::instructorEvaluationCreate($selection);

                foreach ($selection->schoolclass->instructors as $instructor) {
                    if ($instructor->codema) {
                        $outbox->queue(
                            new NotifyInstructorAboutEvaluation($selection, $link, $mailtemplate, $instructor),
                            $instructor->codema
                        );
                    }
                }
            }
        }
    }

    private function isDueOnDate(?string $date, ?string $hour): bool
    {
        return now()->format('d/m/Y') === $date && now()->format('H:i') === $hour;
    }
}
