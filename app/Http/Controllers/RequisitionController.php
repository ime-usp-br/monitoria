<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRequisitionRequest;
use App\Http\Requests\UpdateRequisitionRequest;
use App\Http\Requests\CreateRequisitionRequest;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Instructor;
use App\Models\Activity;
use App\Models\Recommendation;
use App\Models\Student;
use App\Models\Scholarship;
use App\Services\SchoolTermLocator;
use App\Services\RequisitionManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Auth;
use Session;

class RequisitionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        if(!$user){
            return redirect('/login');
        }

        $manager = app(RequisitionManagementService::class)->canManage($user);
        $isDocente = $user->hasRole('Docente');
        $isMembro = $user->hasRole('Membro Comissão');

        if(!$manager && !$isDocente && !$isMembro){
            abort(403);
        }

        $locator = app(SchoolTermLocator::class);
        $activeWindow = $locator->activeWindowFor('solicitacao');

        // Docente mantém as janelas do fluxo de solicitação; Secretaria/Admin
        // consultam qualquer período selecionado para dar autonomia (DEC-12B).
        if(!$manager && $isDocente && !$isMembro){
            if(!$locator->forStage('solicitacao')){
                Session::flash('alert-warning', 'Período letivo fechado');
                return redirect('/');
            }
            if(!$activeWindow){
                Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
                return redirect('/');
            }
        }

        $schoolterm = $request->filled('periodoId')
            ? SchoolTerm::findOrFail($request->integer('periodoId'))
            : ($activeWindow ?? $locator->forStage('solicitacao') ?? SchoolTerm::getLatest());

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $query = SchoolClass::whereBelongsTo($schoolterm);

        if(!$manager && $isDocente && $isMembro){
            $instructor = Instructor::where('codpes', $user->codpes)->first();
            $query->where('department_id', $instructor?->department_id);
        }elseif(!$manager && $isDocente){
            $query->whereHas('instructors', function($query) use ($user){
                $query->where('instructors.codpes', $user->codpes);
            });
        }elseif(!$manager && $isMembro){
            $instructor = Instructor::where('codpes', $user->codpes)->first();
            $query->where('department_id', $instructor?->department_id);
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        if($search){
            $query->where(function($query) use ($search){
                $query->where('coddis', 'like', '%'.$search.'%')
                    ->orWhere('codtur', 'like', '%'.$search.'%')
                    ->orWhere('nomdis', 'like', '%'.$search.'%');
            });
        }

        $turmas = $query->orderBy('id')->paginate(20)->withQueryString();
        $schoolterms = SchoolTerm::orderByDesc('year')->orderByDesc('period')->get();

        return view('requisitions.index', compact(['turmas', 'schoolterms', 'schoolterm']));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateRequisitionRequest $request)
    {
        if(!Gate::allows('criar solicitação de monitor')){
            abort(403);
        }

        $validated = $request->validated();
        $turma = SchoolClass::find($validated['school_class_id']);

        if($turma->isInstructor(Auth::user()->codpes)){
            if($turma->isRequisitionPeriod()){
                return view('requisitions.create', compact('turma'));
            }else{
                Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
                return redirect('/requisitions');
            }
        }else{
            abort(403);
        }
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreRequisitionRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreRequisitionRequest $request)
    {
        if(!Gate::allows('criar solicitação de monitor')){
            abort(403);
        }

        $validated = $request->validated();

        // Pré-condições de negócio (mesmas do create) antes de qualquer escrita.
        $turma = SchoolClass::findOrFail($validated['school_class_id']);
        $instructor = Instructor::where(['codpes'=>Auth::user()->codpes])->first();

        if(!$instructor || !$turma->isInstructor(Auth::user()->codpes)){
            abort(403);
        }

        if(!$turma->isRequisitionPeriod()){
            Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
            return back();
        }

        $activities = $validated['activities'];
        unset($validated['activities']);

        $recommendations = array_key_exists('recommendations', $validated) ? $validated['recommendations'] : [];
        unset($validated['recommendations']);

        $scholarships = array_key_exists('scholarships', $validated) ? $validated['scholarships'] : [];
        unset($validated['scholarships']);

        $validated['instructor_id'] = $instructor->id;

        // I/O externo (Replicado) resolvido antes da transação de escrita.
        $recommendationStudents = [];
        foreach($recommendations as $index => $recommendation){
            $recommendationStudents[$index] = Student::getFromReplicadoByCodpes($recommendation['codpes']);
        }

        DB::transaction(function () use ($validated, $activities, $recommendations, $scholarships, $recommendationStudents) {
            $requisition = Requisition::create($validated);

            foreach($activities as $act){
                $requisition->activities()->attach(Activity::firstOrCreate(['description'=>$act]));
            }

            foreach($recommendations as $index => $recommendation){
                Recommendation::create([
                    'student_id'=>Student::updateOrCreate(["codpes"=>$recommendation["codpes"]],$recommendationStudents[$index])->id,
                    'requisition_id'=>$requisition->id
                ]);
            }

            foreach($scholarships as $scholarship_id){
                $requisition->others_scholarships()->attach(Scholarship::find($scholarship_id));
            }
        });

        Session::flash('alert-success', 'Solicitação cadastrada com sucesso.');
        return redirect('/requisitions');
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Requisition  $requisition
     * @return \Illuminate\Http\Response
     */
    public function show(Requisition $requisition)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Requisition  $requisition
     * @return \Illuminate\Http\Response
     */
    public function edit(Requisition $requisition)
    {
        if(!Gate::allows('editar solicitação de monitor')){
            abort(403);
        }

        $this->authorize('update', $requisition);

        $turma = $requisition->schoolclass;
        $manager = app(RequisitionManagementService::class)->canManage(Auth::user());

        if(!$manager && !$turma->isRequisitionPeriod()){
            Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
            return redirect('/requisitions');
        }

        $instructors = $manager
            ? Instructor::where('department_id', $turma->department_id)->orderBy('nompes')->get()
            : collect();

        return view('requisitions.edit', compact('turma', 'instructors', 'manager'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateRequisitionRequest  $request
     * @param  \App\Models\Requisition  $requisition
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateRequisitionRequest $request, Requisition $requisition)
    {
        if(!Gate::allows('editar solicitação de monitor')){
            abort(403);
        }

        $this->authorize("update", $requisition);

        $manager = app(RequisitionManagementService::class)->canManage(Auth::user());

        if(!$manager && !$requisition->schoolclass->isRequisitionPeriod()){
            Session::flash("alert-warning", "Período de solicitação de monitores encerrado");
            return redirect("/requisitions");
        }

        app(RequisitionManagementService::class)->update(
            $requisition,
            $request->validated(),
            Auth::user()
        );

        Session::flash('alert-success', 'Solicitação atualizada com sucesso.');
        return redirect('/requisitions');
    }
    public function destroy(Requisition $requisition)
    {
        if(!Gate::allows('deletar solicitação de monitor')){
            abort(403);
        }

        $decision = app(RequisitionManagementService::class)->delete($requisition, Auth::user());

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        Session::flash('alert-success', 'Solicitação vazia excluída.');
        return redirect('/requisitions');
    }

    /**
     * Transfere o docente responsável pela solicitação (Secretaria/Admin).
     */
    public function transfer(Request $request, Requisition $requisition)
    {
        $validated = $request->validate([
            'instructor_id' => 'required|numeric|exists:App\Models\Instructor,id',
        ]);

        try {
            app(RequisitionManagementService::class)->transferInstructor(
                $requisition,
                (int) $validated['instructor_id'],
                Auth::user()
            );
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', collect($exception->errors())->flatten()->first());
            return back();
        }

        Session::flash('alert-success', 'Docente responsável transferido com auditoria.');
        return back();
    }
}
