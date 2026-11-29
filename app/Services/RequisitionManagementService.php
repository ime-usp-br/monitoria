<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Instructor;
use App\Models\Recommendation;
use App\Models\Requisition;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Autonomia da Secretaria/Admin sobre solicitações de monitor (DEC-12B).
 *
 * Centraliza edição, transferência de docente responsável e exclusão de
 * solicitação vazia, sempre em transação e com auditoria. Docentes continuam
 * editando apenas as próprias solicitações.
 */
class RequisitionManagementService
{
    public function __construct(
        private AuditLogger $audit,
        private DeletionGuard $guard
    ) {
    }

    public function canManage(User $user): bool
    {
        return $user->hasAnyRole(['Secretaria', 'Administrador'])
            && $user->hasPermissionTo('gerenciar solicitação de monitor');
    }

    public function assertCanEdit(User $user, Requisition $requisition): void
    {
        if ($this->canManage($user)) {
            return;
        }

        $owns = $user->hasRole('Docente')
            && $requisition->schoolclass?->isInstructor($user->codpes)
            && $user->hasPermissionTo('editar solicitação de monitor');

        abort_unless($owns, 403);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Requisition $requisition, array $data, User $actor): Requisition
    {
        $this->assertCanEdit($actor, $requisition);

        $activities = $data['activities'] ?? [];
        $recommendations = $data['recommendations'] ?? [];
        $scholarships = $data['scholarships'] ?? [];

        // I/O externo (Replicado) resolvido antes da transação de escrita.
        $recommendationStudents = [];
        foreach ($recommendations as $index => $recommendation) {
            $recommendationStudents[$index] = Student::getFromReplicadoByCodpes($recommendation['codpes']);
        }

        return DB::transaction(function () use ($requisition, $data, $actor, $activities, $recommendations, $scholarships, $recommendationStudents) {
            $requisition->loadMissing(['activities', 'recommendations.student', 'others_scholarships']);
            $before = $this->snapshot($requisition);

            $requisition->activities()->sync(
                collect($activities)->map(fn (string $description) => Activity::firstOrCreate(['description' => $description])->id)->all()
            );

            $requisition->recommendations()->delete();
            foreach ($recommendations as $index => $recommendation) {
                $student = Student::updateOrCreate(
                    ['codpes' => $recommendation['codpes']],
                    $recommendationStudents[$index]
                );

                Recommendation::create([
                    'student_id' => $student->id,
                    'requisition_id' => $requisition->id,
                ]);
            }

            $requisition->others_scholarships()->sync(
                collect($scholarships)->map(fn ($id) => (int) $id)->all()
            );

            $requisition->update([
                'requested_number' => $data['requested_number'],
                'priority' => (string) $data['priority'],
                'comments' => array_key_exists('comments', $data) ? $data['comments'] : $requisition->comments,
            ]);

            $requisition->refresh()->load(['activities', 'recommendations.student', 'others_scholarships']);
            $this->audit->requisitionManaged($requisition, $before, $actor);

            return $requisition;
        });
    }

    /**
     * Transfere o docente responsável mantendo a solicitação ligada à turma.
     * O novo docente precisa ser do mesmo departamento da turma ou já
     * ministrar a turma.
     */
    public function transferInstructor(Requisition $requisition, int $instructorId, User $actor): Requisition
    {
        abort_unless($this->canManage($actor), 403);

        $instructor = Instructor::findOrFail($instructorId);
        $schoolclass = $requisition->schoolclass;

        $sameDepartment = (int) $instructor->department_id === (int) $schoolclass->department_id;
        $alreadyTeaches = $schoolclass->isInstructor($instructor->codpes);

        if (! $sameDepartment && ! $alreadyTeaches) {
            throw ValidationException::withMessages([
                'instructor_id' => 'O docente deve pertencer ao departamento da turma.',
            ]);
        }

        return DB::transaction(function () use ($requisition, $instructor, $schoolclass, $actor) {
            $requisition->loadMissing('schoolclass');
            $before = $this->snapshot($requisition);

            $requisition->instructor_id = $instructor->id;
            $requisition->save();

            if (! $schoolclass->isInstructor($instructor->codpes)) {
                $schoolclass->instructors()->attach($instructor->id);
            }

            $this->audit->requisitionManaged($requisition->refresh(), $before, $actor);

            return $requisition;
        });
    }

    /**
     * @return array{allowed: bool, reason: string|null}
     */
    public function delete(Requisition $requisition, User $actor): array
    {
        abort_unless($this->canManage($actor), 403);

        $decision = $this->guard->canDelete($requisition);

        if (! $decision['allowed']) {
            return ['allowed' => false, 'reason' => $decision['reason']];
        }

        DB::transaction(function () use ($requisition) {
            $requisition->activities()->detach();
            $requisition->others_scholarships()->detach();
            $this->audit->emptyRecordDeleted($requisition);
            $requisition->delete();
        });

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Requisition $requisition): array
    {
        return [
            'instructor_id' => $requisition->instructor_id,
            'school_class_id' => $requisition->school_class_id,
            'requested_number' => $requisition->requested_number,
            'priority' => $requisition->priority,
            'comments' => $requisition->comments,
            'activities' => $requisition->activities()->pluck('description')->sort()->values()->all(),
            'recommendations' => $requisition->recommendations()->with('student')->get()->pluck('student.codpes')->filter()->values()->all(),
            'scholarships' => $requisition->others_scholarships()->pluck('scholarships.id')->sort()->values()->all(),
        ];
    }
}
