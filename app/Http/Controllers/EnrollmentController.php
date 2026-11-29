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
use App\Models\Scholarship;
use App\Models\Selection;
use App\Services\EnrollmentEligibility;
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
        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!SchoolTerm::isEnrollmentPeriod()){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }elseif(!app(SchoolTermLocator::class)->forStage('inscricao')){
            Session::flash('alert-warning', 'Período letivo fechado');
            return redirect('/');
        }elseif(app(SchoolTermLocator::class)->forStage('inscricao')->id != SchoolTerm::getSchoolTermInEnrollmentPeriod()->id){
            Session::flash('alert-warning', 'Período letivo aberto é diferente do periodo letivo com inscrições abertas, favor informar a secretaria de monitoria.');
            return redirect('/');
        }                                 

        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->first();

        if(!$estudante->getSchoolRecordFromOpenSchoolTerm()){
            return redirect(route('schoolRecords.create'));
        }
        
        $turmas = SchoolClass::whereInEnrollmentPeriod()->whereHas('enrollments', function($query) use ($estudante){
                    return $query->where(['student_id'=>$estudante->id]);
                })->get();
        $turmas = $turmas->merge(SchoolClass::whereInEnrollmentPeriod()->whereDoesntHave('enrollments', function($query) use ($estudante){
                    return $query->where(['student_id'=>$estudante->id]);
                })->orderBy("coddis")->get());

        return view('enrollments.index', compact(['turmas', 'estudante']));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateEnrollmentRequest $request)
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

        $validated = $request->validated();
        
        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->first();

        $schoolterm = SchoolTerm::getSchoolTermInEnrollmentPeriod();

        if(SchoolClass::whereBelongsTo($schoolterm)->whereHas("enrollments", 
                    function($query)use($estudante){$query->whereBelongsTo($estudante);})
                ->pluck("coddis")->unique()->count()>=$schoolterm->max_enrollments){
            Session::flash('alert-warning', 'Você excedeu o número máximo de inscrições');
            return redirect('/enrollments');
        }

        $turma = SchoolClass::find($validated['school_class_id']);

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
        if(!Auth::user()){
            Session::flash('alert-warning', 'Antes de se inscrever você precisa fazer login');
            return redirect('/');
        }elseif(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!SchoolTerm::isEnrollmentPeriod()){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $validated = $request->validated();

        $estudante = Student::where(['codpes'=>Auth::user()->codpes])->firstOrFail();
        $turma = SchoolClass::findOrFail($validated['school_class_id']);

        $scholarships = array_key_exists('scholarships', $validated) ? $validated['scholarships'] : [];
        unset($validated['scholarships']);

        $schoolterm = SchoolTerm::getSchoolTermInEnrollmentPeriod();

        if((int) $turma->school_term_id !== (int) $schoolterm->id){
            throw ValidationException::withMessages([
                'school_class_id' => 'A turma informada não pertence ao período de inscrições vigente.',
            ]);
        }

        $eligibility = app(EnrollmentEligibility::class);
        $eligibility->assertHasSchoolRecord($estudante, $schoolterm);
        $eligibility->assertWithinMaxDisciplines($estudante, $schoolterm, (int) $schoolterm->max_enrollments, $turma->coddis);

        $validated['student_id'] = $estudante->id;

        DB::transaction(function () use ($validated, $schoolterm, $scholarships) {
            foreach(SchoolClass::whereBelongsTo($schoolterm)->where("coddis",SchoolClass::find($validated["school_class_id"])->coddis)->get() as $schoolclass){
                $validated["school_class_id"] = $schoolclass->id;

                $enrollment = Enrollment::create($validated);

                foreach($scholarships as $scholarship_id){
                    $enrollment->others_scholarships()->attach(Scholarship::find($scholarship_id));
                }
            }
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

        if(!$isManager && !SchoolTerm::isEnrollmentPeriod()){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }

        $this->authorize("update", $enrollment);

        // Secretaria/Admin só corrigem o caráter voluntário após a seleção;
        // os demais campos continuam pertencendo ao aluno.
        if($isManager && !$user->hasRole('Aluno')){
            $enrollment->update([
                'voluntario' => $request->has('voluntario')
                    ? ($request->boolean('voluntario') ? 1 : 0)
                    : (int) $enrollment->voluntario,
            ]);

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

        $schoolterm = SchoolTerm::getSchoolTermInEnrollmentPeriod();

        app(EnrollmentEligibility::class)->assertHasSchoolRecord(
            Student::where(['codpes'=>Auth::user()->codpes])->firstOrFail(),
            $schoolterm
        );

        $enrollments = Enrollment::whereHas("schoolclass", function($query)use($enrollment,$schoolterm){
            $query->whereBelongsTo($schoolterm)->where("coddis",$enrollment->schoolclass->coddis);})
        ->whereHas("student", function($query)use($enrollment){
            $query->where("id", $enrollment->student->id);})->get();

        DB::transaction(function () use ($enrollments, $validated, $scholarships) {
            foreach($enrollments as $e){
                $e->others_scholarships()->detach();

                foreach($scholarships as $scholarship_id){
                    $e->others_scholarships()->attach(Scholarship::find($scholarship_id));
                }

                $validated["school_class_id"] = $e->schoolclass->id;

                $e->update($validated);
            }
        });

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
        }elseif(!SchoolTerm::isEnrollmentPeriod()){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        } 

        $this->authorize("delete", $enrollment);

        $enrollments = Enrollment::whereHas("schoolclass", function($query)use($enrollment){
            $query->whereBelongsTo($enrollment->schoolclass->schoolterm)
                ->where("coddis",$enrollment->schoolclass->coddis);
        })->whereHas("student", function($query)use($enrollment){
            $query->where("id", $enrollment->student->id);})->get();
        
        $hasSelection = Selection::whereHas("enrollment", function($query)use($enrollments){
            $query->whereIn("id", $enrollments->pluck("id")->toArray());
        })->exists();

        if($hasSelection){
            Session::flash('alert-warning', 'Você foi selecionado como monitor de uma turma dessa disciplina. 
                Caso queira desistir comunique a comissão de monitoria.');
            return back();
        }

        DB::transaction(function () use ($enrollment) {
            Enrollment::whereHas("schoolclass", function($query)use($enrollment){
                    $query->whereBelongsTo($enrollment->schoolclass->schoolterm)
                        ->where("coddis",$enrollment->schoolclass->coddis);
                })->whereHas("student", function($query)use($enrollment){
                    $query->where("id", $enrollment->student->id);})->delete();
        });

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
                'schoolrecords' => fn ($query) => $query->where('schoolterm_id', $schoolterm->id),
                'enrollments' => fn ($query) => $query
                    ->whereHas('schoolclass', function ($query) use ($schoolterm, $departmentId) {
                        $query->whereBelongsTo($schoolterm);

                        if ($departmentId !== null) {
                            $query->where('department_id', $departmentId);
                        }
                    })
                    ->with(['schoolclass', 'others_scholarships']),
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
