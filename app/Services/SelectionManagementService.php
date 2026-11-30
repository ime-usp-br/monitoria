<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscipline;
use App\Models\Frequency;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dono único de escrita da tabela `selections` nos fluxos críticos de seleção.
 *
 * O controlador resolve autorização, período vigente, cota e I/O externo antes
 * de chamar o serviço; aqui ficam apenas as mutações de `selections` e da
 * frequência associada ao preterimento (DTC-012 / DOS-023).
 */
class SelectionManagementService
{
    public function __construct(private EnrollmentManagementService $enrollments)
    {
    }

    /**
     * Conta as seleções que ocupam vaga na turma/período: aguardando
     * confirmação, ativas e concluídas. Recusadas e desligadas liberam a cota
     * (RGN-017 / RGN-004).
     */
    public function occupiedSelectionsCount(int $schoolClassId, int $schoolTermId): int
    {
        return Selection::query()
            ->where('school_class_id', $schoolClassId)
            ->where('school_term_id', $schoolTermId)
            ->whereIn('sitatl', [
                SelectionStatus::AguardandoConfirmacao->value,
                SelectionStatus::Ativo->value,
                SelectionStatus::Concluido->value,
            ])
            ->count();
    }

    /**
     * Eleição a partir de uma inscrição existente.
     *
     * @param  array<string, mixed>|null  $course
     */
    public function electFromEnrollment(
        Enrollment $inscricao,
        ?array $course,
        Requisition $requisition,
        Requisition $reference,
        bool $hasMultipleRequisitions,
        string $justificativaCota,
        ?SchoolTerm $term,
        bool $excecaoAplicada,
        string $motivoExcecao,
        User $actor
    ): Selection {
        return DB::transaction(function () use (
            $inscricao,
            $course,
            $requisition,
            $reference,
            $hasMultipleRequisitions,
            $justificativaCota,
            $term,
            $excecaoAplicada,
            $motivoExcecao,
            $actor
        ) {
            $studentId = (int) $inscricao->student_id;
            $classId = (int) $inscricao->school_class_id;
            $termId = (int) $inscricao->schoolclass->school_term_id;

            // Âncora por turma: serializa eleições concorrentes da mesma turma
            // antes de qualquer leitura consistente da cota (RGN-011 / CTN-014).
            SchoolClass::whereKey($classId)->lockForUpdate()->firstOrFail();

            Enrollment::whereKey($inscricao->getKey())->lockForUpdate()->firstOrFail();
            Student::whereKey($studentId)->lockForUpdate()->firstOrFail();

            if (Selection::query()
                          ->where('student_id', $studentId)
                          ->where('school_term_id', $termId)
                          ->whereIn('sitatl', SelectionStatus::activeValues())
                          ->where('school_class_id', '!=', $classId)->exists()) {
                throw ValidationException::withMessages([
                    'selection' => 'Aluno já foi eleito monitor de outra turma.',
                ]);
            }

            if (Selection::query()
                          ->where('student_id', $studentId)
                          ->where('school_class_id', $classId)
                          ->whereIn('sitatl', SelectionStatus::activeValues())
                          ->exists()) {
                throw ValidationException::withMessages([
                    'selection' => 'Aluno já possui monitoria vigente nesta turma. Use Desligar ou aguarde a confirmação.',
                ]);
            }

            [$occupied, $exceededQuota] = $this->assertQuota(
                $classId,
                $termId,
                (int) $reference->requested_number,
                $justificativaCota
            );

            $attributes = [
                'student_id' => $studentId,
                'school_class_id' => $classId,
                'school_term_id' => $termId,
                'enrollment_id' => $inscricao->getKey(),
                'requisition_id' => $requisition->id,
                'selecionado_sem_inscricao' => 0,
                'motivo_sem_inscricao' => null,
                'codpescad' => $actor->codpes,
                'sitatl' => SelectionStatus::AguardandoConfirmacao->value,
                'confirm_sent_at' => null,
                'confirmed_at' => null,
                'declined_at' => null,
            ];

            $selecao = Selection::findByElectionKey($studentId, $classId, $termId, true);

            if ($selecao && ! in_array($selecao->status_enum, [SelectionStatus::Desligado, SelectionStatus::Concluido], true)) {
                $selecao->fill($attributes);
                $selecao->save();
            } else {
                $selecao = Selection::create($attributes);
            }

            if ($course) {
                Course::updateOrCreate(["student_id" => $studentId, "schoolterm_id" => $termId], $course);
            }

            if ($excecaoAplicada && $term) {
                app(AuditLogger::class)->selectionExceptionUsed($selecao, $term, $motivoExcecao, $actor);
            }

            if ($hasMultipleRequisitions || $exceededQuota || (int) $requisition->getKey() !== (int) $reference->getKey()) {
                app(AuditLogger::class)->selectionReferenceRequisition(
                    $selecao,
                    $reference,
                    $occupied,
                    $exceededQuota,
                    $justificativaCota !== '' ? $justificativaCota : null,
                    $actor
                );
            }

            app(AuditLogger::class)->selectionCreated($selecao, $actor);

            return $selecao;
        });
    }

