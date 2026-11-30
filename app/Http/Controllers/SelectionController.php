<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSelectionRequest;
use App\Http\Requests\SelectUnenrolledSelectionRequest;
use App\Http\Requests\IndexSelectionEnrollmentRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use App\Models\Selection;use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolTerm;
use App\Models\SchoolClass;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\Frequency;
use App\Models\Course;
use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use App\Services\DepartmentScope;
use App\Services\EnrollmentEligibility;
use App\Services\RequisitionResolver;
use App\Services\SchoolTermLocator;
use App\Services\SelectionConfirmationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Session;

class SelectionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if(!Gate::allows('Selecionar monitor')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo com status em aberto.');
            return back();
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        $query = Requisition::query();

        if(Auth::user()->hasRole(['Secretaria', 'Administrador', 'Presidente de Comissão'])){
            $query->whereHas('schoolclass', function($q) use($schoolterm){
                return $q->whereBelongsTo($schoolterm);});
        }elseif(Auth::user()->hasRole('Membro Comissão')){
            $departmentId = DepartmentScope::departmentIdFor(Auth::user());

            if ($departmentId === null) {
                // Membro sem vínculo de Instructor enxerga lista vazia, sem erro.
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('schoolclass', function($q) use($departmentId, $schoolterm){
                    return $q->where('department_id', $departmentId)->whereBelongsTo($schoolterm);});
            }
        }

        if($search){
            $query->whereHas('schoolclass', function($q) use($search){
                $q->where(function($q) use ($search){
                    $q->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            });
        }

        $solicitacoes = $query
            ->orderBy(
                SchoolClass::query()
                    ->join('departments', 'departments.id', '=', 'school_classes.department_id')
                    ->select('departments.nomabvset')
                    ->whereColumn('school_classes.id', 'requisitions.school_class_id')
            )
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view('selections.index', compact(['solicitacoes','schoolterm']));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreSelectionRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreSelectionRequest $request)
    {
        // 1. Autorizar
        if(!Gate::allows('Selecionar monitor')){
            abort(403);
        }

        // 2. Validar pré-condições (nenhuma escrita antes daqui)
        $validated = $request->validated();

        $inscricao = Enrollment::with(['student', 'schoolclass.department', 'schoolclass.schoolterm'])
            ->findOrFail($validated['enrollment_id']);

        $this->authorizeDepartment($inscricao->schoolclass);

        // O período da eleição é o da turma da inscrição; o resolvedor canônico
        // define qual período está vigente para a etapa de seleção.
        $term = $inscricao->schoolclass->schoolterm
            ?? app(SchoolTermLocator::class)->forPeriodoId($inscricao->schoolclass->school_term_id);

        $openTerm = app(SchoolTermLocator::class)->forStage('selecao');

        $motivoExcecao = trim((string) ($validated['motivo_excecao'] ?? ''));
        $podeUsarExcecao = Auth::user()->hasRole(['Secretaria', 'Administrador']);
        $periodoEncerrado = $term?->status_enum === SchoolTermStatus::Encerrado;

        $pertenceAoPeriodoVigente = $term !== null
            && $openTerm !== null
            && ! $periodoEncerrado
            && (int) $term->getKey() === (int) $openTerm->getKey();

        $excecaoAplicada = false;

        if (! $pertenceAoPeriodoVigente) {
            // A exceção exige explicitamente o papel, independentemente de o
            // usuário deter o gate "Selecionar monitor" (Presidente/Membro
            // também o detêm e não podem usar a exceção).
            if ($periodoEncerrado && $podeUsarExcecao && $motivoExcecao !== '') {
                $excecaoAplicada = true;
            } else {
                Session::flash('alert-warning', $this->electionBlockedMessage($term, $periodoEncerrado, $podeUsarExcecao));
                return back();
            }
        }

        // I/O externo (Replicado) antes da transação de escrita.
        $course = Course::getCourseFromReplicado($inscricao->student, $term);

        $resolver = app(RequisitionResolver::class);

        $requisition = $resolver->forSelection(
            $inscricao->schoolclass,
            Auth::user(),
            $validated['requisition_id'] ?? null
        );

        // A cota é a meta informativa da solicitação de referência da turma
        // (maior prioridade; empate pela mais recente), independentemente da
        // solicitação escolhida explicitamente para o vínculo.
        $reference = $resolver->referenceFor($inscricao->schoolclass) ?? $requisition;
        $hasMultipleRequisitions = Requisition::whereBelongsTo($inscricao->schoolclass)->count() > 1;
        $justificativaCota = trim((string) ($validated['justificativa_cota'] ?? ''));

        try {
            // 3. Escrever somente dentro de transação. A turma, a inscrição e o
            // aluno são bloqueados antes das checagens exists(), da cota e da
            // eleição, serializando submissões concorrentes.
            DB::transaction(function () use ($inscricao, $course, $requisition, $reference, $hasMultipleRequisitions, $justificativaCota, $term, $excecaoAplicada, $motivoExcecao) {
                $studentId = (int) $inscricao->student_id;
                $classId = (int) $inscricao->school_class_id;
                $termId = (int) $inscricao->schoolclass->school_term_id;

                // Âncora por turma: serializa eleições concorrentes da mesma
                // turma antes de qualquer leitura consistente da cota. Sob
                // REPEATABLE READ o read view é criado no primeiro SELECT
                // consistente, já depois deste lock, garantindo que a contagem
                // enxergue as seleções commitadas pela transação anterior
                // (RGN-011 / CTN-014).
                SchoolClass::whereKey($classId)->lockForUpdate()->firstOrFail();

                Enrollment::whereKey($inscricao->getKey())->lockForUpdate()->firstOrFail();
                Student::whereKey($studentId)->lockForUpdate()->firstOrFail();

                if(Selection::query()
                              ->where('student_id', $studentId)
                              ->where('school_term_id', $termId)
                              ->whereIn('sitatl', SelectionStatus::activeValues())
                              ->where('school_class_id', '!=', $classId)->exists()){
                    throw ValidationException::withMessages([
                        'selection' => 'Aluno já foi eleito monitor de outra turma.',
                    ]);
                }

                // Re-seleção destrutiva é proibida: se já existe monitoria vigente nesta
                // turma, bloqueia sem apagar seleção/frequências/avaliações (DEC-03).
                if(Selection::query()
                              ->where('student_id', $studentId)
                              ->where('school_class_id', $classId)
                              ->whereIn('sitatl', SelectionStatus::activeValues())
                              ->exists()){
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
                    'codpescad' => Auth::user()->codpes,
                    'sitatl' => SelectionStatus::AguardandoConfirmacao->value,
                    'confirm_sent_at' => null,
                    'confirmed_at' => null,
                    'declined_at' => null,
                ];

                // Chave lógica (student_id, school_class_id, school_term_id):
                // reaproveita a linha existente sem duplicar. Registros históricos
                // finais (Desligado/Concluído) permanecem intactos para a
                // reposição prevista na RGN-004.
                $selecao = Selection::findByElectionKey($studentId, $classId, $termId, true);

                if ($selecao && ! in_array($selecao->status_enum, [SelectionStatus::Desligado, SelectionStatus::Concluido], true)) {
                    $selecao->fill($attributes);
                    $selecao->save();
                } else {
                    $selecao = Selection::create($attributes);
                }

                if($course){
                    Course::updateOrCreate(["student_id"=>$studentId,"schoolterm_id"=>$termId],$course);
                }

                if ($excecaoAplicada && $term) {
                    app(AuditLogger::class)->selectionExceptionUsed($selecao, $term, $motivoExcecao, Auth::user());
                }

                if ($hasMultipleRequisitions || $exceededQuota || (int) $requisition->getKey() !== (int) $reference->getKey()) {
                    app(AuditLogger::class)->selectionReferenceRequisition(
                        $selecao,
                        $reference,
                        $occupied,
                        $exceededQuota,
                        $justificativaCota !== '' ? $justificativaCota : null,
                        Auth::user()
                    );
                }

                app(AuditLogger::class)->selectionCreated($selecao, Auth::user());
            });
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            Session::flash('alert-warning', 'Já existe uma monitoria para este aluno, turma e período. Atualize a página e confira a seleção existente.');
            return back();
        }

        return back();
    }

    /**
     * Conta as seleções que ocupam vaga na turma/período: aguardando
     * confirmação, ativas e concluídas. Recusadas e desligadas liberam a cota
     * (RGN-017 / RGN-004).
     */
    private function occupiedSelectionsCount(int $schoolClassId, int $schoolTermId): int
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

    private function isDuplicateKey(QueryException $e): bool
    {
        return $e->getCode() === '23000'
            && (str_contains($e->getMessage(), 'Duplicate entry') || ($e->errorInfo[1] ?? null) === 1062);
    }

    private function electionBlockedMessage(?SchoolTerm $term, bool $periodoEncerrado, bool $podeUsarExcecao): string
    {
        if (! $term) {
            return 'Eleição não permitida: não foi possível identificar o período letivo da turma.';
        }

        $periodo = $term->period.' de '.$term->year;

        if ($periodoEncerrado) {
            if (! $podeUsarExcecao) {
                return "Eleição não permitida: o período {$periodo} encontra-se Encerrado. "
                    .'A exceção é restrita à Secretaria ou Administrador.';
            }

            return "Eleição não permitida: o período {$periodo} encontra-se Encerrado. "
                .'Informe o motivo da exceção.';
        }

        return "Eleição não permitida: o período {$periodo} não é o período vigente para seleção.";
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Selection  $selection
     * @return \Illuminate\Http\Response
     */
    public function show(Selection $selection)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Selection  $selection
     * @return \Illuminate\Http\Response
     */
    public function edit(Selection $selection)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Selection  $selection
     * @return \Illuminate\Http\Response
     */
    public function destroy(Selection $selection, DeletionGuard $guard)
    {
        if(!Gate::allows('Preterir monitor')){
            abort(403);
        }

        $isSecretariaAdminPresidente = Auth::user()->hasRole(['Secretaria', 'Administrador','Presidente de Comissão']);

        if($isSecretariaAdminPresidente){
            $authorized = true;
        }elseif(Auth::user()->hasRole('Membro Comissão')){
            $docente = Instructor::where(['codpes'=>Auth::user()->codpes])->first();
            $authorized = DepartmentScope::sameDepartmentId($selection->schoolclass->department_id, $docente?->department_id);
        }else{
            $authorized = false;
        }

        if(!$authorized){
            abort(403);
        }

        $hasPresence = Frequency::where('selection_id', $selection->id)
            ->whereBelongsTo($selection->student)
            ->whereBelongsTo($selection->schoolclass)
            ->where("registered", true)
            ->exists();

        if($hasPresence){
            Session::flash('alert-warning', 'Não é possível preterir o aluno, pois existe registro de presença na monitoria. Efetue o desligamento do aluno no menu Monitores.');
            return back();
        }

        $decision = $guard->canDelete($selection);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($selection) {
            Frequency::where('selection_id', $selection->id)
                ->whereBelongsTo($selection->student)
                ->whereBelongsTo($selection->schoolclass)
                ->delete();
            app(AuditLogger::class)->selectionPreterided($selection);
            $selection->delete();
        });

        Session::flash('alert-success', 'Monitoria preterida e registrada na auditoria.');
        return back();
    }

    public function enrollments(IndexSelectionEnrollmentRequest $request, SchoolClass $schoolclass)
    {
        if(!Gate::allows('Selecionar monitor')){
            abort(403);
        }

        $turma = SchoolClass::with([
            'department',
            'requisitions.instructor',
            'requisitions.activities',
            'requisitions.recommendations.student',
            'requisitions.others_scholarships',
            'instructors',
        ])->findOrFail($schoolclass->id);

        $user = Auth::user();

        // INV-003/RGN-012: Membro de Comissão lê inscrições apenas do próprio
        // departamento. Docente vinculado à turma continua autorizado.
        if (! DepartmentScope::isGlobalReader($user)
            && ! $turma->isInstructor($user->codpes)
            && ! DepartmentScope::allowsRead($user, $turma->department_id)) {
            app(AuditLogger::class)->accessDenied(
                SchoolClass::class,
                $turma->getKey(),
                [
                    'route' => 'selections.enrollments',
                    'department_id' => $turma->department_id,
                    'viewer_department_id' => DepartmentScope::departmentIdFor($user),
                ],
                $user
            );

            abort(403);
        }

        $canViewSensitive = DepartmentScope::canViewSensitive($user, $turma);

        // Leitura explícita da relação 1:N: a referência é a de maior
        // prioridade e, no empate, a mais recente (RGN-011). A relação
        // singular é mantida apenas como compatibilidade da view.
        $referenceRequisition = $turma->requisitions->first();
        $turma->setRelation('requisition', $referenceRequisition);

        $requestedNumber = (int) ($referenceRequisition->requested_number ?? 0);
        $occupiedCount = $this->occupiedSelectionsCount((int) $turma->id, (int) $turma->school_term_id);
        $cotaExcedida = $requestedNumber > 0 && $occupiedCount >= $requestedNumber;

        $schoolterm = app(SchoolTermLocator::class)->forStage('inscricao');
        $search = $request->validated()['search'] ?? null;

        $query = Enrollment::query()
            ->where('enrollments.school_class_id', $turma->id)
            ->with([
                'student.schoolrecords',
                'student.selections.schoolclass',
                'selection',
                'others_scholarships',
            ])
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->select('enrollments.*')
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('students.nompes', 'like', '%'.$search.'%')
                        ->orWhere('students.nome_social', 'like', '%'.$search.'%')
                        ->orWhere('students.codpes', 'like', $search.'%')
                        ->orWhere('students.codema', 'like', '%'.$search.'%');
                });
            })
            ->orderByRaw(
                'case when exists (select 1 from selections s where s.enrollment_id = enrollments.id) then 1 else 0 end'
            )
            ->orderByRaw(
                'case when exists (select 1 from selections s where s.student_id = enrollments.student_id and s.school_term_id = ?) then 0 else 1 end',
                [$schoolterm?->id ?? 0]
            )
            ->orderByRaw(
                'case when exists (select 1 from recommendations r where r.student_id = enrollments.student_id and r.requisition_id = ?) then 0 else 1 end',
                [$referenceRequisition?->getKey() ?? 0]
            )
            ->orderBy('students.nompes');

        $pending = (clone $query)
            ->whereHas('selection', fn ($query) => $query->where('sitatl', SelectionStatus::AguardandoConfirmacao->value))
            ->count();

        $inscricoes = $query->paginate(20)->withQueryString();

        return view('selections.enrollments', compact([
            'turma',
            'inscricoes',
            'schoolterm',
            'pending',
            'referenceRequisition',
            'requestedNumber',
            'occupiedCount',
            'cotaExcedida',
            'canViewSensitive',
        ]));
    }

    public function selectUnenrolled(SelectUnenrolledSelectionRequest $request){
        $validated = $request->validated();

        $schoolclass = SchoolClass::with('department')->findOrFail($validated['school_class_id']);

        // Autorização antes de qualquer escrita (inclusive Student::updateOrCreate).
        $this->authorizeDepartment($schoolclass);

        $estudante = Student::where('codpes', $validated['codpes'])->first();

        if($estudante && Enrollment::where(['school_class_id'=>$validated['school_class_id'],
                             'student_id'=>$estudante->id])->exists()){
            Session::flash('alert-warning', 'O aluno já está inscrito nesta turma, caso ele não 
                esteja na lista de inscritos, entrar em contato com a Secretaria de Monitoria');
            return back();
        }elseif($estudante && $estudante->hasSelectionInOpenSchoolTerm()){
            Session::flash('alert-warning', 'Este aluno já foi eleito monitor da turma ' . 
                $estudante->getSelectionFromOpenSchoolTerm()->schoolclass->codtur . ' da disciplina ' .
                $estudante->getSelectionFromOpenSchoolTerm()->schoolclass->coddis);
            return back();
        }elseif(!$estudante){
            Session::flash('alert-warning', 'Este aluno não subiu o histórico escolar no período letivo virgente');
            return back();
        }

        $historyTerm = app(SchoolTermLocator::class)->forStage('inscricao') ?? $schoolclass->schoolterm;

        try {
            app(EnrollmentEligibility::class)->assertHasSchoolRecord(
                $estudante,
                $historyTerm,
                (bool) ($validated['dispensar_historico'] ?? false),
                $validated['motivo_dispensa'] ?? null,
                Auth::user()
            );
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        }

        $resolver = app(RequisitionResolver::class);

        $requisition = $resolver->forSelection(
            $schoolclass,
            Auth::user(),
            $validated['requisition_id'] ?? null
        );

        $reference = $resolver->referenceFor($schoolclass) ?? $requisition;
        $hasMultipleRequisitions = Requisition::whereBelongsTo($schoolclass)->count() > 1;
        $justificativaCota = trim((string) ($validated['justificativa_cota'] ?? ''));

        // I/O externo (Replicado) resolvido antes da transação de escrita.
        $studentData = Student::getFromReplicadoByCodpes($validated['codpes']);

        try {
            DB::transaction(function () use ($validated, $schoolclass, $requisition, $reference, $hasMultipleRequisitions, $justificativaCota, $studentData) {
                $classId = (int) $schoolclass->getKey();
                $termId = (int) $schoolclass->school_term_id;

                // Âncora por turma (ver store): serializa a contagem e a
                // inserção de eleições concorrentes na mesma turma antes de
                // qualquer leitura consistente da cota (RGN-011 / CTN-014).
                SchoolClass::whereKey($classId)->lockForUpdate()->firstOrFail();

                $estudante = Student::updateOrCreate(["codpes"=>$validated["codpes"]],$studentData);
                Student::whereKey($estudante->getKey())->lockForUpdate()->firstOrFail();

                [$occupied, $exceededQuota] = $this->assertQuota(
                    $classId,
                    $termId,
                    (int) $reference->requested_number,
                    $justificativaCota
                );

                $inscricao = Enrollment::create([
                    'student_id'=>$estudante->id,
                    'school_class_id' => $validated['school_class_id'],
                    'disponibilidade_diurno' => 0,
                    'disponibilidade_noturno' => 0,
                    'voluntario' => 0,
                    'observacoes' => 'Eleição feita sem inscrição por ' . Auth::user()->name,
                    'preferencia_horario' => 'Indiferente',
                ]);

                $selection = $validated;
                $selection['student_id'] = $estudante->id;
                unset($selection['codpes'], $selection['dispensar_historico'], $selection['motivo_dispensa'], $selection['justificativa_cota']);
                $selection['enrollment_id'] = $inscricao->id;
                $selection['school_term_id'] = $schoolclass->school_term_id;
                $selection['sitatl'] = SelectionStatus::AguardandoConfirmacao->value;
                $selection['selecionado_sem_inscricao'] = 1;
                $selection['motivo_sem_inscricao'] = Selection::MOTIVO_SEM_INSCRICAO;
                $selection['codpescad'] = Auth::user()->codpes;
                $selection['requisition_id'] = $requisition->id;

                // Chave lógica da eleição: se já existe monitoria vigente para
                // aluno/turma/período, reutiliza a linha (sem duplicar). Estados
                // finais permanecem históricos e admitem novo registro.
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
                        Auth::user()
                    );
                }

                app(AuditLogger::class)->selectionCreated($selecao, Auth::user());
            });
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            Session::flash('alert-warning', 'Este aluno já possui monitoria vigente nesta turma e período.');
            return back();
        }

        return back();
    }

    public function confirmShow(Selection $selection)
    {
        app(SelectionConfirmationService::class)->authorize($selection, Auth::user());

        return view('selections.confirm', compact('selection'));
    }

    public function confirmStore(Selection $selection)
    {
        try {
            app(SelectionConfirmationService::class)->confirm($selection, Auth::user());
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        }

        Session::flash('alert-success', 'Vaga de monitoria confirmada com sucesso.');
        return redirect('/');
    }

    public function decline(Selection $selection)
    {
        try {
            app(SelectionConfirmationService::class)->decline($selection, Auth::user());
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        }

        Session::flash('alert-info', 'Vaga de monitoria recusada. Você está liberado para novas seleções.');
        return redirect('/');
    }

    /**
     * Autoriza a atuação sobre a turma por departamento, antes de qualquer
     * escrita. Secretaria/Admin/Presidente atuam em qualquer departamento;
     * Membro Comissão apenas no próprio.
     */
    private function authorizeDepartment(SchoolClass $schoolclass): void
    {
        $user = Auth::user();

        if($user->hasRole(['Secretaria', 'Administrador', 'Presidente de Comissão'])){
            return;
        }

        if($user->hasRole('Membro Comissão')){
            $docente = Instructor::where('codpes', $user->codpes)->first();

            if(DepartmentScope::sameDepartmentId($schoolclass->department_id, $docente?->department_id)){
                return;
            }
        }

        abort(403);
    }
}
