<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSelfEvaluationRequest;
use App\Http\Requests\UpdateSelfEvaluationRequest;
use App\Http\Requests\IndexSelfEvaluationRequest;
use App\Http\Requests\CreateSelfEvaluationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\SelfEvaluation;
use App\Models\SchoolTerm;
use App\Services\AuditLogger;
use App\Services\DepartmentScope;
use App\Services\SchoolTermLocator;
use App\Support\PublicLink;
use App\Models\Selection;
use App\Enums\SelectionStatus;
use App\Models\Student;
use Auth;
use Gate;
use Session;

class SelfEvaluationController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(IndexSelfEvaluationRequest $request)
    {
        if(Auth::check()){
            if(!Gate::allows('Visualizar auto avaliações')){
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

        $query = SelfEvaluation::whereHas("schoolterm", function($query)use($schoolterm){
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

        $ses = $query
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view("selfevaluations.index", compact(["ses", "schoolterm"]));
    }

    public function studentIndex()
    {
        if(Auth::check()){
            if(!Auth::user()->hasRole(["Aluno"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        $selections = Selection::whereBelongsTo(Student::where("codpes", Auth::user()->codpes)->first())
            ->whereIn("sitatl",[SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->get()->sortBy(["schoolclass.schoolterm.year", "schoolclass.schoolterm.period"])->reverse();

        return view("selfevaluations.studentIndex", compact("selections"));

    }



    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(CreateSelfEvaluationRequest $request)
    {
        $signed = $request->has("signature");

        if($signed){
            if(!$request->hasValidSignature()){
                abort(403);
            }
        }elseif(Auth::check()){
            if(!Auth::user()->hasRole(["Aluno"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        $validated = $request->validated();

        $selection = Selection::with(['student', 'schoolclass.schoolterm', 'selfevaluation'])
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
            if($selection->student->codpes != Auth::user()->codpes){
                Session::flash('alert-warning', 'Essa monitoria não pertence a você.');
                return redirect("/");
            }
        }elseif($selection->selfevaluation){
            Session::flash('alert-warning', 'Esta avaliação já foi enviada. Para editá-la, entre com a SenhaÚnica.');
            return redirect("/");
        }

        $storeUrl = $signed
            ? PublicLink::selfEvaluationStore($selection)
            : route("selfevaluations.store");

        return view("selfevaluations.create", compact("selection", "storeUrl"));
        
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreSelfEvaluationRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreSelfEvaluationRequest $request)
    {
        $validated = $request->validated();

        $selection = Selection::with(['student', 'schoolclass.schoolterm'])
            ->find($validated["selection_id"]);

        if(!$selection){
            Session::flash('alert-warning', 'Monitoria não encontrada.');
            return redirect("/");
        }

        $authenticated = Auth::check();

        if($authenticated){
            if(!$selection->student || (string) $selection->student->codpes !== (string) Auth::user()->codpes){
                Session::flash('alert-warning', 'Essa monitoria não pertence a você.');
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

        $existing = SelfEvaluation::where("selection_id", $selection->id)->exists();

        if(!$authenticated && $existing){
            Session::flash('alert-warning', 'Esta avaliação já foi enviada. Para editá-la, entre com a SenhaÚnica.');
            return redirect("/");
        }

        $payload = collect($validated)->except(["selection_id", "selection_hash"])->all();

        DB::transaction(function () use ($selection, $payload, $existing) {
            $evaluation = SelfEvaluation::updateOrCreate(["selection_id" => $selection->id], $payload);

            app(AuditLogger::class)->selfEvaluationSubmitted($evaluation, $existing ? "updated" : "created");
        });

        Session::flash('alert-success', 'Avaliação cadastrada com sucesso.');

        if(!$authenticated){
            return redirect("/");
        }

        return redirect(route("selfevaluations.studentIndex"));
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\SelfEvaluation  $selfEvaluation
     * @return \Illuminate\Http\Response
     */
    public function show(SelfEvaluation $selfevaluation)
    {
        if(!Auth::check()){
            return redirect("login");
        }

        $user = Auth::user();

        if(!Gate::allows('view', $selfevaluation)){
            app(AuditLogger::class)->accessDenied(
                SelfEvaluation::class,
                $selfevaluation->getKey(),
                [
                    'route' => 'selfevaluations.show',
                    'department_id' => $selfevaluation->schoolclass?->department_id,
                    'viewer_department_id' => DepartmentScope::departmentIdFor($user),
                ],
                $user
            );

            abort(403);
        }

        return view("selfevaluations.show", ["se"=>$selfevaluation]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\SelfEvaluation  $selfEvaluation
     * @return \Illuminate\Http\Response
     */
    public function edit(SelfEvaluation $selfevaluation)
    {
        if (! Auth::check()) {
            return redirect("login");
        }

        $user = Auth::user();
        $isManager = $user->hasRole(["Secretaria", "Administrador"]);

        if (! $isManager && ! $user->hasRole(["Aluno"])) {
            abort(403);
        }

        $inWindow = $this->evaluationWindowOpen($selfevaluation);
        $forbidden = ! $isManager && (
            (string) $selfevaluation->student?->codpes !== (string) $user->codpes
            || ! $inWindow
        );

        if ($forbidden) {
            $message = (string) $selfevaluation->student?->codpes !== (string) $user->codpes
                ? 'Essa monitoria não pertence a você.'
                : 'Período de avaliação encerrado.';

            Session::flash('alert-warning', $message);
            return redirect("/");
        }

        return view("selfevaluations.edit", [
            "selection" => $selfevaluation->selection,
            "requireJustification" => ! $inWindow,
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateSelfEvaluationRequest  $request
     * @param  \App\Models\SelfEvaluation  $selfEvaluation
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateSelfEvaluationRequest $request, SelfEvaluation $selfevaluation)
    {
        if (! Auth::check()) {
            return redirect("login");
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $isManager = $user->hasRole(["Secretaria", "Administrador"]);

        if (! $isManager && ! $user->hasRole(["Aluno"])) {
            abort(403);
        }

        $this->authorize("update", $selfevaluation);

        $validated = $request->validated();
        $justification = trim((string) ($validated['justificativa'] ?? ''));
        $payload = collect($validated)->except(['justificativa'])->all();
        $inWindow = $this->evaluationWindowOpen($selfevaluation);

        if (! $inWindow) {
            if (! $isManager) {
                Session::flash('alert-warning', 'Período de avaliação encerrado.');

                throw ValidationException::withMessages([
                    'evaluation' => 'Período de avaliação encerrado.',
                ]);
            }

            if ($justification === '') {
                Session::flash('alert-warning', 'Informe a justificativa para editar a autoavaliação fora do prazo de avaliação.');

                throw ValidationException::withMessages([
                    'justificativa' => 'Informe a justificativa para editar a autoavaliação fora do prazo de avaliação.',
                ]);
            }
        }

        $fields = ['student_amount', 'homework_amount', 'secondary_activity', 'workload', 'workload_reason', 'comments'];
        $before = $selfevaluation->only($fields);

        DB::transaction(function () use ($selfevaluation, $payload, $inWindow, $justification, $user, $before, $fields) {
            $selfevaluation->update($payload);

            app(AuditLogger::class)->selfEvaluationSubmitted($selfevaluation, "updated");

            if (! $inWindow) {
                app(AuditLogger::class)->evaluationEditedAfterDeadline(
                    SelfEvaluation::class,
                    $selfevaluation->getKey(),
                    $selfevaluation->selection_id,
                    $justification,
                    $user,
                    $before,
                    $selfevaluation->only($fields)
                );
            }
        });

        Session::flash('alert-success', 'Avaliação atualizada com sucesso.');

        return redirect($isManager
            ? route("selfevaluations.index")
            : route("selfevaluations.studentIndex"));
    }

    private function evaluationWindowOpen(SelfEvaluation $selfevaluation): bool
    {
        /** @var \App\Models\SchoolTerm|null $term */
        $term = $selfevaluation->schoolterm()->first();

        return (bool) ($term?->isInEvaluationPeriod() ?? false);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\SelfEvaluation  $selfEvaluation
     * @return \Illuminate\Http\Response
     */
    public function destroy(SelfEvaluation $selfEvaluation)
    {
        //
    }
}
