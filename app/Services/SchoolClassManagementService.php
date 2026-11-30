<?php

namespace App\Services;

use App\Models\ClassSchedule;
use App\Models\Instructor;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use Illuminate\Support\Facades\DB;

/**
 * Dono único de escrita da tabela `school_classes` e de seus pivôs
 * (`instructor_school_class` e `class_schedule_school_class`).
 *
 * Os controladores continuam responsáveis por autorização, validação de
 * formulário e I/O externo (Replicado). Toda mutação da turma passa por aqui,
 * impedindo que dois caminhos gravem a mesma tabela (DTC-012 / DOS-023).
 */
class SchoolClassManagementService
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const BLOCKED = 'blocked';

    /**
     * Cria a turma quando ela ainda não existe; se existir sem docentes,
     * completa docentes/horários; se já estiver completa, bloqueia a escrita e
     * devolve `BLOCKED` para o controlador oferecer a edição (ARN-022).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $instructors
     * @return array{status: string, schoolclass: SchoolClass}
     */
    public function store(SchoolTerm $schoolTerm, array $attributes, array $instructors): array
    {
        return DB::transaction(function () use ($schoolTerm, $attributes, $instructors) {
            $schoolclass = SchoolClass::whereBelongsTo($schoolTerm)
                ->where(array_intersect_key($attributes, array_flip(['codtur', 'coddis'])))
                ->first();

            if (! $schoolclass) {
                $schoolclass = new SchoolClass;
                $schoolclass->fill($attributes);
                $schoolclass->schoolterm()->associate($schoolTerm);
                $schoolclass->save();

                $this->attachInstructors($schoolclass, $instructors);
                $this->attachSchedules($schoolclass, $attributes['horarios'] ?? null);

                return ['status' => self::CREATED, 'schoolclass' => $schoolclass];
            }

            if (! $schoolclass->instructors()->exists()) {
                $this->attachInstructors($schoolclass, $instructors);

                $schoolclass->classschedules()->detach();
                $this->attachSchedules($schoolclass, $attributes['horarios'] ?? null);

                $schoolclass->update($attributes);

                return ['status' => self::UPDATED, 'schoolclass' => $schoolclass];
            }

            return ['status' => self::BLOCKED, 'schoolclass' => $schoolclass];
        });
    }

    /**
     * Atualiza a turma. Docentes e horários são regravados de forma explícita,
     * sem depender de eventos de modelo.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $instructors
     */
    public function update(
        SchoolClass $schoolclass,
        array $attributes,
        array $instructors,
        bool $canManageInstructors
    ): SchoolClass {
        return DB::transaction(function () use ($schoolclass, $attributes, $instructors, $canManageInstructors) {
            if ($canManageInstructors) {
                $schoolclass->instructors()->detach();
                $this->attachInstructors($schoolclass, $instructors);
            }

            $schoolclass->classschedules()->detach();
            $this->attachSchedules($schoolclass, $attributes['horarios'] ?? null);

            $schoolclass->update($attributes);

            return $schoolclass;
        });
    }

    public function delete(SchoolClass $schoolclass): void
    {
        DB::transaction(function () use ($schoolclass) {
            $schoolclass->instructors()->detach();
            $schoolclass->classschedules()->detach();
            app(AuditLogger::class)->emptyRecordDeleted($schoolclass);
            $schoolclass->delete();
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $instructors
     */
    private function attachInstructors(SchoolClass $schoolclass, array $instructors): void
    {
        foreach ($instructors as $instructor) {
            $schoolclass->instructors()->attach(Instructor::firstOrCreate($instructor));
        }
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $schedules
     */
    private function attachSchedules(SchoolClass $schoolclass, ?array $schedules): void
    {
        if ($schedules === null) {
            return;
        }

        foreach ($schedules as $classSchedule) {
            $schoolclass->classschedules()->attach(ClassSchedule::firstOrCreate($classSchedule));
        }
    }
}
