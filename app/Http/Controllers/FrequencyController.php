<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateFrequencyRequest;
use App\Models\Frequency;
use App\Models\Selection;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\FrequencyService;
use App\Services\SchoolTermLocator;
use App\Support\CalendarWindow;
use Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Session;

class FrequencyController extends Controller
{
    public function __construct(private FrequencyService $frequencyService)
    {
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if(!Auth::check()){
            return redirect("login");
        }

        $user = Auth::user();
        $isSecretariaAdmin = $user->hasAnyRole(["Secretaria", "Administrador"])
            && $user->can("registrar frequencia");

        if(!$user->hasRole("Docente") && !$isSecretariaAdmin){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('frequencia');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo Em Andamento.');
            return back();
        }

        $query = Selection::where("sitatl", "Ativo")
            ->whereHas("schoolclass", function($query)use($schoolterm){
                $query->whereBelongsTo($schoolterm);
            });

        if(!$isSecretariaAdmin){
            // Após troca de carga didática, o docente novo precisa ver a
            // frequência: a fonte é a lista atual de docentes da turma.
            $query->whereHas("schoolclass.instructors", function($query) use ($user){
                $query->where("instructors.codpes", $user->codpes);
            });
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        if($search){
            $query->where(function($query) use ($search){
                $query->whereHas('student', function($student) use ($search){
                    $student->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%')
                        ->orWhere('codema', 'like', '%'.$search.'%');
                })->orWhereHas('schoolclass', function($schoolclass) use ($search){
                    $schoolclass->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            });
        }

        $selections = $query
            ->with(['student', 'schoolclass'])
            ->orderBy(Student::select('nompes')->whereColumn('students.id', 'selections.student_id'))
            ->paginate(20)
            ->withQueryString();

        return view("frequencies.index", compact(["schoolterm","selections"]));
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
     * Display the specified resource.
     *
     * @param  \App\Models\Frequency  $frequency
     * @return \Illuminate\Http\Response
     */
    public function show(SchoolClass $schoolclass, Student $tutor, Request $request)
    {
        if($request->has("signature")){
            if(!$request->hasValidSignature()){
                abort(403);
            }
        }elseif(Auth::check()){
            if(!$this->canManageFrequency(Auth::user(), $schoolclass)){
                Session::flash("alert-warning", "Você não ministra esta disciplina.");
                return back();
            }elseif($schoolclass->selections()->whereHas("student", function($query)use($tutor){$query->where("codpes", $tutor->codpes);})->get()->isEmpty()){
                Session::flash("alert-warning", "Este monitor não pertence a disciplina ".$schoolclass->coddis.".");
                return back();
            }
        }else{
            abort(403);
        }

        $history = app(AuditLogger::class)
            ->frequencyHistoryFor((int) $tutor->getKey(), (int) $schoolclass->getKey());

        return view('frequencies.show', [
            'monitor' => $tutor,
            'turma' => $schoolclass,
            'signature' =>$request->signature,
            'expires' => $this->linkExpiration($request),
            'history' => $history,
        ]);
    }


    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Frequency  $frequency
     * @return \Illuminate\Http\Response
     */
    public function edit(Frequency $frequency)
    {
        //
    }

    /**
     * Confirm the frequency update before changing state.
     *
     * @param  \App\Http\Requests\UpdateFrequencyRequest  $request
     * @param  \App\Models\Frequency  $frequency
     * @return \Illuminate\Http\Response
     */
    public function confirm(UpdateFrequencyRequest $request, Frequency $frequency)
    {
        $this->authorizeFrequency($request, $frequency);

        $selection = $this->frequencyService->selectionFor($frequency);

        abort_unless($selection, 404);

        $targetRegistered = $request->has('registered')
            ? $request->boolean('registered')
            : ! $frequency->registered;

        return view('frequencies.confirm', [
            'frequency' => $frequency,
            'selection' => $selection,
            'targetRegistered' => $targetRegistered,
            'monthName' => $this->monthName((int) $frequency->month),
            'blockedReason' => $this->frequencyService->blockedReason($frequency),
            'expires' => $this->linkExpiration($request),
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateFrequencyRequest  $request
     * @param  \App\Models\Frequency  $frequency
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateFrequencyRequest $request, Frequency $frequency)
    {
        $this->authorizeFrequency($request, $frequency);

        $user = Auth::user();

        try {
            $this->frequencyService->assertEditable($frequency, $user);
            $actor = $this->frequencyService->resolveActor($frequency, $user);
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', $exception->errors()['frequency'][0] ?? 'Frequência bloqueada.');
            return back();
        }

        $before = [
            'month' => (int) $frequency->month,
            'registered' => (bool) $frequency->registered,
        ];

        $after = [
            'month' => (int) $frequency->month,
            'registered' => $request->boolean('registered'),
        ];

        DB::transaction(function () use ($frequency, $before, $after, $actor, $user) {
            $frequency->registered = $after['registered'];
            $frequency->recordActor($actor);
            $frequency->save();

            app(AuditLogger::class)->frequencyChanged(
                $frequency,
                $before,
                $after,
                $user,
                $actor['actor_user_id'] === null ? ['actor_codpes' => $actor['actor_codpes']] : null
            );
        });

        Session::flash('alert-success', 'Frequência atualizada com sucesso.');
        return back();
    }

    private function authorizeFrequency(Request $request, Frequency $frequency): void
    {
        if ($request->has('signature')) {
            if (! $request->hasValidSignature()) {
                abort(403);
            }

            return;
        }

        if (Auth::check() && $this->canManageFrequency(Auth::user(), $frequency->schoolclass)) {
            return;
        }

        abort(403);
    }

    private function canManageFrequency($user, SchoolClass $schoolclass): bool
    {
        if ($schoolclass->isInstructor($user->codpes)) {
            return true;
        }

        return $user->hasAnyRole(["Secretaria", "Administrador"])
            && $user->can("registrar frequencia");
    }

    private function monthName(int $month): string
    {
        return [
            1 => 'janeiro',
            2 => 'fevereiro',
            3 => 'março',
            4 => 'abril',
            5 => 'maio',
            6 => 'junho',
            7 => 'julho',
            8 => 'agosto',
            9 => 'setembro',
            10 => 'outubro',
            11 => 'novembro',
            12 => 'dezembro',
        ][$month] ?? (string) $month;
    }

    private function linkExpiration(Request $request): int
    {
        $expires = $request->query('expires');

        if (is_numeric($expires) && (int) $expires > CalendarWindow::now()->getTimestamp()) {
            return (int) $expires;
        }

        return CalendarWindow::now()->endOfMonth()->getTimestamp();
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Frequency  $frequency
     * @return \Illuminate\Http\Response
     */
    public function destroy(Frequency $frequency)
    {
        //
    }
}
