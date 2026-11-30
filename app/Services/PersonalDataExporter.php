<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Exportação estruturada dos dados pessoais do titular autenticado
 * (DOS-012 / INV-009 / RGN-013 / CTN-018).
 *
 * A montagem parte exclusivamente do `codpes` do usuário autenticado. Dados
 * de terceiros que aparecem em estruturas compartilhadas (solicitações,
 * indicações, bolsas, autoria docente e trilha de auditoria) são substituídos
 * pelo marcador de mascaramento antes da serialização. Identificadores do
 * próprio titular permanecem íntegros para viabilizar o direito de acesso.
 *
 * A leitura usa o query builder para manter o contrato de exportação estável
 * mesmo quando modelos legados não declaram propriedades/relações ao Larastan.
 */
class PersonalDataExporter
{
    private const ENROLLMENT_MORPH = 'App\\Models\\Enrollment';

    private const REQUISITION_MORPH = 'App\\Models\\Requisition';

    /**
     * @var array<int, array<string, mixed>|null>
     */
    private array $schoolClassCache = [];

    /**
     * @var array<int, array<string, mixed>|null>
     */
    private array $schoolTermCache = [];

    /**
     * @var array<string, array<string, mixed>|null>
     */
    private array $requisitionCache = [];

    public function __construct(private PiiAnonymizer $anonymizer)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $this->schoolClassCache = [];
        $this->schoolTermCache = [];
        $this->requisitionCache = [];

        $codpes = trim((string) $user->getAttribute('codpes'));

        $student = $codpes !== ''
            ? DB::table('students')->where('codpes', $codpes)->first()
            : null;

        $instructor = $codpes !== ''
            ? DB::table('instructors')
                ->leftJoin('departments', 'departments.id', '=', 'instructors.department_id')
                ->select(
                    'instructors.*',
                    'departments.codset as department_codset',
                    'departments.nomabvset as department_sigla',
                    'departments.nomset as department_nome'
                )
                ->where('instructors.codpes', $codpes)
                ->first()
            : null;

        $ownValues = $this->ownValues($user, $student, $instructor);

        $selections = $student
            ? DB::table('selections')
                ->where('student_id', $student->id)
                ->orderBy('id')
                ->get()
            : collect();

