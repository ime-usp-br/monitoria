<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolClassRequest;
use App\Http\Requests\UpdateSchoolClassRequest;
use App\Http\Requests\CreateSchoolClassRequest;
use App\Http\Requests\SearchSchoolClassRequest;
use App\Jobs\ProcessGetSchoolClassesFromReplicado;
use Illuminate\Support\Facades\URL;
use App\Models\SchoolClass;
use App\Models\Instructor;
use App\Models\ClassSchedule;
use App\Models\SchoolTerm;
use App\Models\Department;
use App\Models\Selection;
use App\Models\Student;
use App\Models\Frequency;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use App\Services\DepartmentScope;
use App\Services\SchoolTermLocator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use App\Http\Requests\IndexSchoolClassRequest;
use Illuminate\Http\Request;
use App\Services\Replicado\ReplicadoService;
use Session;
use Auth;

class SchoolClassController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(IndexSchoolClassRequest $request)
    {
        if(!Gate::allows('visualizar turma')){
            abort(403);
        }

        $validated = $request->validated();

        if(isset($validated['periodoId'])){
            $schoolterm = SchoolTerm::find($validated['periodoId']);
        }else{
            $schoolterm = app(SchoolTermLocator::class)->forStage('turmas');

            if(!$schoolterm){
                $schoolterm = SchoolTerm::getLatest();
            }
        }

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }
        
        $turmas = $this->filteredSchoolClasses($schoolterm, $validated['search'] ?? null)->paginate(20)->withQueryString();

        $deleteDecisions = [];
        if(Auth::user()->hasAnyPermission(['editar turma', 'deletar turma'])){
            $deleteDecisions = app(DeletionGuard::class)->schoolClassDecisions($turmas->getCollection());
        }

        return view('schoolclasses.index', compact(['turmas', 'schoolterm', 'deleteDecisions']));
    }

    private function filteredSchoolClasses(SchoolTerm $schoolterm, ?string $search)
    {
        $query = SchoolClass::query()
            ->whereBelongsTo($schoolterm)
            ->with(['department', 'classschedules', 'instructors'])
            ->withCount(['selections', 'enrollments']);

        if(Auth::user()->hasRole('Docente') && !Auth::user()->hasRole("Membro Comissão")){
            $query->whereHas('instructors', fn ($query) => $query->where('instructors.codpes', Auth::user()->codpes));
        }elseif(Auth::user()->hasRole("Membro Comissão") && !Auth::user()->hasRole("Secretaria")){
            $department = DepartmentScope::instructorDepartment(Auth::user());

            if ($department === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('department_id', $department->getKey());
            }
        }

        if ($search) {
            $query->where(function ($query) use ($search) {
                $query->where('coddis', 'like', '%'.$search.'%')
                    ->orWhere('codtur', 'like', '%'.$search.'%')
                    ->orWhere('nomdis', 'like', '%'.$search.'%');
            });
        }

        return $query->orderBy('coddis')->orderBy('codtur');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateSchoolClassRequest $request)
    {
        if(!Gate::allows('criar turma')){
            abort(403);
        }

        $turma = new SchoolClass;
        $validated = $request->validated();
        $schoolTerm = SchoolTerm::find($validated["periodoId"]);
        $turma->schoolterm()->associate($schoolTerm);

        foreach(Department::getFromReplicadoByInstitute(config('monitoria.unidade')) as $department){
            Department::firstOrCreate($department);
        }

        return view('schoolclasses.create', compact('turma'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreSchoolClassRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreSchoolClassRequest $request)
    {
        if(!Gate::allows('criar turma')){
            abort(403);
        }

        $validated = $request->validated();
        $schoolTerm = SchoolTerm::find($validated["periodoId"]);

        // Docente só cria turma no próprio departamento (Secretaria/Admin, qualquer um).
        if(!Auth::user()->hasRole(['Secretaria', 'Administrador'])){
            $instructor = Instructor::where('codpes', Auth::user()->codpes)->first();

            if(!$instructor || !DepartmentScope::sameDepartmentId($instructor->department_id, $validated['department_id'])){
                abort(403);
            }
        }

        // I/O externo (Replicado) resolvido antes da transação de escrita.
        $instructors = [];
        foreach($validated['instrutores'] as $instructor){
            $instructors[] = Instructor::getFromReplicadoByCodpes($instructor['codpes']);
        }

        DB::transaction(function () use ($validated, $schoolTerm, $instructors) {
            $schoolclass = SchoolClass::whereBelongsTo($schoolTerm)
                ->where(array_intersect_key($validated, array_flip(array('codtur', 'coddis'))))->first();

            if(!$schoolclass){
                $schoolclass = new SchoolClass;

                $schoolclass->fill($validated);

                $schoolclass->schoolterm()->associate($schoolTerm);
                $schoolclass->save();

                foreach($instructors as $instructor){
                    $schoolclass->instructors()->attach(Instructor::firstOrCreate($instructor));
                }

                if(array_key_exists('horarios', $validated)){
                    foreach($validated['horarios'] as $classSchedule){
                        $schoolclass->classschedules()->attach(ClassSchedule::firstOrCreate($classSchedule));
                    }
                }
                $schoolclass->save();
            }elseif(!$schoolclass->instructors()->exists()){
                foreach($instructors as $instructor){
                    $schoolclass->instructors()->attach(Instructor::firstOrCreate($instructor));
                }

                $schoolclass->classschedules()->detach();
                if(array_key_exists('horarios', $validated)){
                    foreach($validated['horarios'] as $classSchedule){
                        $schoolclass->classschedules()->attach(ClassSchedule::firstOrCreate($classSchedule));
                    }
                }

                $schoolclass->update($validated);
            }else{
                Session::flash("alert-warning", "Já existe uma turma cadastrada com esse código de turma e código de disciplina");
            }
        });

        Session::flash('alert-success', 'Turma cadastrada com sucesso.');
        return redirect('/schoolclasses');
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\SchoolClass  $schoolclass
     * @return \Illuminate\Http\Response
     */
    public function show(SchoolClass $schoolclass)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\SchoolClass  $schoolclass
     * @return \Illuminate\Http\Response
     */
    public function edit(SchoolClass $schoolclass)
    {
        if(!Gate::allows('editar turma')){
            abort(403);
        }

        $this->authorize('update', $schoolclass);

        $turma = $schoolclass;

        return view('schoolclasses.edit', compact('turma'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateSchoolClassRequest  $request
     * @param  \App\Models\SchoolClass  $schoolclass
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateSchoolClassRequest $request, SchoolClass $schoolclass)
    {
        if(!Gate::allows('editar turma')){
            abort(403);
        }

        $this->authorize('update', $schoolclass);

        $validated = $request->validated();

        $canManageInstructors = Auth::user()->hasRole(['Secretaria', 'Administrador']);

        if(!$canManageInstructors && array_key_exists('instrutores', $validated)){
            $current = $schoolclass->instructors()->pluck('codpes')->map(fn ($codpes) => (string) $codpes)->sort()->values()->all();
            $submitted = collect($validated['instrutores'])->pluck('codpes')->map(fn ($codpes) => (string) $codpes)->sort()->values()->all();

            if($current !== $submitted){
                abort(403, 'Apenas Secretaria/Administrador podem alterar os docentes da turma.');
            }
        }

        // I/O externo (Replicado) resolvido antes da transação de escrita.
        $instructors = [];
        if($canManageInstructors){
            foreach($validated['instrutores'] as $instructor){
                $instructor['nompes'] = app(ReplicadoService::class)->pessoaName((string) $instructor['codpes']);
                $instructors[] = $instructor;
            }
        }

        DB::transaction(function () use ($schoolclass, $validated, $canManageInstructors, $instructors) {
            if($canManageInstructors){
                $schoolclass->instructors()->detach();
                foreach($instructors as $instructor){
                    $schoolclass->instructors()->attach(Instructor::firstOrCreate($instructor));
                }
            }

            $schoolclass->classschedules()->detach();
            if(array_key_exists('horarios', $validated)){
                foreach($validated['horarios'] as $classSchedule){
                    $schoolclass->classschedules()->attach(ClassSchedule::firstOrCreate($classSchedule));
                }
            }

            $schoolclass->update($validated);
        });

        Session::flash('alert-success', 'Turma atualizada com sucesso.');
        return redirect('/schoolclasses');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\SchoolClass  $schoolclass
     * @return \Illuminate\Http\Response
     */
    public function destroy(SchoolClass $schoolclass, DeletionGuard $guard)
    {
        if(!Gate::allows('deletar turma')){
            abort(403);
        }

        $decision = $guard->canDelete($schoolclass);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($schoolclass) {
            $schoolclass->instructors()->detach();
            $schoolclass->classschedules()->detach();
            app(AuditLogger::class)->emptyRecordDeleted($schoolclass);
            $schoolclass->delete();
        });

        Session::flash('alert-success', 'Turma vazia excluída.');
        return redirect('/schoolclasses');
    }

    public function import(CreateSchoolClassRequest $request)
    {   
        if(!Gate::allows('importar turmas do replicado')){
            abort(403);
        }

        $validated = $request->validated();
        $schoolTerm = SchoolTerm::find($validated["periodoId"]);
        
        try {
            ProcessGetSchoolClassesFromReplicado::dispatch($schoolTerm);
        } catch (\Throwable $exception) {
            report($exception);
            Session::flash('alert-danger', 'Não foi possível enfileirar a importação de turmas: '.$exception->getMessage());

            return redirect("/schoolclasses");
        }

        Session::flash('alert-info', 'Importação de turmas enfileirada. Acompanhe o progresso em Monitor de Filas.');

        return redirect("/schoolclasses");
    }

    public function search(SearchSchoolClassRequest $request)
    {
        if(!Gate::allows('visualizar turma')){
            abort(403);
        }

        $validated = $request->validated();

        $schoolterm = array_key_exists('periodoId', $validated) ? SchoolTerm::find($validated['periodoId']) : null;

        if (! $schoolterm) {
            $turmas = SchoolClass::whereRaw('1 = 0')->paginate(20);

            return view('schoolclasses.index', ['turmas' => $turmas, 'schoolterm' => null, 'deleteDecisions' => []]);
        }

        $search = $validated['search'] ?? $validated['coddis'] ?? null;
        $turmas = $this->filteredSchoolClasses($schoolterm, $search)->paginate(20)->withQueryString();

        $deleteDecisions = [];
        if(Auth::user()->hasAnyPermission(['editar turma', 'deletar turma'])){
            $deleteDecisions = app(DeletionGuard::class)->schoolClassDecisions($turmas->getCollection());
        }

        return view('schoolclasses.index', compact(['turmas', 'schoolterm', 'deleteDecisions']));
    }

    public function enrollments(SchoolClass $schoolclass)
    {
        $user = Auth::user();

        if (! Gate::allows('viewEnrollments', $schoolclass)) {
            app(AuditLogger::class)->accessDenied(
                SchoolClass::class,
                $schoolclass->getKey(),
                [
                    'route' => 'schoolclasses.enrollments',
                    'department_id' => $schoolclass->department_id,
                    'viewer_department_id' => $user ? DepartmentScope::departmentIdFor($user) : null,
                ],
                $user
            );

            abort(403);
        }

        $turma = $schoolclass;
        $canViewSensitive = DepartmentScope::canViewSensitive($user, $schoolclass);

        return view('schoolclasses.enrollments', compact('turma', 'canViewSensitive'));
    }

    public function electedTutors($schoolclass)
    {   
        if(!Gate::allows('registrar frequencia')){
            abort(403);
        }

        $turma = SchoolClass::findOrFail($schoolclass);
        $user = Auth::user();

        $authorized = $user->hasAnyRole(['Secretaria', 'Administrador'])
            || $turma->isInstructor($user->codpes);

        if(!$authorized){
            abort(403);
        }

        return view('schoolclasses.electedTutors', [
            'turma' => $turma,
        ]);
        
    }
}
