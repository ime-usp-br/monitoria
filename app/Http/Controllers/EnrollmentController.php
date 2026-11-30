<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEnrollmentRequest;
use App\Http\Requests\UpdateEnrollmentRequest;
use App\Http\Requests\CreateEnrollmentRequest;
use App\Http\Requests\ShowAllEnrollmentRequest;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Services\EnrollmentEligibility;
use App\Services\EnrollmentManagementService;
use App\Services\DepartmentScope;
use App\Services\SchoolTermLocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Auth;
use Session;

class EnrollmentController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $locator = app(SchoolTermLocator::class);
        $schoolterm = $locator->activeWindowFor('inscricao');

        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!$schoolterm){
            Session::flash('alert-warning', $locator->forStage('inscricao')
                ? 'Período de inscrições encerrado'
                : 'Período letivo fechado');
            return redirect('/');
        }

        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->first();

        if(!$estudante->getSchoolRecordFromOpenSchoolTerm()){
            return redirect(route('schoolRecords.create'));
        }
        
        $turmas = SchoolClass::whereBelongsTo($schoolterm)->whereHas('enrollments', function($query) use ($estudante){
                    return $query->where(['student_id'=>$estudante->id]);
                })->get();
        $turmas = $turmas->merge(SchoolClass::whereBelongsTo($schoolterm)->whereDoesntHave('enrollments', function($query) use ($estudante){
                    return $query->where(['student_id'=>$estudante->id]);
                })->orderBy("coddis")->get());

        // A inscrição é lógica por disciplina: a turma que representa o
        // registro vigente aparece antes das demais turmas da mesma `coddis`.
        $currentByCoddis = $estudante->enrollments()
            ->whereHas('disciplineRecords', fn ($query) => $query
                ->where('vigente', 1)
                ->where('school_term_id', $schoolterm->id))
            ->with('schoolclass:id,coddis')
            ->get()
            ->keyBy(fn (Enrollment $enrollment) => $enrollment->schoolclass?->coddis);

        $turmas = $turmas
            ->sortBy(fn (SchoolClass $turma) => sprintf(
                '%s|%d',
                $turma->coddis,
                ($currentByCoddis->get($turma->coddis)?->school_class_id === $turma->id) ? 0 : 1
            ))
            ->values();

        return view('enrollments.index', compact(['turmas', 'estudante']));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateEnrollmentRequest $request)
    {
        $schoolterm = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!$schoolterm){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $validated = $request->validated();
        
        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->first();

        $turma = SchoolClass::find($validated['school_class_id']);

        try {
            app(EnrollmentEligibility::class)->assertWithinMaxDisciplines(
                $estudante,
                $schoolterm,
                (int) $schoolterm->max_enrollments,
                $turma?->coddis
            );
        } catch (ValidationException $e) {
            Session::flash('alert-warning', 'Você excedeu o número máximo de inscrições');
            return redirect('/enrollments');
        }

        return view('enrollments.create', compact(['turma', 'estudante', 'schoolterm']));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreEnrollmentRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreEnrollmentRequest $request)
    {
        $schoolterm = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!$schoolterm){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $validated = $request->validated();

        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->firstOrFail();
        $turma = SchoolClass::findOrFail($validated['school_class_id']);

        $scholarships = array_key_exists('scholarships', $validated) ? $validated['scholarships'] : [];
        unset($validated['scholarships']);

        if((int) $turma->school_term_id !== (int) $schoolterm->id){
            throw ValidationException::withMessages([
                'school_class_id' => 'A turma informada não pertence ao período de inscrições vigente.',
            ]);
        }

        $validated['student_id'] = $estudante->id;

        // Limite atômico (DTC-013 / CTN-024): a linha do aluno é a âncora da
        // checagem e da escrita. Duas submissões concorrentes do mesmo aluno
        // serializam o cálculo do limite e nenhuma perde atualização.
        DB::transaction(function () use ($estudante, $schoolterm, $turma, $validated, $scholarships) {
            Student::whereKey($estudante->getKey())->lockForUpdate()->firstOrFail();

            $eligibility = app(EnrollmentEligibility::class);
            $eligibility->assertHasSchoolRecord($estudante, $schoolterm);
            $eligibility->assertWithinMaxDisciplines(
                $estudante,
                $schoolterm,
                (int) $schoolterm->max_enrollments,
                $turma->coddis
            );

            app(EnrollmentManagementService::class)->createForDiscipline($validated, $schoolterm, $scholarships);
        });

        Session::flash('alert-success', 'Inscrição salva com sucesso.');
        

        return redirect('/enrollments');
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Enrollment  $enrollment
     * @return \Illuminate\Http\Response
     */
    public function show(Enrollment $enrollment)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Enrollment  $enrollment
     * @return \Illuminate\Http\Response
     */
    public function edit(Enrollment $enrollment)
    {
        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!SchoolTerm::isEnrollmentPeriod()){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $this->authorize("update", $enrollment);

        $inscricao = $enrollment;

        $estudante = $enrollment->student;

        return view('enrollments.edit', compact(['inscricao', 'estudante']));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateEnrollmentRequest  $request
     * @param  \App\Models\Enrollment  $enrollment
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateEnrollmentRequest $request, Enrollment $enrollment)
    {
        $user = Auth::user();

        if(!$user){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }

        $isManager = $user->hasAnyRole(['Secretaria', 'Administrador'])
            && $user->can('editar inscrição');

        if(!$isManager && !$user->hasRole('Aluno')){
            abort(403);
        }

        if(!$isManager && !app(SchoolTermLocator::class)->activeWindowFor('inscricao')){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }

        $this->authorize("update", $enrollment);

        // Secretaria/Admin só corrigem o caráter voluntário após a seleção;
        // os demais campos continuam pertencendo ao aluno.
        if($isManager && !$user->hasRole('Aluno')){
            app(EnrollmentManagementService::class)->setVoluntary(
                $enrollment,
                $request->has('voluntario')
                    ? $request->boolean('voluntario')
                    : (bool) $enrollment->voluntario
            );

            return back();
        }

        $validated = $request->validated();

        if(empty($validated['preferencia_horario'])){
            throw ValidationException::withMessages([
                'preferencia_horario' => 'Informe a preferência de horário.',
            ]);
        }

        $validated['voluntario'] = isset($validated['voluntario']) ? 1 : 0;

        $validated['disponibilidade_diurno'] = isset($validated['disponibilidade_diurno']) ? 1 : 0;

        $validated['disponibilidade_noturno'] = isset($validated['disponibilidade_noturno']) ? 1 : 0;

        $scholarships = array_key_exists('scholarships', $validated) ? $validated['scholarships'] : [];
        unset($validated['scholarships']);

        $schoolterm = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        app(EnrollmentEligibility::class)->assertHasSchoolRecord(
            Student::where(['codpes'=>Auth::user()->codpes])->firstOrFail(),
            $schoolterm
        );

        app(EnrollmentManagementService::class)->updateForDiscipline(
            $enrollment,
            $validated,
            $scholarships,
            $schoolterm
        );

        Session::flash('alert-success', 'Inscrição atualizada com sucesso.');
        return redirect('/enrollments');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Enrollment  $enrollment
     * @return \Illuminate\Http\Response
     */
    public function destroy(Enrollment $enrollment)
    {
        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!app(SchoolTermLocator::class)->activeWindowFor('inscricao')){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $this->authorize("delete", $enrollment);

        // Recusado libera o limite (RGN-017 / CTN-024); o histórico da seleção
        // é preservado e a exclusão de uma linha com monitoria vigente é
        // bloqueada. Nenhum caminho responde erro 500.
        $result = app(EnrollmentManagementService::class)->deleteForDiscipline($enrollment);

        if($result === EnrollmentManagementService::DELETE_BLOCKED){
            Session::flash('alert-warning', 'Você foi selecionado como monitor de uma turma dessa disciplina. 
                Caso queira desistir comunique a comissão de monitoria.');
            return back();
        }

        if($result === EnrollmentManagementService::DELETE_RELEASED){
            Session::flash('alert-warning', 'Sua inscrição foi recusada e já não consome o limite. '
                .'Você pode se inscrever novamente em outra disciplina.');
            return redirect('/enrollments');
        }

        Session::flash('alert-success', 'Inscrição removida com sucesso.');
        return redirect('/enrollments');
    }

    public function showAll(ShowAllEnrollmentRequest $request)
    {
        if(!Gate::allows('visualizar todos inscritos')){
            abort(403);
        }

        $validated = $request->validated();

        if(isset($validated['periodoId'])){
            $schoolterm = SchoolTerm::find($validated['periodoId']);
        }else{
            $schoolterm = app(SchoolTermLocator::class)->forStage('inscricao');
        }

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $user = Auth::user();
        $globalRoles = ['Presidente de Comissão', 'Vice Presidente de Comissão', 'Secretaria', 'Administrador'];
        $departmentId = null;

        if ($user->hasRole('Membro Comissão') && ! $user->hasAnyRole($globalRoles)) {
            $departmentId = DepartmentScope::instructorDepartment($user)?->getKey();

            if ($departmentId === null) {
                $alunos = Student::whereRaw('1 = 0')->paginate(20);

                return view('enrollments.showAll', compact(['alunos', 'schoolterm']));
            }
        }

        $search = $validated['search'] ?? null;

        $alunos = Student::query()
            ->whereHas("enrollments.schoolclass", function($query)use($schoolterm, $departmentId){
                $query->whereBelongsTo($schoolterm);

                if ($departmentId !== null) {
                    $query->where("department_id", $departmentId);
                }
            })
            ->with([
                'schoolrecords' => fn ($query) => $query
                    ->where('schoolterm_id', $schoolterm->id)
                    ->where('is_current', true),
                'enrollments' => fn ($query) => $query
                    ->whereHas('schoolclass', function ($query) use ($schoolterm, $departmentId) {
                        $query->whereBelongsTo($schoolterm);

                        if ($departmentId !== null) {
                            $query->where('department_id', $departmentId);
                        }
                    })
                    ->with(['schoolclass.instructors', 'others_scholarships']),
            ])
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%')
                        ->orWhere('codema', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('nompes')
            ->paginate(20)
            ->withQueryString();

        return view('enrollments.showAll', compact(['alunos', 'schoolterm']));
    }
}
