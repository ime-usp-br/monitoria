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
     * Upsert aditivo usado pela importação do Replicado.
     *
     * A turma é criada ou atualizada e os docentes/horários vindos do
     * Replicado são reanexados de modo idempotente. Vínculos locais que não
     * aparecem na origem são preservados; a importação nunca remove dados.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $instructors
     * @param  array<int, array<string, mixed>>  $schedules
     */
    public function importFromReplicado(
        SchoolTerm $schoolTerm,
        array $attributes,
        array $instructors,
        array $schedules
    ): SchoolClass {
        $schoolclass = SchoolClass::whereBelongsTo($schoolTerm)
            ->where(array_intersect_key($attributes, array_flip(['codtur', 'coddis'])))
            ->first();

        if (! $schoolclass) {
            $schoolclass = new SchoolClass;
            $schoolclass->fill($attributes);
            $schoolclass->schoolterm()->associate($schoolTerm);
            $schoolclass->save();
        } else {
            $schoolclass->fill($attributes);
            $schoolclass->save();
        }

        foreach ($instructors as $instructor) {
            $model = Instructor::updateOrCreate(
                ['codpes' => (string) $instructor['codpes']],
                $this->instructorAttributes($instructor)
            );

            if (! $schoolclass->instructors()->where('instructor_id', $model->getKey())->exists()) {
                $schoolclass->instructors()->attach($model->getKey());
            }
        }

        foreach ($schedules as $schedule) {
            $model = ClassSchedule::firstOrCreate($schedule);

            if (! $schoolclass->classschedules()->where('class_schedule_id', $model->getKey())->exists()) {
                $schoolclass->classschedules()->attach($model->getKey());
            }
        }

        return $schoolclass;
    }

    /**
     * @param  array<string, mixed>  $instructor
     * @return array<string, mixed>
     */
    private function instructorAttributes(array $instructor): array
    {
        $values = [];

        foreach (['nompes', 'nome_social', 'codema', 'department_id'] as $field) {
            if (array_key_exists($field, $instructor) && $instructor[$field] !== null) {
                $values[$field] = $instructor[$field];
            }
        }

        return $values;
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