    /**
     * Eleição de aluno sem inscrição prévia (cria a inscrição automática).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $studentData
     */
    public function electWithoutEnrollment(
        SchoolClass $schoolclass,
        array $validated,
        Requisition $requisition,
        Requisition $reference,
        bool $hasMultipleRequisitions,
        string $justificativaCota,
        array $studentData,
        User $actor
    ): Selection {
        return DB::transaction(function () use (
            $schoolclass,
            $validated,
            $requisition,
            $reference,
            $hasMultipleRequisitions,
            $justificativaCota,
            $studentData,
            $actor
        ) {
            $classId = (int) $schoolclass->getKey();
            $termId = (int) $schoolclass->school_term_id;

            // Âncora por turma (ver electFromEnrollment).
            SchoolClass::whereKey($classId)->lockForUpdate()->firstOrFail();

            $estudante = Student::updateOrCreate(["codpes" => $validated["codpes"]], $studentData);
            Student::whereKey($estudante->getKey())->lockForUpdate()->firstOrFail();

            [$occupied, $exceededQuota] = $this->assertQuota(
                $classId,
                $termId,
                (int) $reference->requested_number,
                $justificativaCota
            );

            $inscricao = $this->enrollments->createElectionEnrollment($estudante, $schoolclass, $actor->name);

            $selection = $validated;
            $selection['student_id'] = $estudante->id;
            unset($selection['codpes'], $selection['dispensar_historico'], $selection['motivo_dispensa'], $selection['justificativa_cota']);
            $selection['enrollment_id'] = $inscricao->id;
            $selection['school_term_id'] = $schoolclass->school_term_id;
            $selection['sitatl'] = SelectionStatus::AguardandoConfirmacao->value;
            $selection['selecionado_sem_inscricao'] = 1;
            $selection['motivo_sem_inscricao'] = Selection::MOTIVO_SEM_INSCRICAO;
            $selection['codpescad'] = $actor->codpes;
            $selection['requisition_id'] = $requisition->id;

            $selecao = Selection::findByElectionKey(
                (int) $estudante->id,
                (int) $validated['school_class_id'],
                (int) $schoolclass->school_term_id,
                true
            );

            if ($selecao !== null && $selecao->isVigente()) {
                $selecao->fill($selection);
                $selecao->save();
            } else {
                $selecao = Selection::create($selection);
            }

            if ($hasMultipleRequisitions || $exceededQuota || (int) $requisition->getKey() !== (int) $reference->getKey()) {
                app(AuditLogger::class)->selectionReferenceRequisition(
                    $selecao,
                    $reference,
                    $occupied,
                    $exceededQuota,
                    $justificativaCota !== '' ? $justificativaCota : null,
                    $actor
                );
            }

            app(AuditLogger::class)->selectionCreated($selecao, $actor);

            return $selecao;
        });
    }

