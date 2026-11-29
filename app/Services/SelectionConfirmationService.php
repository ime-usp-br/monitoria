<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Mail\NotifyStudentAboutSelectionConfirmation;
use App\Models\Frequency;
use App\Models\MailTemplate;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;
use App\Models\User;
use App\Services\MailOutboxService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SelectionConfirmationService
{
    public const MAIL_CLASS = 'NotifyStudentAboutSelectionConfirmation';

    public function confirm(Selection $selection, User $actor): Selection
    {
        $this->authorize($selection, $actor);
        $this->assertPending($selection);
        $this->assertTermOpen($selection);

        return DB::transaction(function () use ($selection, $actor) {
            $selection->sitatl = SelectionStatus::Ativo->value;
            $selection->confirmed_at = now();
            $selection->save();

            Frequency::createFromSelection($selection);

            app(AuditLogger::class)->selectionConfirmed($selection, $actor);

            return $selection;
        });
    }

    public function decline(Selection $selection, User $actor): Selection
    {
        $this->authorize($selection, $actor);
        $this->assertPending($selection);
        $this->assertTermOpen($selection);

        return DB::transaction(function () use ($selection, $actor) {
            $selection->sitatl = SelectionStatus::Recusado->value;
            $selection->declined_at = now();
            $selection->save();

            app(AuditLogger::class)->selectionRefused($selection, $actor);

            return $selection;
        });
    }

    /**
     * @param  Collection<int, Selection>  $selections
     */
    public function sendBatch(Collection $selections, User $actor): int
    {
        $template = MailTemplate::where('mail_class', self::MAIL_CLASS)
            ->where('active', true)
            ->where('sending_frequency', 'Manual')
            ->first();

        if (! $template) {
            throw ValidationException::withMessages([
                'mail_template' => 'Não existe modelo de e-mail ativo de convocação dos monitores selecionados.',
            ]);
        }

        $sent = 0;

        foreach ($selections as $selection) {
            if ($selection->status_enum !== SelectionStatus::AguardandoConfirmacao) {
                continue;
            }

            DB::transaction(function () use ($selection) {
                $selection->confirm_sent_at = now();
                $selection->save();
            });

            app(MailOutboxService::class)->queue(
                new NotifyStudentAboutSelectionConfirmation(
                    $selection,
                    route('selections.confirm', $selection),
                    $template
                ),
                $selection->student->codema
            );

            $sent++;
        }

        return $sent;
    }

    public function authorize(Selection $selection, User $actor): void
    {
        if ($actor->hasRole(['Secretaria', 'Administrador'])) {
            return;
        }

        $isOwner = Student::where('codpes', $actor->codpes)
            ->whereKey($selection->student_id)
            ->exists();

        if (! $isOwner) {
            throw new AuthorizationException('Somente o aluno eleito pode confirmar ou recusar a vaga.');
        }
    }

    private function assertPending(Selection $selection): void
    {
        if ($selection->status_enum !== SelectionStatus::AguardandoConfirmacao) {
            throw ValidationException::withMessages([
                'selection' => 'Esta monitoria encontra-se com status '.$selection->sitatl.'.',
            ]);
        }
    }

    /**
     * Confirmação e recusa só atuam no período aberto da seleção (RGN-003).
     */
    private function assertTermOpen(Selection $selection): void
    {
        $term = $selection->school_term_id ? SchoolTerm::find($selection->school_term_id) : null;
        $term ??= SchoolClass::find($selection->school_class_id)?->schoolterm()->first();

        if (! $term) {
            throw ValidationException::withMessages([
                'selection' => 'Não foi possível identificar o período letivo desta monitoria.',
            ]);
        }

        if ($term->status_enum === SchoolTermStatus::Encerrado) {
            throw ValidationException::withMessages([
                'selection' => 'Confirmação e recusa não são permitidas: o período '
                    .$term->period.' de '.$term->year.' encontra-se Encerrado.',
            ]);
        }
    }
}
