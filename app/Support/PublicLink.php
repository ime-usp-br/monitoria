<?php

namespace App\Support;

use App\Models\Frequency;
use App\Models\SchoolClass;
use App\Models\Selection;
use Carbon\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * URLs assinadas temporárias dos links públicos (DEC-14/TEC-05).
 *
 * A expiração é sempre calculada no fuso America/Sao_Paulo via CalendarWindow:
 * frequência expira no fim do mês corrente; avaliações expiram no fim da
 * janela de avaliação do período letivo.
 */
class PublicLink
{
    public static function frequencyExpiration(): Carbon
    {
        return CalendarWindow::now()->endOfMonth();
    }

    public static function evaluationExpiration(Selection $selection): Carbon
    {
        $term = $selection->schoolclass?->schoolterm;
        $end = $term ? CalendarWindow::endOfDayInclusive($term->getRawOriginal('end_date_evaluations') ?: $term->end_date_evaluations) : null;

        if ($end === null || $end->lessThanOrEqualTo(CalendarWindow::now())) {
            $end = CalendarWindow::now()->addDay();
        }

        return $end;
    }

    public static function frequencyShow(SchoolClass $schoolclass, int|string $studentId): string
    {
        return URL::temporarySignedRoute('frequencies.show', self::frequencyExpiration(), [
            'schoolclass' => $schoolclass->getKey(),
            'tutor' => $studentId,
        ]);
    }

    public static function frequencyConfirm(Frequency $frequency, ?bool $registered = null): string
    {
        $parameters = ['frequency' => $frequency->getKey()];

        if ($registered !== null) {
            $parameters['registered'] = $registered ? 1 : 0;
        }

        return URL::temporarySignedRoute('frequencies.confirm', self::frequencyExpiration(), $parameters);
    }

    public static function frequencyUpdate(Frequency $frequency): string
    {
        return URL::temporarySignedRoute('frequencies.update', self::frequencyExpiration(), [
            'frequency' => $frequency->getKey(),
        ]);
    }

    public static function selfEvaluationCreate(Selection $selection): string
    {
        return URL::temporarySignedRoute('selfevaluations.create', self::evaluationExpiration($selection), [
            'selectionID' => $selection->getKey(),
        ]);
    }

    public static function selfEvaluationStore(Selection $selection): string
    {
        return URL::temporarySignedRoute('selfevaluations.store', self::evaluationExpiration($selection), [
            'selectionID' => $selection->getKey(),
        ]);
    }

    public static function instructorEvaluationCreate(Selection $selection): string
    {
        return URL::temporarySignedRoute('instructorevaluations.create', self::evaluationExpiration($selection), [
            'selectionID' => $selection->getKey(),
        ]);
    }

    public static function instructorEvaluationStore(Selection $selection): string
    {
        return URL::temporarySignedRoute('instructorevaluations.store', self::evaluationExpiration($selection), [
            'selectionID' => $selection->getKey(),
        ]);
    }
}