    /**
     * Preterimento: remove frequências e a seleção, com auditoria.
     */
    public function preterir(Selection $selection): void
    {
        DB::transaction(function () use ($selection) {
            Frequency::where('selection_id', $selection->id)
                ->whereBelongsTo($selection->student)
                ->whereBelongsTo($selection->schoolclass)
                ->delete();

            app(AuditLogger::class)->selectionPreterided($selection);
            $selection->delete();
        });
    }

    /**
     * Desligamento de monitor: grava o estado `Desligado`, o motivo e a data
     * de fim, podando apenas os meses futuros ainda não registrados do vínculo
     * (RGN-004 / FIS-001 / FIS-002). Toda a mutação de `selections` passa por
     * aqui, mantendo um único dono de escrita da tabela (DTC-012).
     */
    public function dismiss(Selection $selection, string $motdes, User $actor): void
    {
        DB::transaction(function () use ($selection, $motdes, $actor) {
            Frequency::where('selection_id', $selection->id)
                ->where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('registered', false)
                ->where('month', '>', (int) now()->month)
                ->delete();

            $selection->sitatl = SelectionStatus::Desligado->value;
            $selection->motdes = $motdes;
            $selection->dtafimvin = now()->format('d/m/Y');
            $selection->save();

            app(AuditLogger::class)->selectionDismissed($selection, $actor);
        });
    }

    /**
     * Converte todas as seleções `Ativo` do período em `Concluído`, com
     * auditoria por seleção (RGN-002 / CTN-002 / CTN-003). Deve ser executado
     * na mesma transação da mudança de estado do período.
     *
     * @return int quantidade de seleções concluídas
     */
    public function concludeActiveSelections(SchoolTerm $term): int
    {
        $selections = Selection::whereHas('schoolclass', function ($query) use ($term) {
            $query->whereBelongsTo($term);
        })
            ->where('sitatl', SelectionStatus::Ativo->value)
            ->lockForUpdate()
            ->get();

        $concluded = 0;

        foreach ($selections as $selection) {
            $before = $selection->getAttributes();
            $selection->sitatl = SelectionStatus::Concluido->value;
            $selection->save();

            app(AuditLogger::class)->selectionConcluded($selection, $before);

            $concluded++;
        }

        return $concluded;
    }

    public function markConfirmed(Selection $selection, User $actor): Selection
    {
        $selection->sitatl = SelectionStatus::Ativo->value;
        $selection->confirmed_at = now();
        $selection->save();

        app(AuditLogger::class)->selectionConfirmed($selection, $actor);

        return $selection;
    }

    public function markDeclined(Selection $selection, User $actor): Selection
    {
        $selection->sitatl = SelectionStatus::Recusado->value;
        $selection->declined_at = now();
        $selection->save();

        // A recusa libera o limite sem apagar a inscrição nem o histórico da
        // seleção (RGN-017 / CTN-024).
        EnrollmentDiscipline::releaseForRecusal((int) $selection->enrollment_id);

        app(AuditLogger::class)->selectionRefused($selection, $actor);

        return $selection;
    }

    public function markConfirmSent(Selection $selection): Selection
    {
        $selection->confirm_sent_at = now();
        $selection->save();

        return $selection;
    }

    /**
     * Valida a meta informativa: exceder o número solicitado é permitido,
     * porém exige justificativa registrada (RGN-011 / CTN-014).
     *
     * @return array{0: int, 1: bool} [ocupadas antes da eleição, excedeu a cota]
     */
    private function assertQuota(int $schoolClassId, int $schoolTermId, int $requestedNumber, string $justification): array
    {
        $occupied = $this->occupiedSelectionsCount($schoolClassId, $schoolTermId);
        $exceeded = $requestedNumber > 0 && ($occupied + 1) > $requestedNumber;

        if ($exceeded && $justification === '') {
            throw ValidationException::withMessages([
                'justificativa_cota' => "Cota informativa excedida: a turma já possui {$occupied} monitor(es) "
                    ."para {$requestedNumber} solicitado(s). Informe a justificativa para eleger acima da cota.",
            ]);
        }

        return [$occupied, $exceeded];
    }
}
