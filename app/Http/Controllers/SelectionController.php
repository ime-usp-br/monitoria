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
use App\Services\SelectionManagementService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            // 3. A escrita de `selections` é centralizada no
            // SelectionManagementService (dono único da tabela). A turma, a
            // inscrição e o aluno são bloqueados dentro do serviço, antes das
            // checagens exists(), da cota e da eleição (RGN-011 / CTN-014).
            app(SelectionManagementService::class)->electFromEnrollment(
                $inscricao,
                $course,
                $requisition,
                $reference,
                $hasMultipleRequisitions,
                $justificativaCota,
                $term,
                $excecaoAplicada,
                $motivoExcecao,
                Auth::user()
            );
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

        app(SelectionManagementService::class)->preterir($selection);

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
        $occupiedCount = app(SelectionManagementService::class)
            ->occupiedSelectionsCount((int) $turma->id, (int) $turma->school_term_id);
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

        // I/O externo (Replicado) resolvido antes da transação de escrita
        // (DTC-003): a transação fica restrita às escritas.
        $studentData = Student::getFromReplicadoByCodpes($validated['codpes']);

        try {
            // Dispensa e escrita da seleção na mesma transação (CTN-005 /
            // DTC-013): se a eleição falhar, a auditoria da dispensa também é
            // revertida e não resta efeito parcial.
            DB::transaction(function () use (
                $estudante,
                $historyTerm,
                $validated,
                $schoolclass,
                $studentData
            ) {
                app(EnrollmentEligibility::class)->assertHasSchoolRecord(
                    $estudante,
                    $historyTerm,
                    (bool) ($validated['dispensar_historico'] ?? false),
                    $validated['motivo_dispensa'] ?? null,
                    Auth::user()
                );

                $resolver = app(RequisitionResolver::class);

                $requisition = $resolver->forSelection(
                    $schoolclass,
                    Auth::user(),
                    $validated['requisition_id'] ?? null
                );

                $reference = $resolver->referenceFor($schoolclass) ?? $requisition;
                $hasMultipleRequisitions = Requisition::whereBelongsTo($schoolclass)->count() > 1;
                $justificativaCota = trim((string) ($validated['justificativa_cota'] ?? ''));

                // A escrita de `selections`/`enrollments` fica nos respectivos
                // serviços donos de cada tabela (DTC-012 / DOS-023).
                app(SelectionManagementService::class)->electWithoutEnrollment(
                    $schoolclass,
                    $validated,
                    $requisition,
                    $reference,
                    $hasMultipleRequisitions,
                    $justificativaCota,
                    $studentData,
                    Auth::user()
                );
            });
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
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
