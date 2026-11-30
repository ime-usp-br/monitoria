<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Scholarship;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * Dono único de escrita da tabela `enrollments` nos fluxos críticos.
 *
 * A inscrição é lógica por disciplina (RGN-017): todas as turmas da mesma
 * disciplina no período são tratadas como um conjunto, preservando o
 * comportamento legado e evitando que controladores diferentes gravem a mesma
 * tabela (DTC-012 / DOS-023).
 */
class EnrollmentManagementService
{
    /**
     * Cria a inscrição para todas as turmas da disciplina no período.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $scholarshipIds
     */
    public function createForDiscipline(array $attributes, SchoolTerm $schoolTerm, array $scholarshipIds): void
    {
        $coddis = SchoolClass::whereKey($attributes['school_class_id'])->value('coddis');

        DB::transaction(function () use ($attributes, $schoolTerm, $scholarshipIds, $coddis) {
            $schoolclasses = SchoolClass::whereBelongsTo($schoolTerm)
                ->where('coddis', $coddis)
                ->get();

            foreach ($schoolclasses as $schoolclass) {
                $attributes['school_class_id'] = $schoolclass->getKey();

                $enrollment = Enrollment::create($attributes);

                foreach ($scholarshipIds as $scholarshipId) {
                    $enrollment->others_scholarships()->attach(Scholarship::find($scholarshipId));
                }
            }
        });
    }

    /**
     * Atualiza a inscrição (e a disciplina inteira) do aluno.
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
        $enrollments = $this->disciplineEnrollments($enrollment, $schoolTerm);

        DB::transaction(function () use ($enrollments, $attributes, $scholarshipIds) {
            foreach ($enrollments as $disciplineEnrollment) {
                $disciplineEnrollment->others_scholarships()->detach();

                foreach ($scholarshipIds as $scholarshipId) {
                    $disciplineEnrollment->others_scholarships()->attach(Scholarship::find($scholarshipId));
                }

                $attributes['school_class_id'] = $disciplineEnrollment->school_class_id;

                $disciplineEnrollment->update($attributes);
            }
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
     */
    public function deleteForDiscipline(Enrollment $enrollment): void
    {
        $schoolTerm = $enrollment->schoolclass->schoolterm;
        $enrollments = $this->disciplineEnrollments($enrollment, $schoolTerm);

        DB::transaction(function () use ($enrollments) {
            Enrollment::whereIn('id', $enrollments->pluck('id')->all())->delete();
        });
    }

    /**
     * Cria a inscrição automática da eleição sem inscrição prévia.
     */
    public function createElectionEnrollment(Student $student, SchoolClass $schoolclass, string $actorName): Enrollment
    {
        return Enrollment::create([
            'student_id' => $student->getKey(),
            'school_class_id' => $schoolclass->getKey(),
            'disponibilidade_diurno' => 0,
            'disponibilidade_noturno' => 0,
            'voluntario' => 0,
            'observacoes' => 'Eleição feita sem inscrição por '.$actorName,
            'preferencia_horario' => 'Indiferente',
        ]);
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
