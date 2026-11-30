<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Models\CertificateRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\InstructorEvaluation;
use App\Models\Recommendation;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\SelfEvaluation;
use App\Models\Student;
use App\Support\SelectionStatusMachine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class DeletionGuard
{
    /**
     * Avalia se o cadastro pode ser excluído fisicamente, listando as
     * dependências de histórico que bloqueiam a operação. Para identidades
     * bloqueadas por FK `RESTRICT`, retorna também a alternativa de
     * anonimização.
     *
     * @return array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>, anonymization?: array{available: bool, action: string, command: string, message: string}}
     */
    public function canDelete(Model $record): array
    {
        if ($record instanceof SchoolTerm) {
            return $this->evaluate([
                'turmas' => SchoolClass::whereBelongsTo($record)->count(),
                'monitorias (seleções)' => Selection::whereHas('schoolclass', fn ($query) => $query->whereBelongsTo($record))->count(),
                'históricos escolares' => SchoolRecord::whereBelongsTo($record, 'schoolterm')->count(),
                'registros de curso' => Course::whereBelongsTo($record, 'schoolterm')->count(),
            ]);
        }

        if ($record instanceof SchoolClass) {
            return $this->evaluate([
                'inscrições' => Enrollment::whereBelongsTo($record)->count(),
                'monitorias (seleções)' => Selection::whereBelongsTo($record)->count(),
                'solicitações docentes' => Requisition::whereBelongsTo($record)->count(),
                'frequências' => Frequency::whereBelongsTo($record)->count(),
            ]);
        }

        if ($record instanceof Student) {
            return $this->offerAnonymization($record, $this->evaluate([
                'inscrições' => Enrollment::whereBelongsTo($record)->count(),
                'monitorias (seleções)' => Selection::whereBelongsTo($record)->count(),
                'frequências' => Frequency::whereBelongsTo($record)->count(),
                'registros de curso' => Course::whereBelongsTo($record)->count(),
                'históricos escolares' => SchoolRecord::whereBelongsTo($record)->count(),
                'recomendações' => Recommendation::whereBelongsTo($record)->count(),
            ]));
        }

        if ($record instanceof Instructor) {
            // Além da solicitação atual, o docente pode constar apenas na
            // autoria congelada de seleções, avaliações e atestados. As FKs
            // desses vínculos são RESTRICT, então o guard precisa enxergá-los
            // para bloquear a exclusão antes do DELETE (RGN-008 / INV-008).
            return $this->offerAnonymization($record, $this->evaluate([
                'solicitações docentes' => Requisition::whereBelongsTo($record)->count(),
                'monitorias (seleções)' => Selection::where(function ($query) use ($record) {
                    $query->where('instructor_id', $record->getKey())
                        ->orWhereHas('requisition', fn ($relation) => $relation->whereBelongsTo($record));
                })->count(),
                'avaliações docentes' => InstructorEvaluation::where('instructor_id', $record->getKey())->count(),
                'atestados' => CertificateRequest::where('instructor_id', $record->getKey())->count(),
            ]));
        }

        if ($record instanceof Requisition) {
            return $this->evaluate([
                'monitorias (seleções)' => Selection::whereBelongsTo($record)->count(),
                'recomendações de alunos' => Recommendation::whereBelongsTo($record)->count(),
            ]);
        }

        if ($record instanceof Selection) {
            return $this->evaluateSelection($record);
        }

        return [
            'allowed' => false,
            'reason' => 'Entidade sem regra de exclusão definida.',
            'dependencies' => [],
        ];
    }

    /**
     * Avalia várias turmas em lote, evitando N+1 nas listagens paginadas.
     *
     * @return array<int, array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>}>
     */
    public function schoolClassDecisions(Collection $classes): array
    {
        $ids = $classes->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $counts = [
            'inscrições' => Enrollment::whereIn('school_class_id', $ids)
                ->selectRaw('school_class_id, count(*) as total')->groupBy('school_class_id')->pluck('total', 'school_class_id'),
            'monitorias (seleções)' => Selection::whereIn('school_class_id', $ids)
                ->selectRaw('school_class_id, count(*) as total')->groupBy('school_class_id')->pluck('total', 'school_class_id'),
            'solicitações docentes' => Requisition::whereIn('school_class_id', $ids)
                ->selectRaw('school_class_id, count(*) as total')->groupBy('school_class_id')->pluck('total', 'school_class_id'),
            'frequências' => Frequency::whereIn('school_class_id', $ids)
                ->selectRaw('school_class_id, count(*) as total')->groupBy('school_class_id')->pluck('total', 'school_class_id'),
        ];

        return $classes->mapWithKeys(function (SchoolClass $class) use ($counts) {
            return [$class->id => $this->evaluate([
                'inscrições' => (int) ($counts['inscrições'][$class->id] ?? 0),
                'monitorias (seleções)' => (int) ($counts['monitorias (seleções)'][$class->id] ?? 0),
                'solicitações docentes' => (int) ($counts['solicitações docentes'][$class->id] ?? 0),
                'frequências' => (int) ($counts['frequências'][$class->id] ?? 0),
            ])];
        })->all();
    }

    /**
     * @param  array<string, int>  $dependencies
     * @return array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>}
     */
    private function evaluate(array $dependencies): array
    {
        $present = [];
        foreach ($dependencies as $label => $count) {
            if ($count > 0) {
                $present[] = ['label' => $label, 'count' => $count];
            }
        }

        if ($present === []) {
            return ['allowed' => true, 'reason' => null, 'dependencies' => []];
        }

        $reason = 'Exclusão bloqueada: existem registros de histórico vinculados ('
            . implode(', ', array_map(fn (array $item) => "{$item['label']}: {$item['count']}", $present))
            . ').';

        return ['allowed' => false, 'reason' => $reason, 'dependencies' => $present];
    }

    /**
     * Quando o hard delete é bloqueado por FK `restrictOnDelete`, o guard
     * oferece a anonimização in-place como alternativa (DOS-012 / INV-009 /
     * RGN-013). A identidade nunca é apagada: nome, codpes, e-mail e nome
     * social são substituídos pelo job de expurgo, preservando agregados.
     *
     * @param  array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>}  $decision
     * @return array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>, anonymization?: array{available: bool, action: string, command: string, message: string}}
     */
    private function offerAnonymization(Model $record, array $decision): array
    {
        if ($decision['allowed'] || ! $this->supportsAnonymization($record)) {
            return $decision;
        }

        $message = 'Alternativa: anonimizar os dados pessoais de forma irreversível (monitoria:purge-personal-data), preservando o histórico e as referências.';

        $decision['anonymization'] = [
            'available' => true,
            'action' => 'anonymize',
            'command' => 'monitoria:purge-personal-data',
            'message' => $message,
        ];

        $decision['reason'] = trim(((string) $decision['reason']).' '.$message);

        return $decision;
    }

    private function supportsAnonymization(Model $record): bool
    {
        return $record instanceof Student || $record instanceof Instructor;
    }

    /**
     * @return array{allowed: bool, reason: string|null, dependencies: array<int, array{label: string, count: int}>}
     */
    private function evaluateSelection(Selection $selection): array
    {
        $status = $selection->status_enum;

        if ($status !== SelectionStatus::AguardandoConfirmacao || ! SelectionStatusMachine::canPreterir($status)) {
            return [
                'allowed' => false,
                'reason' => 'Somente monitorias em Aguardando Confirmação podem ser preteridas.',
                'dependencies' => [],
            ];
        }

        return $this->evaluate([
            'frequências' => Frequency::where('selection_id', $selection->getKey())
                ->where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->count(),
            'autoavaliação' => SelfEvaluation::whereBelongsTo($selection)->count(),
            'avaliação do docente' => InstructorEvaluation::whereBelongsTo($selection)->count(),
        ]);
    }
}
