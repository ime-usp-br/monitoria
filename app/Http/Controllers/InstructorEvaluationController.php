<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInstructorEvaluationRequest;
use App\Http\Requests\UpdateInstructorEvaluationRequest;
use App\Http\Requests\IndexInstructorEvaluationRequest;
use App\Http\Requests\CreateInstructorEvaluationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\InstructorEvaluation;
use App\Models\Instructor;
use App\Models\SchoolTerm;
use App\Services\AuditLogger;
use App\Services\DepartmentScope;
use App\Services\SchoolTermLocator;
use App\Support\PublicLink;
use App\Models\Selection;
use App\Enums\SelectionStatus;
use Auth;
use Gate;
use Session;

class InstructorEvaluationController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(IndexInstructorEvaluationRequest $request)
    {
        if(Auth::check()){
            if(!Gate::allows('Visualizar avaliações dos docentes')){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        $validated = $request->validated();

        if(isset($validated['periodoId'])){
            $schoolterm = SchoolTerm::find($validated['periodoId']);
        }else{
            $schoolterm = app(SchoolTermLocator::class)->forStage('avaliacao');
        }

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $query = InstructorEvaluation::whereHas("schoolterm", function($query)use($schoolterm){
            $query->where(["year"=>$schoolterm->year,"period"=>$schoolterm->period]);
        });

        $user = Auth::user();

        if (DepartmentScope::restrictsToDepartment($user)) {
            $departmentId = DepartmentScope::departmentIdFor($user);

            if ($departmentId === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('schoolclass', function ($query) use ($departmentId) {
                    $query->where('department_id', $departmentId);
                });
            }
        }

        $search = $validated['search'] ?? null;

        if($search){
            $query->where(function($query) use ($search){
                $query->whereHas('selection.student', function($student) use ($search){
                    $student->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%')
                        ->orWhere('codema', 'like', '%'.$search.'%');
                })->orWhereHas('selection.schoolclass', function($schoolclass) use ($search){
                    $schoolclass->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                })->orWhereHas('selection.requisition.instructor', function($instructor) use ($search){
                    $instructor->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%');
                });
            });
        }

        $ies = $query
            ->orderBy(
                Instructor::select('nompes')
                    ->whereColumn('instructors.id', 'instructor_evaluations.instructor_id')
            )
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view("instructorevaluations.index", compact(["ies", "schoolterm"]));
    }

    public function instructorIndex()
    {
        if(Auth::check()){
            if(!Auth::user()->hasRole("Docente")){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        $selections = Selection::whereHas("requisition.instructor", function($query){
                            $query->where("codpes",Auth::user()->codpes);
                        })->whereIn("sitatl",[SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->get()
                        ->sortBy(["schoolclass.schoolterm.year", "schoolclass.schoolterm.period"])->reverse();

        return view("instructorevaluations.instructorIndex",compact("selections"));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateInstructorEvaluationRequest $request)
    {
        $signed = $request->has("signature");

        if($signed){
            if(!$request->hasValidSignature()){
                abort(403);
            }
        }elseif(Auth::check()){
            if(!Auth::user()->hasRole(["Docente"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        $validated = $request->validated();

        $selection = Selection::with(['requisition.instructor', 'schoolclass.schoolterm', 'instructorevaluation'])
            ->find($validated["selectionID"]);

        if(!$selection){
            Session::flash('alert-warning', 'Monitoria não encontrada.');
            return redirect("/");
        }elseif(!$selection->schoolclass->schoolterm->isInEvaluationPeriod()){
            Session::flash('alert-warning', 'Período de avaliação encerrado.');
            return redirect("/");
        }elseif($selection->status_enum !== SelectionStatus::Ativo){
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return redirect("/");
        }elseif(Auth::check()){
            if($selection->requisition->instructor->codpes != Auth::user()->codpes){
                Session::flash('alert-warning', 'Esse monitor não esta sob sua responsabilidade.');
                return redirect("/");
            }
        }elseif($selection->instructorevaluation){
            Session::flash('alert-warning', 'Esta avaliação já foi enviada. Para editá-la, entre com a SenhaÚnica.');
            return redirect("/");
        }

        $storeUrl = $signed
            ? PublicLink::instructorEvaluationStore($selection)
            : route("instructorevaluations.store");

        return view("instructorevaluations.create", compact("selection", "storeUrl"));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreInstructorEvaluationRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreInstructorEvaluationRequest $request)
    {
        $validated = $request->validated();

        $selection = Selection::with(['requisition.instructor', 'schoolclass.schoolterm'])
            ->find($validated["selection_id"]);

        if(!$selection){
            Session::flash('alert-warning', 'Monitoria não encontrada.');
            return redirect("/");
        }

        $authenticated = Auth::check();

        if($authenticated){
            if(!$selection->requisition?->instructor || (string) $selection->requisition->instructor->codpes !== (string) Auth::user()->codpes){
                Session::flash('alert-warning', 'Esse monitor não esta sob sua responsabilidade.');
                return redirect("/");
            }
        }else{
            abort_unless($request->hasValidSignature(), 403);
            abort_unless((int) $request->query("selectionID") === (int) $selection->id, 403);
        }

        if(!$selection->schoolclass?->schoolterm?->isInEvaluationPeriod()){
            Session::flash('alert-warning', 'Período de avaliação encerrado.');
            return redirect("/");
        }

        if($selection->status_enum !== SelectionStatus::Ativo){
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return redirect("/");
        }

        $existing = InstructorEvaluation::where("selection_id", $selection->id)->exists();

        if(!$authenticated && $existing){
            Session::flash('alert-warning', 'Esta avaliação já foi enviada. Para editá-la, entre com a SenhaÚnica.');
            return redirect("/");
        }

        $snapshot = $selection->responsibleInstructorSnapshot();

        if(!$snapshot['instructor_id']){
            Session::flash('alert-warning', 'Não há docente responsável identificado para esta monitoria; a avaliação não pode ser registrada.');
            return redirect("/");
        }

        $payload = collect($validated)->except(["selection_id", "selection_hash"])->all();

        DB::transaction(function () use ($selection, $payload, $snapshot, $existing) {
            $evaluation = InstructorEvaluation::firstOrNew(["selection_id" => $selection->id]);
            $evaluation->fill($payload);

            // A autoria é gravada uma única vez, no primeiro registro; edições
            // posteriores preservam o snapshot original (RGN-008).
            if(!$evaluation->exists || !$evaluation->instructor_id){
                $evaluation->fill($snapshot);
            }

            $evaluation->save();

            app(AuditLogger::class)->instructorEvaluationSubmitted($evaluation, $existing ? "updated" : "created");
        });

        Session::flash('alert-success', 'Avaliação cadastrada com sucesso.');

        if(!$authenticated){
            return redirect("/");
        }

        return redirect(route("instructorevaluations.instructorIndex"));
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\InstructorEvaluation  $instructorEvaluation
     * @return \Illuminate\Http\Response
     */
    public function show(InstructorEvaluation $instructorevaluation)
    {
        if(!Auth::check()){
            return redirect("login");
        }

        $user = Auth::user();

        if(!Gate::allows('view', $instructorevaluation)){
            app(AuditLogger::class)->accessDenied(
                InstructorEvaluation::class,
                $instructorevaluation->getKey(),
                [
                    'route' => 'instructorevaluations.show',
                    'department_id' => $instructorevaluation->schoolclass?->department_id,
                    'viewer_department_id' => DepartmentScope::departmentIdFor($user),
                ],
                $user
            );

            abort(403);
        }

        return view("instructorevaluations.show", ["ie"=>$instructorevaluation]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\InstructorEvaluation  $instructorEvaluation
     * @return \Illuminate\Http\Response
     */
    public function edit(InstructorEvaluation $instructorevaluation)
    {
        if (! Auth::check()) {
            return redirect("login");
        }

        $user = Auth::user();
        $isManager = $user->hasRole(["Secretaria", "Administrador"]);

        if (! $isManager && ! $user->hasRole(["Docente"])) {
            abort(403);
        }

        $inWindow = $this->evaluationWindowOpen($instructorevaluation);
        $forbidden = ! $isManager && (
            (string) $instructorevaluation->instructor?->codpes !== (string) $user->codpes
            || ! $inWindow
        );

        if ($forbidden) {
            $message = (string) $instructorevaluation->instructor?->codpes !== (string) $user->codpes
                ? 'Esse monitor não esta sob sua responsabilidade.'
                : 'Período de avaliação encerrado.';

            Session::flash('alert-warning', $message);
            return redirect("/");
        }

        return view("instructorevaluations.edit", [
            "selection" => $instructorevaluation->selection,
            "requireJustification" => ! $inWindow,
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateInstructorEvaluationRequest  $request
     * @param  \App\Models\InstructorEvaluation  $instructorEvaluation
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateInstructorEvaluationRequest $request, InstructorEvaluation $instructorevaluation)
    {
        if (! Auth::check()) {
            return redirect("login");
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $isManager = $user->hasRole(["Secretaria", "Administrador"]);

        if (! $isManager && ! $user->hasRole(["Docente"])) {
            abort(403);
        }

        $this->authorize("update", $instructorevaluation);

        $validated = $request->validated();
        $justification = trim((string) ($validated['justificativa'] ?? ''));
        $payload = collect($validated)->except(['justificativa'])->all();
        $inWindow = $this->evaluationWindowOpen($instructorevaluation);

        if (! $inWindow) {
            if (! $isManager) {
                Session::flash('alert-warning', 'Período de avaliação encerrado.');

                throw ValidationException::withMessages([
                    'evaluation' => 'Período de avaliação encerrado.',
                ]);
            }

            if ($justification === '') {
                Session::flash('alert-warning', 'Informe a justificativa para editar a avaliação docente fora do prazo de avaliação.');

                throw ValidationException::withMessages([
                    'justificativa' => 'Informe a justificativa para editar a avaliação docente fora do prazo de avaliação.',
                ]);
            }
        }

        $fields = ['ease_of_contact', 'efficiency', 'reliability', 'overall', 'comments'];
        $before = $instructorevaluation->only($fields);

        DB::transaction(function () use ($instructorevaluation, $payload, $inWindow, $justification, $user, $before, $fields) {
            $instructorevaluation->update($payload);

            app(AuditLogger::class)->instructorEvaluationSubmitted($instructorevaluation, "updated");

            if (! $inWindow) {
                app(AuditLogger::class)->evaluationEditedAfterDeadline(
                    InstructorEvaluation::class,
                    $instructorevaluation->getKey(),
                    $instructorevaluation->selection_id,
                    $justification,
                    $user,
                    $before,
                    $instructorevaluation->only($fields)
                );
            }
        });

        Session::flash('alert-success', 'Avaliação atualizada com sucesso.');

        return redirect($isManager
            ? route("instructorevaluations.index")
            : route("instructorevaluations.instructorIndex"));
    }

    private function evaluationWindowOpen(InstructorEvaluation $instructorevaluation): bool
    {
        /** @var \App\Models\SchoolTerm|null $term */
        $term = $instructorevaluation->schoolterm()->first();

        return (bool) ($term?->isInEvaluationPeriod() ?? false);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\InstructorEvaluation  $instructorEvaluation
     * @return \Illuminate\Http\Response
     */
    public function destroy(InstructorEvaluation $instructorEvaluation)
    {
        //
    }
}
