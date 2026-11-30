<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexTutorRequest;
use App\Http\Requests\RevokeTutoringRequest;
use App\Enums\SelectionStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Student;
use App\Models\SchoolTerm;
use App\Services\SchoolTermLocator;
use App\Services\AuditLogger;
use App\Models\Selection;
use App\Models\Instructor;
use App\Models\Frequency;
use Auth;
use Session;


class TutorController extends Controller
{
    public function index(IndexTutorRequest $request)
    {
        $validated = $request->validated();

        if(isset($validated['periodoId'])){
            $schoolterm = SchoolTerm::find($validated['periodoId']);
        }else{
            $locator = app(SchoolTermLocator::class);
            $schoolterm = $locator->forStage('desligamento')
                ?? $locator->forStage('encerrado')
                ?? SchoolTerm::getLatest();
        }

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        if(!Auth::check()){
            abort(403);
        }

        $user = Auth::user();
        $search = $validated['search'] ?? null;

        if(!$user->hasAnyRole(['Administrador', 'Secretaria', 'Presidente de Comissão', 'Vice Presidente de Comissão', 'Membro Comissão', 'Docente'])){
            abort(403);
        }

        $query = Selection::query()
            ->whereHas('schoolclass', fn ($query) => $query->whereBelongsTo($schoolterm))
            ->with([
                'student.courses',
                'student.frequencies',
                'schoolclass',
                'enrollment',
                'selfevaluation',
            ]);

        if ($user->hasRole('Membro Comissão') && ! $user->hasAnyRole(['Administrador', 'Secretaria', 'Presidente de Comissão', 'Vice Presidente de Comissão'])) {
            $department = \App\Services\DepartmentScope::instructorDepartment($user);

            if ($department === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('schoolclass', fn ($query) => $query->where('department_id', $department->getKey()));
            }
        } elseif ($user->hasRole('Docente') && ! $user->hasAnyRole(['Administrador', 'Secretaria', 'Presidente de Comissão', 'Vice Presidente de Comissão'])) {
            $instructorId = Instructor::where('codpes', $user->codpes)->value('id');
            $query->whereHas('requisition', fn ($query) => $query->where('instructor_id', $instructorId));
        }

        if ($search) {
            $query->where(function ($query) use ($search) {
                $query->whereHas('student', function ($query) use ($search) {
                    $query->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%')
                        ->orWhere('codema', 'like', '%'.$search.'%');
                })->orWhereHas('schoolclass', function ($query) use ($search) {
                    $query->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            });
        }

        $pendingQuery = (clone $query)->where('sitatl', SelectionStatus::AguardandoConfirmacao->value);
        $pending = (clone $pendingQuery)->count();
        $overdue = (clone $pendingQuery)->whereNotNull('confirm_sent_at')
            ->where('confirm_sent_at', '<', now()->subDays(3))
            ->count();

        $selections = $query
            ->join('students', 'students.id', '=', 'selections.student_id')
            ->select('selections.*')
            ->orderBy('students.nompes')
            ->paginate(20)
            ->withQueryString();

        return view('tutors.index', compact(['selections', 'schoolterm', 'pending', 'overdue']));
    }

    public function revoke(RevokeTutoringRequest $request, Selection $selection)
    {
        if(Auth::check()){
            if(!Auth::user()->hasRole(["Secretaria", "Administrador"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        if($selection->sitatl != SelectionStatus::Ativo->value){
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return back();  
        }

        $validated = $request->validated();

        DB::transaction(function () use ($selection, $validated) {
            // Apaga apenas meses estritamente futuros e ainda não registrados
            // do vínculo desligado; preserva o mês corrente, os meses passados,
            // as avaliações e as frequências de outros vínculos.
            Frequency::where('selection_id', $selection->id)
                ->where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('registered', false)
                ->where('month', '>', (int) now()->month)
                ->delete();

            $selection->sitatl = SelectionStatus::Desligado->value;
            $selection->motdes = $validated["motdes"];
            $selection->dtafimvin = now()->format('d/m/Y');

            $selection->update();

            app(AuditLogger::class)->selectionDismissed($selection, Auth::user());
        });

        Session::flash('alert-info', 'Monitor desligado com sucesso.');

        return back();
    }

    public function turnIntoVolunteer(Selection $selection)
    {
        if(Auth::check()){
            if(!Auth::user()->hasRole(["Secretaria", "Administrador"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }

        if($selection->sitatl == SelectionStatus::Ativo->value){
            DB::transaction(function () use ($selection) {
                $selection->enrollment->voluntario = 1;
                $selection->enrollment->save();
            });
    
            Session::flash("alert-success", "A monitoria de ".$selection->student->nome_exibicao." passou a ser voluntária.");
            return back();
        }else{
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return back();
        }
    }

    public function turnIntoNonVolunteer(Selection $selection)
    {
        if(Auth::check()){
            if(!Auth::user()->hasRole(["Secretaria", "Administrador"])){
                abort(403);
            }
        }else{
            return redirect("login");
        }
        if($selection->sitatl == SelectionStatus::Ativo->value){
            DB::transaction(function () use ($selection) {
                $selection->enrollment->voluntario = 0;
                $selection->enrollment->save();
            });
    
            Session::flash("alert-success", "A monitoria de ".$selection->student->nome_exibicao." deixou de ser voluntária.");
            return back();
        }else{
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return back();
        }

    }
}
