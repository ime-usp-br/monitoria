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
use App\Services\AuditLogger;
use App\Services\SchoolTermLocator;
use App\Services\DeletionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Auth;
use Session;

class RequisitionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if(!Auth::user()){
            return redirect('/login');
        }elseif(!Auth::user()->hasRole('Docente')){
            abort(403);
        }elseif(!app(SchoolTermLocator::class)->forStage('solicitacao')){
            Session::flash('alert-warning', 'Período letivo fechado');
            return redirect('/');
        }elseif(!SchoolTerm::isRequisitionPeriod()){
            Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
            return redirect('/');
        }elseif(app(SchoolTermLocator::class)->forStage('solicitacao')->id != SchoolTerm::getSchoolTermInRequisitionPeriod()->id){
            Session::flash('alert-warning', 'Período letivo aberto é diferente do periodo letivo com solicitação de monitores abertas, favor informar a secretaria de monitoria.');
            return redirect('/');
        } 

        $turmas = SchoolClass::whereInRequisitionPeriod()->whereHas('instructors', function($query) { 
            $query->where('instructors.codpes', Auth::user()->codpes); 
        })->get();

        $schoolterms = SchoolTerm::all();

        return view('requisitions.index', compact(['turmas', 'schoolterms']));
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

        DB::transaction(function () use ($validated, $activities, $recommendations, $scholarships) {
            $requisition = Requisition::create($validated);

            foreach($activities as $act){
                $requisition->activities()->attach(Activity::firstOrCreate(['description'=>$act]));
            }

            foreach($recommendations as $recommendation){
                Recommendation::create([
                    'student_id'=>Student::updateOrCreate(["codpes"=>$recommendation["codpes"]],Student::getFromReplicadoByCodpes($recommendation['codpes']))->id,
                    'requisition_id'=>$requisition->id
                ]);
            }

            foreach($scholarships as $scholarship_id){
                $requisition->others_scholarships()->attach(Scholarship::find($scholarship_id));
            }
        });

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
        if($turma->isRequisitionPeriod()){
            return view('requisitions.edit', compact('turma'));
        }else{
            Session::flash('alert-warning', 'Período de solicitação de monitores encerrado');
            return redirect('/requisitions');
        }
        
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

        if(!$requisition->schoolclass->isRequisitionPeriod()){
            Session::flash("alert-warning", "Período de solicitação de monitores encerrado");
            return redirect("/requisitions");
        }

        $validated = $request->validated();

        $activities = $validated['activities'];
        unset($validated['activities']);

        $recommendations = array_key_exists('recommendations', $validated) ? $validated['recommendations'] : [];
        unset($validated['recommendations']);

        $scholarships = array_key_exists('scholarships', $validated) ? $validated['scholarships'] : [];
        unset($validated['scholarships']);

        DB::transaction(function () use ($requisition, $validated, $activities, $recommendations, $scholarships) {
            $requisition->activities()->detach();
            foreach($activities as $act){
                $requisition->activities()->attach(Activity::firstOrCreate(['description'=>$act]));
            }

            $requisition->recommendations()->delete();
            foreach($recommendations as $recommendation){
                Recommendation::create([
                    'student_id'=>Student::updateOrCreate(["codpes"=>$recommendation["codpes"]],Student::getFromReplicadoByCodpes($recommendation['codpes']))->id,
                    'requisition_id'=>$requisition->id
                ]);
            }

            $requisition->others_scholarships()->detach();
            foreach($scholarships as $scholarship_id){
                $requisition->others_scholarships()->attach(Scholarship::find($scholarship_id));
            }

            $requisition->update($validated);
        });

        return redirect('/requisitions');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Requisition  $requisition
     * @return \Illuminate\Http\Response
     */
    public function destroy(Requisition $requisition, DeletionGuard $guard)
    {
        if(!Gate::allows('deletar solicitação de monitor')){
            abort(403);
        }

        $decision = $guard->canDelete($requisition);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($requisition) {
            $requisition->activities()->detach();
            $requisition->others_scholarships()->detach();
            app(AuditLogger::class)->emptyRecordDeleted($requisition);
            $requisition->delete();
        });

        Session::flash('alert-success', 'Solicitação vazia excluída.');
        return redirect('/requisitions');
    }
}
