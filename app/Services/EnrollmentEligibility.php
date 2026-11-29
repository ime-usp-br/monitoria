<?php

namespace App\Services;

use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Student;
use App\Models\User;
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
        $coddis = SchoolClass::whereBelongsTo($term)
            ->whereHas('enrollments', fn ($query) => $query->whereBelongsTo($student))
            ->pluck('coddis')
            ->unique()
            ->values();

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
