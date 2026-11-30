<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscipline;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Scholarship;
use App\Models\Selection;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * Dono único de escrita da tabela `enrollments` nos fluxos críticos.
 *
 * A inscrição é lógica por disciplina (RGN-017): existe uma única linha
 * vigente por aluno/disciplina/período, registrada em `enrollment_disciplines`.
 * Linhas preteridas ou liberadas após `Recusado` permanecem como histórico.
 */
class EnrollmentManagementService
{
    public const DELETE_BLOCKED = 'blocked';

    public const DELETE_RELEASED = 'released';

    public const DELETE_REMOVED = 'removed';

    /**
     * Cria (ou reaproveita) a inscrição lógica da disciplina.
     *
     * Uma segunda submissão para a mesma disciplina atualiza a linha vigente
     * em vez de criar duplicata, portanto não responde erro de servidor.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $scholarshipIds
     */
    public function createForDiscipline(array $attributes, SchoolTerm $schoolTerm, array $scholarshipIds): void
    {
        $coddis = SchoolClass::whereKey($attributes['school_class_id'])->value('coddis');

        if (! $coddis) {
            return;
        }

        $studentId = (int) $attributes['student_id'];

        DB::transaction(function () use ($attributes, $schoolTerm, $scholarshipIds, $coddis, $studentId) {
            $current = EnrollmentDiscipline::currentForStudentDiscipline($studentId, (int) $schoolTerm->id, $coddis);
            $currentEnrollment = $current !== null
                ? Enrollment::query()->find($current->enrollment_id)
                : null;

            if ($currentEnrollment !== null) {
                $this->updateAttributes($currentEnrollment, $attributes, $scholarshipIds);
                EnrollmentDiscipline::recordCurrent($currentEnrollment);

                return;
            }

            // Compatibilidade com inscrições legadas ainda sem registro
            // lógico: normaliza a linha existente em vez de duplicar.
            $classIds = SchoolClass::whereBelongsTo($schoolTerm)
                ->where('coddis', $coddis)
                ->pluck('id');

            $legacy = Enrollment::query()
                ->where('student_id', $studentId)
                ->whereIn('school_class_id', $classIds)
                ->whereDoesntHave('disciplineRecords')
                ->first();

            if ($legacy) {
                $this->updateAttributes($legacy, $attributes, $scholarshipIds);
                EnrollmentDiscipline::recordCurrent($legacy);

                return;
            }

            $enrollment = Enrollment::create($attributes);
            $this->syncScholarships($enrollment, $scholarshipIds);

            EnrollmentDiscipline::recordCurrent($enrollment);
        });
    }

    /**
     * Atualiza a linha lógica vigente da disciplina.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $scholarshipIds
     */
    public function updateForDiscipline(
        Enrollment $enrollment,
        array $attributes,
        array $scholarshipIds,
        SchoolTerm $schoolTerm
    ): void {
        $coddis = (string) SchoolClass::whereKey($enrollment->school_class_id)->value('coddis');
        $current = EnrollmentDiscipline::currentForStudentDiscipline(
            (int) $enrollment->student_id,
            (int) $schoolTerm->id,
            $coddis
        );

        $target = $current !== null
            ? Enrollment::query()->find($current->enrollment_id)
            : null;
        $target ??= $enrollment;

        DB::transaction(function () use ($target, $attributes, $scholarshipIds) {
            $this->updateAttributes($target, $attributes, $scholarshipIds);
        });
    }

    /**
     * Correção administrativa do caráter voluntário após a seleção.
     */
    public function setVoluntary(Enrollment $enrollment, bool $voluntary): void
    {
        $enrollment->update(['voluntario' => $voluntary ? 1 : 0]);
    }

    /**
     * Exclui a inscrição lógica da disciplina do aluno.
     *
     * - seleção não recusada: bloqueia (histórico em vigor);
     * - apenas seleções `Recusado`: libera o limite e preserva inscrição e
     *   histórico da seleção;
     * - sem seleção: remove a linha vigente (e duplicatas sem seleção).
     *
     * @return string uma das constantes DELETE_*
     */
    public function deleteForDiscipline(Enrollment $enrollment): string
    {
        $schoolTerm = $enrollment->schoolclass->schoolterm;
        $enrollments = $this->disciplineEnrollments($enrollment, $schoolTerm);
        $enrollmentIds = $enrollments->pluck('id')->all();

        $selections = Selection::whereIn('enrollment_id', $enrollmentIds)->get();

        if ($selections->isNotEmpty()) {
            $blocking = $selections->reject(
                fn (Selection $selection) => SelectionStatus::fromLegacy($selection->sitatl) === SelectionStatus::Recusado
            );

            if ($blocking->isNotEmpty()) {
                return self::DELETE_BLOCKED;
            }

            EnrollmentDiscipline::whereIn('enrollment_id', $enrollmentIds)
                ->where('vigente', 1)
                ->update(['vigente' => null]);

            return self::DELETE_RELEASED;
        }

        DB::transaction(function () use ($enrollmentIds) {
            EnrollmentDiscipline::whereIn('enrollment_id', $enrollmentIds)->delete();
            Enrollment::whereIn('id', $enrollmentIds)->delete();
        });

        return self::DELETE_REMOVED;
    }

    /**
     * Cria a inscrição automática da eleição sem inscrição prévia.
     */
    public function createElectionEnrollment(Student $student, SchoolClass $schoolclass, string $actorName): Enrollment
    {
        $enrollment = Enrollment::create([
            'student_id' => $student->getKey(),
            'school_class_id' => $schoolclass->getKey(),
            'disponibilidade_diurno' => 0,
            'disponibilidade_noturno' => 0,
            'voluntario' => 0,
            'observacoes' => 'Eleição feita sem inscrição por '.$actorName,
            'preferencia_horario' => 'Indiferente',
        ]);

        EnrollmentDiscipline::recordCurrent($enrollment);

        return $enrollment;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $scholarshipIds
     */
    private function updateAttributes(Enrollment $enrollment, array $attributes, array $scholarshipIds): void
    {
        $attributes['school_class_id'] = $enrollment->school_class_id;
        $attributes['student_id'] = $enrollment->student_id;

        $enrollment->update($attributes);
        $this->syncScholarships($enrollment, $scholarshipIds);
    }

    /**
     * @param  array<int, int|string>  $scholarshipIds
     */
    private function syncScholarships(Enrollment $enrollment, array $scholarshipIds): void
    {
        $ids = collect($scholarshipIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $enrollment->others_scholarships()->sync($ids);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Enrollment>
     */
    private function disciplineEnrollments(Enrollment $enrollment, ?SchoolTerm $schoolTerm)
    {
        return Enrollment::whereHas("schoolclass", function ($query) use ($enrollment, $schoolTerm) {
            $query->whereBelongsTo($schoolTerm)
                ->where("coddis", $enrollment->schoolclass->coddis);
        })->whereHas("student", function ($query) use ($enrollment) {
            $query->where("id", $enrollment->student_id);
        })->get();
    }
}
