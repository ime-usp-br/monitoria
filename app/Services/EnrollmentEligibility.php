<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscipline;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Regras de elegibilidade de inscrição compartilhadas por create/store/update
 * e pela eleição sem inscrição (TEC-03, DEC-04).
 */
class EnrollmentEligibility
{
    public const WAIVER_PERMISSION = 'dispensar histórico escolar';

    /**
     * Limite por disciplina (`coddis`), não por turma.
     *
     * @throws ValidationException
     */
    public function assertWithinMaxDisciplines(Student $student, SchoolTerm $term, int $max, ?string $targetCoddis = null): void
    {
        $coddis = $this->activeDisciplines($student, $term);

        if ($targetCoddis !== null && $coddis->contains($targetCoddis)) {
            return;
        }

        if ($max > 0 && $coddis->count() >= $max) {
            throw ValidationException::withMessages([
                'school_class_id' => 'Você excedeu o número máximo de inscrições por disciplina.',
            ]);
        }
    }

    /**
     * Disciplinas que ainda ocupam o limite do aluno no período.
     *
     * Uma seleção `Recusado` libera a vaga (RGN-017 / CTN-024): a inscrição e o
     * histórico da seleção permanecem gravados, mas a disciplina deixa de
     * consumir o limite e pode ser reinscrita sem erro de servidor.
     *
     * @return Collection<int, string>
     */
    public function activeDisciplines(Student $student, SchoolTerm $term): Collection
    {
        $releasedStatuses = [
            SelectionStatus::Recusado->value,
            SelectionStatus::Desligado->value,
        ];

        $logical = EnrollmentDiscipline::query()
            ->where('student_id', $student->getKey())
            ->where('school_term_id', $term->getKey())
            ->where('vigente', 1)
            ->where(function ($query) use ($releasedStatuses) {
                $query->whereDoesntHave('enrollment.selections')
                    ->orWhereHas('enrollment.selections', fn ($query) => $query
                        ->whereNotIn('sitatl', $releasedStatuses));
            })
            ->pluck('discipline_id');

        // Compatibilidade com inscrições anteriores ao pivô: somente linhas
        // ainda sem registro lógico entram no cálculo, sem duplicar as que já
        // possuem vigência controlada.
        $legacy = Enrollment::query()
            ->whereBelongsTo($student)
            ->whereHas('schoolclass', fn ($query) => $query->whereBelongsTo($term))
            ->whereDoesntHave('disciplineRecords')
            ->with(['schoolclass:id,coddis', 'selection:id,enrollment_id,sitatl'])
            ->get()
            ->reject(fn (Enrollment $enrollment) => in_array(
                $enrollment->selection?->sitatl,
                $releasedStatuses,
                true
            ))
            ->map(fn (Enrollment $enrollment) => $enrollment->schoolclass?->coddis);

        return $logical
            ->merge($legacy)
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * Histórico escolar obrigatório, com dispensa excepcional apenas pela
     * Secretaria/Admin, mediante justificativa e registro em auditoria.
     *
     * @throws ValidationException
     */
    public function assertHasSchoolRecord(
        Student $student,
        SchoolTerm $term,
        bool $waiver = false,
        ?string $reason = null,
        ?User $actor = null
    ): void {
        $hasRecord = $student->schoolrecords()
            ->whereBelongsTo($term, 'schoolterm')
            ->exists();

        if ($hasRecord) {
            return;
        }

        if (! $waiver) {
            throw ValidationException::withMessages([
                'school_record' => 'Este aluno não subiu o histórico escolar no período letivo vigente.',
            ]);
        }

        if (! Gate::allows(self::WAIVER_PERMISSION)) {
            throw ValidationException::withMessages([
                'school_record' => 'Somente a Secretaria pode dispensar o histórico escolar.',
            ]);
        }

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'motivo_dispensa' => 'Informe a justificativa da dispensa do histórico escolar.',
            ]);
        }

        app(AuditLogger::class)->schoolRecordWaived($student, $term->getKey(), $reason, $actor);
    }
}
