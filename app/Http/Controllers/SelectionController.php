<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSelectionRequest;
use App\Http\Requests\UpdateSelectionRequest;
use App\Http\Requests\SelectUnenrolledSelectionRequest;
use App\Http\Requests\IndexSelectionEnrollmentRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use App\Models\Selection;
use App\Models\Instructor;
use App\Models\Requisition;
use App\Models\SchoolTerm;
use App\Models\SchoolClass;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\Frequency;
use App\Models\Course;
use App\Enums\SelectionStatus;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use App\Services\DepartmentScope;
use App\Services\EnrollmentEligibility;
use App\Services\RequisitionResolver;
use App\Services\SchoolTermLocator;
use App\Services\SelectionConfirmationService;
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
    public function index()
    {
        if(!Gate::allows('Selecionar monitor')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo com status em aberto.');
            return back();
        }

        if(Auth::user()->hasRole(['Secretaria', 'Administrador', 'Presidente de Comissão'])){
            $solicitacoes = Requisition::whereHas('schoolclass', function($q) use($schoolterm){
                return $q->whereBelongsTo($schoolterm);})->get()->sortBy('schoolclass.department.nomabvset');
        }elseif(Auth::user()->hasRole('Membro Comissão')){
            $docente = Instructor::where(['codpes'=>Auth::user()->codpes])->first();

            $departamento = $docente->department;

            $solicitacoes = Requisition::whereHas('schoolclass', function($q) use($departamento, $schoolterm){
                return $q->whereBelongsTo($departamento)->whereBelongsTo($schoolterm);})->get();
        }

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

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo com status em aberto.');
            return back();
        }

        $this->authorizeDepartment($inscricao->schoolclass);

        if($inscricao->student->selections()
                              ->whereHas('schoolclass', function ($query) use ($schoolterm) { return $query->whereBelongsTo($schoolterm); })
                              ->whereIn('sitatl', SelectionStatus::activeValues())
                              ->where('school_class_id', '!=', $inscricao->schoolclass->id)->exists()){
            Session::flash('alert-warning', 'Aluno já foi eleito monitor de outra turma.');
            return back();
        }

        // Re-seleção destrutiva é proibida: se já existe monitoria vigente nesta
        // turma, bloqueia sem apagar seleção/frequências/avaliações (DEC-03).
        if($inscricao->student->selections()
                              ->where('school_class_id', $inscricao->school_class_id)
                              ->whereIn('sitatl', SelectionStatus::activeValues())
                              ->exists()){
            Session::flash('alert-warning', 'Aluno já possui monitoria vigente nesta turma. Use Desligar ou aguarde a confirmação.');
            return back();
        }

        $course = Course::getCourseFromReplicado($inscricao->student, $inscricao->schoolclass->schoolterm);

        $requisition = app(RequisitionResolver::class)->forSelection(
            $inscricao->schoolclass,
            Auth::user(),
            $validated['requisition_id'] ?? null
        );

        // 3. Escrever somente dentro de transação (sem limpeza destrutiva)
        DB::transaction(function () use ($inscricao, $validated, $course, $requisition) {
            $validated['student_id'] = $inscricao->student_id;
            $validated['school_class_id'] = $inscricao->school_class_id;
            $validated['school_term_id'] = $inscricao->schoolclass->school_term_id;
            $validated['requisition_id'] = $requisition->id;
            $validated['codpescad'] = Auth::user()->codpes;
            $validated['sitatl'] = SelectionStatus::AguardandoConfirmacao->value;
            $validated['selecionado_sem_inscricao'] = 0;

            if($course){
                Course::updateOrCreate(["student_id"=>$validated['student_id'],"schoolterm_id"=>$inscricao->schoolclass->schoolterm->id],$course);
            }

            $selecao = Selection::firstOrCreate($validated);
            app(AuditLogger::class)->selectionCreated($selecao, Auth::user());
        });

        return back();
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
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateSelectionRequest  $request
     * @param  \App\Models\Selection  $selection
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateSelectionRequest $request, Selection $selection)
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

        $hasPresence = Frequency::whereBelongsTo($selection->student)->whereBelongsTo($selection->schoolclass)->where("registered", true)->exists();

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
            Frequency::whereBelongsTo($selection->student)->whereBelongsTo($selection->schoolclass)->delete();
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
            'requisition.instructor',
            'requisition.activities',
            'requisition.recommendations.student',
            'requisition.others_scholarships',
            'instructors',
        ])->findOrFail($schoolclass->id);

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
                [$turma->requisition?->id ?? 0]
            )
            ->orderBy('students.nompes');

        $pending = (clone $query)
            ->whereHas('selection', fn ($query) => $query->where('sitatl', SelectionStatus::AguardandoConfirmacao->value))
            ->count();

        $inscricoes = $query->paginate(20)->withQueryString();

        return view('selections.enrollments', compact(['turma', 'inscricoes', 'schoolterm', 'pending']));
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

        $requisition = app(RequisitionResolver::class)->forSelection(
            $schoolclass,
            Auth::user(),
            $validated['requisition_id'] ?? null
        );

        DB::transaction(function () use ($validated, $schoolclass, $requisition) {
            $estudante = Student::updateOrCreate(["codpes"=>$validated["codpes"]],Student::getFromReplicadoByCodpes($validated['codpes']));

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
            unset($selection['codpes'], $selection['dispensar_historico'], $selection['motivo_dispensa']);
            $selection['enrollment_id'] = $inscricao->id;
            $selection['school_term_id'] = $schoolclass->school_term_id;
            $selection['sitatl'] = SelectionStatus::AguardandoConfirmacao->value;
            $selection['selecionado_sem_inscricao'] = 1;
            $selection['motivo_sem_inscricao'] = Selection::MOTIVO_SEM_INSCRICAO;
            $selection['codpescad'] = Auth::user()->codpes;
            $selection['requisition_id'] = $requisition->id;

            $selecao = Selection::firstOrCreate($selection);
            app(AuditLogger::class)->selectionCreated($selecao, Auth::user());
        });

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
