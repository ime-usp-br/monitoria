<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Models\AuditLog;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditLogger
{
    public const SELECTION_CREATED = 'selection.created';
    public const SELECTION_CONFIRMED = 'selection.confirmed';
    public const SELECTION_REFUSED = 'selection.refused';
    public const SELECTION_PRETERIDED = 'selection.preterided';
    public const SELECTION_DISMISSED = 'selection.dismissed';
    public const SELECTION_CONCLUDED = 'selection.concluded';
    public const SELECTION_EXCEPTION_USED = 'selection.exception_used';
    public const SELECTION_REFERENCE_REQUISITION = 'selection.reference_requisition';
    public const FREQUENCY_CHANGED = 'frequency.changed';
    public const CERTIFICATE_REQUESTED = 'certificate.requested';
    public const SCHOOL_TERM_CREATED = 'school_term.created';
    public const SCHOOL_TERM_UPDATED = 'school_term.updated';
    public const REQUISITION_CHANGED = 'requisition.changed';
    public const ROLES_CHANGED = 'user.roles_changed';
    public const EMPTY_RECORD_DELETED = 'record.deleted_empty';
    public const HISTORY_DOWNLOADED = 'history.downloaded';
    public const REPORT_DOWNLOADED = 'report.downloaded';
    public const SCHOOL_RECORD_WAIVED = 'enrollment.history_waived';
    public const SELF_EVALUATION_SUBMITTED = 'self_evaluation.submitted';
    public const INSTRUCTOR_EVALUATION_SUBMITTED = 'instructor_evaluation.submitted';
    public const EVALUATION_EDITED_AFTER_DEADLINE = 'evaluation.edited_after_deadline';
    public const ACCESS_DENIED = 'access.denied';
    public const PRIVACY_PURGED = 'privacy.purged';
    public const PERSONAL_DATA_EXPORTED = 'personal_data.exported';
    public const AUTH_LOGIN = 'auth.login';
    public const AUTH_LOGOUT = 'auth.logout';
    public const IMPERSONATION_STARTED = 'impersonation.started';
    public const IMPERSONATION_ENDED = 'impersonation.ended';
    public const IMPERSONATION_DENIED = 'impersonation.denied';
    public const AUDIT_VIEWED = 'audit.viewed';

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array{actor_id?: int|null, actor_codpes?: string|null}|null  $actorOverride
     */
    public function record(
        string $action,
        string $entityType,
        int|string|null $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?User $actor = null,
        ?array $actorOverride = null
    ): AuditLog {
        $actor ??= Auth::user();
        $context = $this->requestContext();

        if ($actorOverride !== null) {
            $actorId = $actorOverride['actor_id'] ?? null;
            $actorCodpes = (string) ($actorOverride['actor_codpes'] ?? '');
        } else {
            $actorId = $actor?->getKey();
            $actorCodpes = $actor?->codpes !== null ? (string) $actor->codpes : '';
        }

        return AuditLog::record($action, [
            'actor_id' => $actorId,
            'actor_codpes' => $actorCodpes,
            'entity_type' => $entityType,
            'entity_id' => $entityId !== null ? (int) $entityId : null,
            'before' => $before,
            'after' => $after,
            'ip' => $context['ip'],
            'user_agent' => $context['user_agent'],
        ]);
    }

    /**
     * Anonimiza a trilha acima do prazo sem apagar o evento (RGN-013 / CTN-017).
     *
     * `AuditLog` é imutável pelo ORM; a retenção usa o query builder para
     * substituir o ator e mascarar PII em `before`/`after`, preservando
     * `action`, `entity_type`, `entity_id` e a contagem de eventos.
     */
    public function anonymizeExpired(Carbon $cutoff, PiiAnonymizer $anonymizer): int
    {
        $rows = DB::table('audit_logs')
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'before', 'after']);

        $affected = 0;

        foreach ($rows as $row) {
            $before = $this->decodePayload($row->before);
            $after = $this->decodePayload($row->after);

            DB::table('audit_logs')->where('id', $row->id)->update([
                'actor_id' => null,
                'actor_codpes' => '',
                'ip' => null,
                'user_agent' => null,
                'before' => $before === null ? null : json_encode($anonymizer->scrubPayload($before)),
                'after' => $after === null ? null : json_encode($anonymizer->scrubPayload($after)),
            ]);

            $affected++;
        }

        return $affected;
    }

    /**
     * Registra o atendimento de DSAR: quem exportou, quando e quais seções
     * foram entregues (RGN-013 / CTN-018). O conteúdo exportado não é
     * copiado para a trilha.
     *
     * @param  array<int, string>  $sections
     */
    public function personalDataExported(User $user, array $sections, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::PERSONAL_DATA_EXPORTED,
            User::class,
            $user->getKey(),
            null,
            [
                'format' => 'json',
                'sections' => array_values(array_map('strval', $sections)),
            ],
            $actor ?? $user
        );
    }

    /**
     * Registra login/logout (INV-004). Durante uma impersonação o ator real
     * permanece sendo quem iniciou a sessão, e o alvo é explicitado no
     * payload — a trilha não confunde alvo com autor.
     *
     * @param  array<string, mixed>|null  $impersonation
     */
    public function authenticationEvent(string $action, User $user, ?array $impersonation = null): AuditLog
    {
        $actorOverride = null;

        if ($impersonation !== null) {
            $actorOverride = [
                'actor_id' => $impersonation['actor_id'] ?? null,
                'actor_codpes' => (string) ($impersonation['actor_codpes'] ?? ''),
            ];
        }

        return $this->record(
            $action,
            User::class,
            $user->getKey(),
            null,
            [
                'codpes' => (string) $user->codpes,
                'roles' => $user->getRoleNames()->values()->all(),
                'impersonated' => $impersonation !== null,
                'impersonation' => $impersonation === null ? null : [
                    'actor_codpes' => (string) ($impersonation['actor_codpes'] ?? ''),
                    'target_codpes' => (string) ($impersonation['target_codpes'] ?? $user->codpes),
                    'reason' => $impersonation['reason'] ?? null,
                    'expires_at' => $impersonation['expires_at'] ?? null,
                ],
            ],
            null,
            $actorOverride
        );
    }

    /**
     * Início de impersonação excepcional (RGN-015 / CTN-022).
     */
    public function impersonationStarted(
        User $actor,
        string $targetCodpes,
        string $reason,
        Carbon $expiresAt,
        ?User $target = null
    ): AuditLog {
        return $this->record(
            self::IMPERSONATION_STARTED,
            User::class,
            $target?->getKey(),
            null,
            [
                'actor_codpes' => (string) $actor->codpes,
                'target_codpes' => $targetCodpes,
                'target_id' => $target?->getKey(),
                'reason' => $reason,
                'expires_at' => $expiresAt->toIso8601String(),
                'started_at' => now()->toIso8601String(),
            ],
            $actor
        );
    }

    /**
     * Fim de impersonação excepcional (RGN-015 / CTN-022), registrando o
     * mesmo motivo, alvo e expiração do início.
     *
     * @param  array<string, mixed>  $context
     */
    public function impersonationEnded(
        ?User $actor,
        string $targetCodpes,
        array $context,
        ?User $target = null,
        string $result = 'ended'
    ): AuditLog {
        $actorCodpes = $context['actor_codpes']
            ?? ($actor !== null ? (string) $actor->codpes : '');

        return $this->record(
            self::IMPERSONATION_ENDED,
            User::class,
            $target?->getKey(),
            null,
            [
                'actor_codpes' => (string) $actorCodpes,
                'target_codpes' => $targetCodpes,
                'target_id' => $target?->getKey() ?? ($context['target_id'] ?? null),
                'reason' => $context['reason'] ?? null,
                'expires_at' => $context['expires_at'] ?? null,
                'started_at' => $context['started_at'] ?? null,
                'ended_at' => now()->toIso8601String(),
                'result' => $result,
            ],
            $actor
        );
    }

    /**
     * Tentativa de impersonação recusada (produção, alvo Administrador,
     * payload inválido). Mantém a negativa auditável.
     *
     * @param  array<string, mixed>  $context
     */
    public function impersonationDenied(
        ?User $actor,
        string $reason,
        ?string $targetCodpes = null,
        array $context = []
    ): AuditLog {
        return $this->record(
            self::IMPERSONATION_DENIED,
            User::class,
            null,
            null,
            array_merge([
                'denied' => true,
                'reason' => $reason,
                'actor_codpes' => $actor?->codpes !== null ? (string) $actor->codpes : '',
                'target_codpes' => $targetCodpes,
            ], $context),
            $actor
        );
    }

    /**
     * A leitura da própria trilha é um evento auditável (INV-004/RGN-015).
     *
     * @param  array<string, mixed>  $filters
     */
    public function auditViewed(User $actor, array $filters = []): AuditLog
    {
        return $this->record(
            self::AUDIT_VIEWED,
            User::class,
            $actor->getKey(),
            null,
            ['filters' => $filters],
            $actor
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(mixed $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Registra tentativa de leitura fora do escopo departamental (CTN-015).
     * O evento é gravado antes da resposta 403 para que a negativa seja
     * auditável sem depender do handler de exceções.
     *
     * @param  array<string, mixed>  $context
     */
    public function accessDenied(
        string $entityType,
        int|string|null $entityId = null,
        array $context = [],
        ?User $actor = null
    ): AuditLog {
        return $this->record(
            self::ACCESS_DENIED,
            $entityType,
            $entityId,
            null,
            array_merge(['denied' => true], $context),
            $actor
        );
    }

    public function selectionCreated(Selection $selection, ?User $actor = null): AuditLog
    {
        return $this->record(self::SELECTION_CREATED, Selection::class, $selection->getKey(), null, $this->selectionSnapshot($selection), $actor);
    }

    /**
     * Exceção auditada da Secretaria/Administrador para eleição em período
     * encerrado (RGN-003 / CTN-005). Registra ator, papel, motivo, período e
     * resultado da exceção.
     */
    public function selectionExceptionUsed(
        Selection $selection,
        SchoolTerm $schoolTerm,
        string $reason,
        ?User $actor = null,
        string $result = 'accepted'
    ): AuditLog {
        $roles = $actor?->getRoleNames()->values()->all() ?? [];

        return $this->record(
            self::SELECTION_EXCEPTION_USED,
            Selection::class,
            $selection->getKey(),
            null,
            [
                'reason' => $reason,
                'role' => $roles[0] ?? null,
                'roles' => $roles,
                'school_term_id' => $schoolTerm->getKey(),
                'year' => $schoolTerm->year,
                'period' => $schoolTerm->period,
                'status' => $schoolTerm->status,
                'result' => $result,
            ],
            $actor
        );
    }

    /**
     * Registra a ciência da solicitação de referência usada na eleição e, se
     * for o caso, o excedente de cota informativa com a justificativa
     * apresentada (RGN-011 / CTN-013 / CTN-014).
     */
    public function selectionReferenceRequisition(
        Selection $selection,
        Requisition $reference,
        int $occupiedBefore,
        bool $exceededQuota,
        ?string $justification = null,
        ?User $actor = null
    ): AuditLog {
        return $this->record(
            self::SELECTION_REFERENCE_REQUISITION,
            Selection::class,
            $selection->getKey(),
            null,
            [
                'requisition_id' => $reference->getKey(),
                'instructor_id' => $reference->instructor_id,
                'priority' => (int) $reference->priority,
                'requested_number' => (int) $reference->requested_number,
                'occupied_selections' => $occupiedBefore,
                'exceeded_quota' => $exceededQuota,
                'justification' => $justification,
                'acknowledged' => true,
            ],
            $actor
        );
    }

    public function selectionConfirmed(Selection $selection, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SELECTION_CONFIRMED,
            Selection::class,
            $selection->getKey(),
            ['sitatl' => SelectionStatus::AguardandoConfirmacao->value],
            $this->selectionSnapshot($selection),
            $actor
        );
    }

    public function selectionRefused(Selection $selection, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SELECTION_REFUSED,
            Selection::class,
            $selection->getKey(),
            ['sitatl' => SelectionStatus::AguardandoConfirmacao->value],
            $this->selectionSnapshot($selection),
            $actor
        );
    }

    public function selectionPreterided(Selection $selection, ?User $actor = null): AuditLog
    {
        return $this->record(self::SELECTION_PRETERIDED, Selection::class, $selection->getKey(), $this->selectionSnapshot($selection), null, $actor);
    }

    public function selectionDismissed(Selection $selection, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SELECTION_DISMISSED,
            Selection::class,
            $selection->getKey(),
            ['sitatl' => SelectionStatus::Ativo->value],
            $this->selectionSnapshot($selection),
            $actor
        );
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function selectionConcluded(Selection $selection, array $before, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SELECTION_CONCLUDED,
            Selection::class,
            $selection->getKey(),
            $this->selectionSnapshotFrom($before),
            $this->selectionSnapshot($selection),
            $actor
        );
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array{actor_id?: int|null, actor_codpes?: string|null}|null  $actorOverride
     */
    public function frequencyChanged(
        Frequency $frequency,
        array $before,
        array $after,
        ?User $actor = null,
        ?array $actorOverride = null
    ): AuditLog {
        $identity = [
            'student_id' => $frequency->student_id,
            'school_class_id' => $frequency->school_class_id,
        ];

        return $this->record(
            self::FREQUENCY_CHANGED,
            Frequency::class,
            $frequency->getKey(),
            $identity + [
                'month' => $before['month'] ?? $frequency->month,
                'registered' => $before['registered'] ?? null,
            ],
            $identity + [
                'month' => $after['month'] ?? $frequency->month,
                'registered' => $after['registered'] ?? null,
            ],
            $actor,
            $actorOverride
        );
    }

    /**
     * Histórico de retificações de frequência do monitor na turma (RGN-005).
     *
     * Retorna as alterações em ordem decrescente, com o nome do responsável
     * resolvido a partir do `actor_codpes` (docente ou conta autenticada).
     *
     * @return \Illuminate\Support\Collection<int, array{
     *     id: int,
     *     created_at: \Illuminate\Support\Carbon|null,
     *     actor_codpes: string,
     *     actor_name: string,
     *     month: int,
     *     before_registered: bool|null,
     *     after_registered: bool|null
     * }>
     */
    public function frequencyHistoryFor(int $studentId, int $schoolClassId)
    {
        $frequencyIds = Frequency::query()
            ->where('student_id', $studentId)
            ->where('school_class_id', $schoolClassId)
            ->pluck('id');

        if ($frequencyIds->isEmpty()) {
            return collect();
        }

        $logs = AuditLog::query()
            ->where('action', self::FREQUENCY_CHANGED)
            ->where('entity_type', Frequency::class)
            ->whereIn('entity_id', $frequencyIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $codpes = $logs->pluck('actor_codpes')->filter()->unique()->values()->all();
        $instructors = Instructor::query()
            ->whereIn('codpes', $codpes)
            ->get()
            ->keyBy(static fn (Instructor $instructor): string => (string) $instructor->codpes);
        $users = User::query()
            ->whereIn('codpes', $codpes)
            ->get()
            ->keyBy(static fn (User $user): string => (string) $user->codpes);

        return $logs->map(function (AuditLog $log) use ($instructors, $users): array {
            $codpes = (string) $log->actor_codpes;
            $name = $instructors->get($codpes)?->getNomeExibicaoAttribute()
                ?: $users->get($codpes)?->getNomeExibicaoAttribute()
                ?: ($codpes !== '' ? $codpes : 'Não identificado');

            return [
                'id' => (int) $log->getKey(),
                'created_at' => $log->created_at,
                'actor_codpes' => $codpes,
                'actor_name' => (string) $name,
                'month' => (int) ($log->after['month'] ?? $log->before['month'] ?? 0),
                'before_registered' => $log->before['registered'] ?? null,
                'after_registered' => $log->after['registered'] ?? null,
            ];
        });
    }

    public function certificateRequested(\App\Models\CertificateRequest $certificateRequest, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::CERTIFICATE_REQUESTED,
            \App\Models\CertificateRequest::class,
            $certificateRequest->getKey(),
            null,
            [
                'selection_id' => $certificateRequest->selection_id,
                'school_term_id' => $certificateRequest->school_term_id,
                'protocol' => $certificateRequest->protocol,
                'status' => $certificateRequest->status,
                'instructor_id' => $certificateRequest->instructor_id,
                'instructor_name_snapshot' => $certificateRequest->instructor_name_snapshot,
                'instructor_role_snapshot' => $certificateRequest->instructor_role_snapshot,
            ],
            $actor
        );
    }

    public function schoolTermCreated(SchoolTerm $schoolTerm, ?User $actor = null): AuditLog
    {
        return $this->record(self::SCHOOL_TERM_CREATED, SchoolTerm::class, $schoolTerm->getKey(), null, $this->schoolTermSnapshot($schoolTerm), $actor);
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function schoolTermUpdated(SchoolTerm $schoolTerm, array $before, ?User $actor = null): AuditLog
    {
        return $this->record(self::SCHOOL_TERM_UPDATED, SchoolTerm::class, $schoolTerm->getKey(), $this->schoolTermSnapshotFrom($before), $this->schoolTermSnapshot($schoolTerm), $actor);
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function requisitionChanged(Requisition $requisition, array $before, ?User $actor = null): AuditLog
    {
        $fields = ['instructor_id', 'school_class_id', 'requested_number', 'priority', 'comments'];

        return $this->record(
            self::REQUISITION_CHANGED,
            Requisition::class,
            $requisition->getKey(),
            Arr::only($before, $fields),
            Arr::only($requisition->getAttributes(), $fields),
            $actor
        );
    }

    /**
     * Edição/transferência completa da solicitação, incluindo atividades,
     * indicações e bolsas (DEC-12B).
     *
     * @param  array<string, mixed>  $before
     */
    public function requisitionManaged(Requisition $requisition, array $before, ?User $actor = null): AuditLog
    {
        $after = [
            'instructor_id' => $requisition->instructor_id,
            'school_class_id' => $requisition->school_class_id,
            'requested_number' => $requisition->requested_number,
            'priority' => $requisition->priority,
            'comments' => $requisition->comments,
            'activities' => $requisition->activities()->pluck('description')->sort()->values()->all(),
            'recommendations' => $requisition->recommendations()->with('student')->get()->pluck('student.codpes')->filter()->values()->all(),
            'scholarships' => $requisition->others_scholarships()->pluck('scholarships.id')->sort()->values()->all(),
        ];

        return $this->record(
            self::REQUISITION_CHANGED,
            Requisition::class,
            $requisition->getKey(),
            $before,
            $after,
            $actor
        );
    }

    /**
     * @param  array<int, string>  $before
     * @param  array<int, string>  $after
     */
    public function rolesChanged(User $target, array $before, array $after, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::ROLES_CHANGED,
            User::class,
            $target->getKey(),
            ['roles' => array_values($before)],
            ['roles' => array_values($after)],
            $actor
        );
    }

    public function emptyRecordDeleted(Model $record, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::EMPTY_RECORD_DELETED,
            $record::class,
            $record->getKey(),
            ['deleted' => false],
            ['deleted' => true],
            $actor
        );
    }

    public function schoolRecordWaived(Model $student, int|string $schoolTermId, string $reason, ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SCHOOL_RECORD_WAIVED,
            $student::class,
            $student->getKey(),
            null,
            ['school_term_id' => (int) $schoolTermId, 'reason' => $reason],
            $actor
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function historyDownloaded(Model $record, ?User $actor = null, array $meta = []): AuditLog
    {
        return $this->record(
            self::HISTORY_DOWNLOADED,
            $record::class,
            $record->getKey(),
            null,
            array_merge(['downloaded' => true], $meta),
            $actor
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function reportDownloaded(SchoolTerm $schoolTerm, ?User $actor = null, array $meta = []): AuditLog
    {
        return $this->record(
            self::REPORT_DOWNLOADED,
            SchoolTerm::class,
            $schoolTerm->getKey(),
            null,
            array_merge([
                'downloaded' => true,
                'year' => $schoolTerm->year,
                'period' => $schoolTerm->period,
                'status' => $schoolTerm->status,
            ], $meta),
            $actor
        );
    }

    public function selfEvaluationSubmitted(\App\Models\SelfEvaluation $evaluation, string $operation = 'created', ?User $actor = null): AuditLog
    {
        return $this->record(
            self::SELF_EVALUATION_SUBMITTED,
            \App\Models\SelfEvaluation::class,
            $evaluation->getKey(),
            null,
            [
                'operation' => $operation,
                'selection_id' => $evaluation->selection_id,
                'student_amount' => $evaluation->student_amount,
                'homework_amount' => $evaluation->homework_amount,
                'workload' => $evaluation->workload,
            ],
            $actor
        );
    }

    public function instructorEvaluationSubmitted(\App\Models\InstructorEvaluation $evaluation, string $operation = 'created', ?User $actor = null): AuditLog
    {
        return $this->record(
            self::INSTRUCTOR_EVALUATION_SUBMITTED,
            \App\Models\InstructorEvaluation::class,
            $evaluation->getKey(),
            null,
            [
                'operation' => $operation,
                'selection_id' => $evaluation->selection_id,
                'ease_of_contact' => $evaluation->ease_of_contact,
                'efficiency' => $evaluation->efficiency,
                'reliability' => $evaluation->reliability,
                'overall' => $evaluation->overall,
                'instructor_id' => $evaluation->instructor_id,
                'instructor_name_snapshot' => $evaluation->instructor_name_snapshot,
                'instructor_role_snapshot' => $evaluation->instructor_role_snapshot,
            ],
            $actor
        );
    }

    /**
     * Edição de avaliação fora da janela de avaliação, permitida apenas à
     * Secretaria/Administrador com justificativa (RGN-009 / CTN-011).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function evaluationEditedAfterDeadline(
        string $entityType,
        int|string|null $entityId,
        ?int $selectionId,
        string $justification,
        User $actor,
        array $before = [],
        array $after = []
    ): AuditLog {
        return $this->record(
            self::EVALUATION_EDITED_AFTER_DEADLINE,
            $entityType,
            $entityId,
            $before === [] ? null : $before,
            [
                'selection_id' => $selectionId,
                'justification' => $justification,
                'deadline_override' => true,
                'evaluation' => $after,
            ],
            $actor
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function selectionSnapshot(Selection $selection): array
    {
        return $this->selectionSnapshotFrom($selection->getAttributes());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function selectionSnapshotFrom(array $attributes): array
    {
        return Arr::only($attributes, [
            'student_id',
            'school_class_id',
            'school_term_id',
            'requisition_id',
            'selecionado_sem_inscricao',
            'motivo_sem_inscricao',
            'codpescad',
            'sitatl',
            'motdes',
            'dtafimvin',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function schoolTermSnapshot(SchoolTerm $schoolTerm): array
    {
        return $this->schoolTermSnapshotFrom($schoolTerm->getAttributes());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function schoolTermSnapshotFrom(array $attributes): array
    {
        return Arr::only($attributes, ['year', 'period', 'status', 'max_enrollments']);
    }

    /**
     * @return array{ip: string|null, user_agent: string|null}
     */
    private function requestContext(): array
    {
        if (app()->runningInConsole()) {
            return ['ip' => null, 'user_agent' => null];
        }

        $request = request();

        return [
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent() !== null
                ? Str::limit((string) $request->userAgent(), 255, '')
                : null,
        ];
    }
}