        return [
            'gerado_em' => now()->toIso8601String(),
            'aviso' => 'Exportação dos dados pessoais do titular autenticado. '
                .'Identificadores de terceiros são substituídos por "'
                .$this->anonymizer->mask().'".',
            'titular' => $this->titularData($user, $student, $instructor),
            'inscricoes' => $student ? $this->enrollmentsData($student) : [],
            'selecoes' => $selections
                ->map(fn (object $selection): array => $this->selectionData($selection, $instructor, $ownValues))
                ->values()
                ->all(),
            'frequencias' => $student ? $this->frequenciesData($student, $ownValues) : [],
            'cursos' => $student ? $this->coursesData($student) : [],
            'historicos_escolares' => $student ? $this->schoolRecordsData($student) : [],
            'atestados' => $student
                ? $this->certificatesData($user, $student, $instructor, $ownValues, $selections)
                : [],
            'comunicacoes' => $this->outboxData($user),
            'recomendacoes_recebidas' => $student
                ? $this->receivedRecommendationsData($student, $instructor, $ownValues)
                : [],
            'requisicoes_proprias' => $instructor
                ? $this->ownRequisitionsData($instructor, $ownValues)
                : [],
            'trilha_auditoria' => $this->auditData($user, $student, $instructor, $selections, $ownValues),
            'compartilhamentos' => $this->processors(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function titularData(User $user, ?object $student, ?object $instructor): array
    {
        return [
            'usuario' => [
                'id' => $user->getKey(),
                'codpes' => (string) $user->getAttribute('codpes'),
                'nome' => $user->getAttribute('name'),
                'nome_social' => $user->getAttribute('nome_social'),
                'email' => $user->getAttribute('email'),
                'papeis' => $user->getRoleNames()->values()->all(),
                'criado_em' => $this->iso($user->getAttribute('created_at')),
                'atualizado_em' => $this->iso($user->getAttribute('updated_at')),
            ],
            'aluno' => $student ? [
                'codpes' => (string) $student->codpes,
                'nome' => $student->nompes,
                'nome_social' => $student->nome_social,
                'email' => $student->codema,
                'criado_em' => $this->iso($student->created_at ?? null),
                'atualizado_em' => $this->iso($student->updated_at ?? null),
            ] : null,
            'docente' => $instructor ? [
                'codpes' => (string) $instructor->codpes,
                'nome' => $instructor->nompes,
                'nome_social' => $instructor->nome_social,
                'email' => $instructor->codema,
                'departamento' => $instructor->department_codset !== null ? [
                    'codset' => $instructor->department_codset,
                    'sigla' => $instructor->department_sigla,
                    'nome' => $instructor->department_nome,
                ] : null,
                'criado_em' => $this->iso($instructor->created_at ?? null),
                'atualizado_em' => $this->iso($instructor->updated_at ?? null),
            ] : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function enrollmentsData(object $student): array
    {
        $enrollments = DB::table('enrollments')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get();

        $scholarships = $this->scholarshipsFor(
            self::ENROLLMENT_MORPH,
            $enrollments->pluck('id')->map(fn ($id): int => (int) $id)->all()
        );

        return $enrollments
            ->map(fn (object $enrollment): array => [
                'id' => (int) $enrollment->id,
                'turma' => $this->schoolClassData($enrollment->school_class_id),
                'voluntario' => (bool) $enrollment->voluntario,
                'disponibilidade_diurno' => (bool) $enrollment->disponibilidade_diurno,
                'disponibilidade_noturno' => (bool) $enrollment->disponibilidade_noturno,
                'preferencia_horario' => $enrollment->preferencia_horario,
                'observacoes' => $enrollment->observacoes,
                'bolsas' => $scholarships[(int) $enrollment->id] ?? [],
                'criado_em' => $this->iso($enrollment->created_at ?? null),
                'atualizado_em' => $this->iso($enrollment->updated_at ?? null),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<string, mixed>
     */
    private function selectionData(object $selection, ?object $ownInstructor, array $ownValues): array
    {
        return [
            'id' => (int) $selection->id,
            'situacao' => $selection->sitatl,
            'motivo_desligamento' => $selection->motdes,
            'motivo_sem_inscricao' => $selection->motivo_sem_inscricao,
            'data_fim_vinculo' => $selection->dtafimvin,
            'confirmada_em' => $this->iso($selection->confirmed_at ?? null),
            'recusada_em' => $this->iso($selection->declined_at ?? null),
            'confirmacao_enviada_em' => $this->iso($selection->confirm_sent_at ?? null),
            'selecionado_sem_inscricao' => (bool) $selection->selecionado_sem_inscricao,
            'turma' => $this->schoolClassData($selection->school_class_id),
            'solicitacao_vinculada' => $this->requisitionData(
                $selection->requisition_id !== null ? (int) $selection->requisition_id : null,
                $ownInstructor,
                $ownValues
            ),
        ];
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<string, mixed>|null
     */
    private function requisitionData(?int $id, ?object $ownInstructor, array $ownValues): ?array
    {
        if ($id === null || $id <= 0) {
            return null;
        }

        $cacheKey = $id.':'.($ownInstructor ? (int) $ownInstructor->id : '0');

        if (array_key_exists($cacheKey, $this->requisitionCache)) {
            return $this->requisitionCache[$cacheKey];
        }

        $requisition = DB::table('requisitions')->where('id', $id)->first();

        if (! $requisition) {
            return $this->requisitionCache[$cacheKey] = null;
        }

        $isOwn = $ownInstructor !== null
            && (int) $requisition->instructor_id === (int) $ownInstructor->id;

        $instructor = DB::table('instructors')
            ->where('id', $requisition->instructor_id)
            ->first();

        $activities = DB::table('activity_requisition')
            ->join('activities', 'activities.id', '=', 'activity_requisition.activity_id')
            ->where('activity_requisition.requisition_id', $id)
            ->orderBy('activities.id')
            ->pluck('activities.description')
            ->values()
            ->all();

        $scholarships = $this->scholarshipsFor(self::REQUISITION_MORPH, [$id])[$id] ?? [];

        $recommendations = DB::table('recommendations')
            ->leftJoin('students', 'students.id', '=', 'recommendations.student_id')
            ->where('recommendations.requisition_id', $id)
            ->orderBy('recommendations.id')
            ->get([
                'recommendations.id',
                'students.codpes',
                'students.nompes',
                'students.nome_social',
            ])
            ->map(fn (object $recommendation): array => [
                'aluno' => $this->ownValueOrMask(
                    $this->displayName($recommendation),
                    $ownValues
                ),
                'codpes' => $this->ownValueOrMask(
                    $recommendation->codpes ?? null,
                    $ownValues
                ),
            ])
            ->values()
            ->all();

        return $this->requisitionCache[$cacheKey] = [
            'id' => (int) $requisition->id,
            'turma' => $this->schoolClassData($requisition->school_class_id),
            'numero_solicitado' => (int) $requisition->requested_number,
            'prioridade' => (string) $requisition->priority,
            'atividades' => $activities,
            'comentarios' => $isOwn
                ? $requisition->comments
                : $this->maskText($requisition->comments),
            'docente_responsavel' => $this->instructorData($instructor, $ownValues),
            'bolsas' => $isOwn
                ? $scholarships
                : array_map(fn (): string => $this->anonymizer->mask(), $scholarships),
            'indicacoes' => $recommendations,
        ];
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<int, array<string, mixed>>
     */
    private function frequenciesData(object $student, array $ownValues): array
    {
        return DB::table('frequencies')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->map(fn (object $frequency): array => [
                'id' => (int) $frequency->id,
                'turma' => $this->schoolClassData($frequency->school_class_id),
                'mes' => (int) $frequency->month,
                'ano' => $frequency->year !== null ? (int) $frequency->year : null,
                'registrado' => (bool) $frequency->registered,
                'registrado_em' => $this->iso($frequency->registered_at ?? null),
                'responsavel' => [
                    'codpes' => $this->ownValueOrMask($frequency->actor_codpes ?? null, $ownValues),
                    'nome' => $this->ownValueOrMask($frequency->actor_name ?? null, $ownValues),
                    'papel' => $this->ownValueOrMask($frequency->actor_role ?? null, $ownValues),
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function coursesData(object $student): array
    {
        return DB::table('courses')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->map(fn (object $course): array => [
                'id' => (int) $course->id,
                'curso' => $course->nomcur,
                'universidade' => $course->nomund,
                'sigla_universidade' => $course->sglund,
                'periodo' => $this->schoolTermData($course->schoolterm_id),
                'criado_em' => $this->iso($course->created_at ?? null),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schoolRecordsData(object $student): array
    {
        return DB::table('school_records')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->map(fn (object $record): array => [
                'id' => (int) $record->id,
                'arquivo' => $record->file_path,
                'periodo' => $this->schoolTermData($record->schoolterm_id),
                'criado_em' => $this->iso($record->created_at ?? null),
                'atualizado_em' => $this->iso($record->updated_at ?? null),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $ownValues
     * @param  \Illuminate\Support\Collection<int, object>  $selections
     * @return array<int, array<string, mixed>>
     */
    private function certificatesData(
        User $user,
        object $student,
        ?object $ownInstructor,
        array $ownValues,
        $selections
    ): array {
        $selectionIds = $selections
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return DB::table('certificate_requests')
            ->where(function ($query) use ($student, $selectionIds): void {
                $query->where('requested_codpes', (string) $student->codpes);

                if ($selectionIds !== []) {
                    $query->orWhereIn('selection_id', $selectionIds);
                }
            })
            ->orderBy('id')
            ->get()
            ->map(function (object $certificate) use ($user, $ownInstructor, $ownValues): array {
                $isOwnInstructor = $ownInstructor !== null
                    && (int) $certificate->instructor_id === (int) $ownInstructor->id;

                $isOwnRequester = (int) $certificate->requested_by_user_id === (int) $user->getKey();

                return [
                    'id' => (int) $certificate->id,
                    'protocolo' => $certificate->protocol,
                    'status' => $certificate->status,
                    'solicitado_em' => $this->iso($certificate->requested_at ?? null),
                    'periodo' => $this->schoolTermData($certificate->school_term_id),
                    'docente_responsavel' => [
                        'nome' => $isOwnInstructor
                            ? $certificate->instructor_name_snapshot
                            : $this->anonymizer->mask(),
                        'papel' => $isOwnInstructor
                            ? $certificate->instructor_role_snapshot
                            : $this->anonymizer->mask(),
                    ],
                    'solicitante' => $isOwnRequester
                        ? 'titular'
                        : $this->anonymizer->mask(),
                    'codpes_solicitado' => $this->ownValueOrMask(
                        $certificate->requested_codpes ?? null,
                        $ownValues
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function outboxData(User $user): array
    {
        $email = (string) $user->getAttribute('email');

        if ($email === '') {
            return [];
        }

        return DB::table('mail_outbox')
            ->where('recipient', $email)
            ->orderBy('id')
            ->limit((int) config('privacy.dsar_max_rows', 1000))
            ->get()
            ->map(fn (object $outbox): array => [
                'mailable' => class_basename((string) $outbox->mailable),
                'status' => $outbox->status,
                'tentativas' => (int) $outbox->attempts,
                'enviado_em' => $this->iso($outbox->sent_at ?? null),
                'criado_em' => $this->iso($outbox->created_at ?? null),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<int, array<string, mixed>>
     */
    private function receivedRecommendationsData(
        object $student,
        ?object $ownInstructor,
        array $ownValues
    ): array {
        return DB::table('recommendations')
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->map(fn (object $recommendation): array => [
                'id' => (int) $recommendation->id,
                'solicitacao' => $this->requisitionData(
                    $recommendation->requisition_id !== null ? (int) $recommendation->requisition_id : null,
                    $ownInstructor,
                    $ownValues
                ),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<int, array<string, mixed>>
     */
    private function ownRequisitionsData(object $instructor, array $ownValues): array
    {
        return DB::table('requisitions')
            ->where('instructor_id', $instructor->id)
            ->orderBy('id')
            ->get()
            ->map(fn (object $requisition): ?array => $this->requisitionData(
                (int) $requisition->id,
                $instructor,
                $ownValues
            ))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Exporta apenas eventos ligados às seleções/identidade do próprio
     * titular e mascara PII de terceiros em `before`/`after`.
     *
     * @param  array<int, string>  $ownValues
     * @param  \Illuminate\Support\Collection<int, object>  $selections
     * @return array<int, array<string, mixed>>
     */
    private function auditData(
        User $user,
        ?object $student,
        ?object $instructor,
        $selections,
        array $ownValues
    ): array {
        $selectionIds = $selections
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $ownEntities = [[User::class, (int) $user->getKey()]];

        if ($student) {
            $ownEntities[] = ['App\\Models\\Student', (int) $student->id];
        }

        if ($instructor) {
            $ownEntities[] = ['App\\Models\\Instructor', (int) $instructor->id];
        }

        return DB::table('audit_logs')
            ->where(function ($query) use ($selectionIds, $ownEntities): void {
                if ($selectionIds !== []) {
                    $query->where(function ($inner) use ($selectionIds): void {
                        $inner->where('entity_type', 'App\\Models\\Selection')
                            ->whereIn('entity_id', $selectionIds);
                    });
                }

                foreach ($ownEntities as [$type, $id]) {
                    $query->orWhere(function ($inner) use ($type, $id): void {
                        $inner->where('entity_type', $type)->where('entity_id', $id);
                    });
                }
            })
            ->orderBy('id')
            ->limit((int) config('privacy.dsar_max_rows', 1000))
            ->get()
            ->map(fn (object $log): array => [
                'id' => (int) $log->id,
                'acao' => $log->action,
                'entidade' => class_basename((string) $log->entity_type),
                'entidade_id' => $log->entity_id,
                'ator' => $this->ownValueOrMask($log->actor_codpes ?? null, $ownValues),
                'criado_em' => $this->iso($log->created_at ?? null),
                'antes' => $this->scrubAuditPayload($this->decodeJson($log->before ?? null), $ownValues),
                'depois' => $this->scrubAuditPayload($this->decodeJson($log->after ?? null), $ownValues),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function processors(): array
    {
        return [
            'SenhaÚnica USP' => [
                'finalidade' => 'Autenticação e identidade institucional (OAuth).',
                'dados' => 'codpes, nome, e-mail e vínculo.',
                'dpa' => 'Instrumento institucional da USP; inventário em DPV-007.',
            ],
            'Replicado USP' => [
                'finalidade' => 'Consulta de alunos, docentes, turmas e vínculos.',
                'dados' => 'Dados acadêmicos e funcionais consultados por chave.',
                'dpa' => 'Sistema interno da USP; inventário em DPV-007.',
            ],
            'SMTP institucional' => [
                'finalidade' => 'Envio de convocações, confirmações e atestados.',
                'dados' => 'Nome, codpes, e-mail e conteúdo da comunicação.',
                'dpa' => 'Contrato do provedor deve ser anexado ao inventário (DPV-007).',
            ],
            'Sentry/GlitchTip' => [
                'finalidade' => 'Observabilidade e tratamento de erros.',
                'dados' => 'Metadados de erro com PII removida por scrubber.',
                'dpa' => 'Contrato e localização de processamento a registrar (DPV-007).',
            ],
            'laravel-queue-monitor' => [
                'finalidade' => 'Monitoramento de jobs internos.',
                'dados' => 'Metadados de execução; sem PII material.',
                'dpa' => 'Componente interno; inventário em DPV-007.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function schoolClassData(mixed $id): ?array
    {
        if ($id === null || (int) $id <= 0) {
            return null;
        }

        $key = (int) $id;

        if (array_key_exists($key, $this->schoolClassCache)) {
            return $this->schoolClassCache[$key];
        }

        $row = DB::table('school_classes')
            ->leftJoin('school_terms', 'school_terms.id', '=', 'school_classes.school_term_id')
            ->leftJoin('departments', 'departments.id', '=', 'school_classes.department_id')
            ->where('school_classes.id', $key)
            ->first([
                'school_classes.id',
                'school_classes.codtur',
                'school_classes.coddis',
                'school_classes.nomdis',
                'school_classes.tiptur',
                'school_terms.id as term_id',
                'school_terms.year as term_year',
                'school_terms.period as term_period',
                'school_terms.status as term_status',
                'departments.nomabvset as department_sigla',
            ]);

        if (! $row) {
            return $this->schoolClassCache[$key] = null;
        }

        return $this->schoolClassCache[$key] = [
            'id' => (int) $row->id,
            'codtur' => $row->codtur,
            'coddis' => $row->coddis,
            'nomdis' => $row->nomdis,
            'tiptur' => $row->tiptur,
            'departamento' => $row->department_sigla,
            'periodo' => $row->term_id !== null ? [
                'id' => (int) $row->term_id,
                'ano' => $row->term_year !== null ? (int) $row->term_year : null,
                'periodo' => $row->term_period,
                'status' => $row->term_status,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function schoolTermData(mixed $id): ?array
    {
        if ($id === null || (int) $id <= 0) {
            return null;
        }

        $key = (int) $id;

        if (array_key_exists($key, $this->schoolTermCache)) {
            return $this->schoolTermCache[$key];
        }

        $row = DB::table('school_terms')->where('id', $key)->first(['id', 'year', 'period', 'status']);

        if (! $row) {
            return $this->schoolTermCache[$key] = null;
        }

        return $this->schoolTermCache[$key] = [
            'id' => (int) $row->id,
            'ano' => $row->year !== null ? (int) $row->year : null,
            'periodo' => $row->period,
            'status' => $row->status,
        ];
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, array<int, string>>
     */
    private function scholarshipsFor(string $morphType, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('model_has_scholarships')
            ->join('scholarships', 'scholarships.id', '=', 'model_has_scholarships.scholarship_id')
            ->where('model_has_scholarships.model_type', $morphType)
            ->whereIn('model_has_scholarships.model_id', $ids)
            ->orderBy('scholarships.name')
            ->get(['model_has_scholarships.model_id', 'scholarships.name'])
            ->groupBy(fn (object $row): int => (int) $row->model_id)
            ->map(fn ($group): array => $group->pluck('name')->values()->all())
            ->all();
    }

    /**
     * @param  array<int, string>  $ownValues
     * @return array<string, mixed>|null
     */
    private function instructorData(?object $instructor, array $ownValues): ?array
    {
        if (! $instructor) {
            return null;
        }

        return [
            'codpes' => $this->ownValueOrMask($instructor->codpes ?? null, $ownValues),
            'nome' => $this->ownValueOrMask($this->displayName($instructor), $ownValues),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function ownValues(User $user, ?object $student, ?object $instructor): array
    {
        $values = [
            $user->getAttribute('codpes'),
            $user->getAttribute('email'),
            $user->getAttribute('name'),
            $user->getAttribute('nome_social'),
        ];

        foreach ([$student, $instructor] as $person) {
            if (! $person) {
                continue;
            }

            $values[] = $person->codpes ?? null;
            $values[] = $person->codema ?? null;
            $values[] = $person->nompes ?? null;
            $values[] = $person->nome_social ?? null;
        }

        $normalized = array_map(
            static fn ($value): string => trim((string) $value),
            $values
        );

        return array_values(array_unique(array_filter(
            $normalized,
            static fn (string $value): bool => $value !== ''
        )));
    }

    /**
     * @param  array<int, string>  $ownValues
     */
    private function ownValueOrMask(mixed $value, array $ownValues): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return in_array(trim((string) $value), $ownValues, true)
            ? $value
            : $this->anonymizer->mask();
    }

    private function maskText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        return $this->anonymizer->mask();
    }

    private function displayName(object $person): ?string
    {
        $social = $person->nome_social ?? null;

        return $social !== null && $social !== ''
            ? (string) $social
            : (isset($person->nompes) ? (string) $person->nompes : null);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<int, string>  $ownValues
     * @return array<string, mixed>|null
     */
    private function scrubAuditPayload(?array $payload, array $ownValues): ?array
    {
        if ($payload === null) {
            return null;
        }

        $scrubbed = [];

        foreach ($payload as $key => $value) {
            if ($this->isCollectionKey($key)) {
                $scrubbed[$key] = $this->maskCollection($value, $ownValues);

                continue;
            }

            if ($this->isIdentityKey($key)) {
                $scrubbed[$key] = $this->maskIdentity($value, $ownValues);

                continue;
            }

            $scrubbed[$key] = is_array($value)
                ? $this->scrubAuditPayload($value, $ownValues)
                : $value;
        }

        return $scrubbed;
    }

    /**
     * @param  array<int, string>  $ownValues
     */
    private function maskCollection(mixed $value, array $ownValues): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(
                    fn ($item): mixed => $this->maskCollectionItem($item, $ownValues),
                    $value
                );
            }

            return $this->scrubAuditPayload($value, $ownValues);
        }

        return $this->maskIdentity($value, $ownValues);
    }

    /**
     * @param  array<int, string>  $ownValues
     */
    private function maskCollectionItem(mixed $item, array $ownValues): mixed
    {
        if (is_array($item)) {
            return $this->scrubAuditPayload($item, $ownValues);
        }

        if (is_bool($item) || $item === null) {
            return $item;
        }

        return $this->ownValueOrMask($item, $ownValues);
    }

    /**
     * @param  array<int, string>  $ownValues
     */
    private function maskIdentity(mixed $value, array $ownValues): mixed
    {
        if (is_array($value)) {
            return $this->scrubAuditPayload($value, $ownValues);
        }

        if ($value === null || is_bool($value)) {
            return $value;
        }

        return $this->ownValueOrMask($value, $ownValues);
    }

    private function isIdentityKey(string $key): bool
    {
        return preg_match(
            '/codpes|nompes|nome_social|codema|e-?mail|recipient|subject|motdes|observa|comment|reason|justification|actor_codpes|instructor_name_snapshot|instructor_role_snapshot|student_id|instructor_id|requested_by_user_id|actor_id|^name$/i',
            $key
        ) === 1;
    }

    private function isCollectionKey(string $key): bool
    {
        return in_array(
            $key,
            ['recommendations', 'students', 'student', 'instructor', 'participants', 'bolsas', 'scholarships'],
            true
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return Carbon::parse((string) $value)->toIso8601String();
    }
}
