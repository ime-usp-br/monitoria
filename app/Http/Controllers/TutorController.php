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

        if(Auth::check()){
            if(Auth::user()->hasRole(["Administrador", "Secretaria", "Presidente de Comissão"])){
                $selections = Selection::whereHas("schoolclass", function($query)use($schoolterm){
                    $query->whereBelongsTo($schoolterm);
                })->get()->sortBy("student.nompes");
            }elseif(Auth::user()->hasRole("Membro Comissão")){
                $selections = Selection::whereHas("schoolclass", function($query)use($schoolterm){
                    $query->whereBelongsTo(Instructor::where("codpes",Auth::user()->codpes)->first()->department)
                        ->whereBelongsTo($schoolterm);
                    })->get()->sortBy("student.nompes");
            }elseif(Auth::user()->hasRole("Docente")){
                $selections = Selection::whereHas("schoolclass", function($query)use($schoolterm){
                    $query->whereBelongsTo($schoolterm);
                })->whereHas("requisition", function($query){
                    $query->whereBelongsTo(Instructor::where("codpes", Auth::user()->codpes)->first());
                })->get()->sortBy("student.nompes");
            }else{
                abort(403);
            }
        }else{
            abort(403);
        }

        return view('tutors.index', compact(['selections', 'schoolterm']));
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
            // Apaga apenas meses estritamente futuros e ainda não registrados;
            // preserva o mês corrente, os meses passados e as avaliações.
            Frequency::where('student_id', $selection->student_id)
                ->where('school_class_id', $selection->school_class_id)
                ->where('registered', false)
                ->where('month', '>', (int)date('m'))
                ->delete();

            $selection->sitatl = SelectionStatus::Desligado->value;
            $selection->motdes = $validated["motdes"];
            $selection->dtafimvin = date("d/m/Y");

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
    
            Session::flash('alert-success',  ($selection->student->getSexo() == "F" ? "A monitora " : "O monitor ").$selection->student->nome_exibicao." passou a ser voluntári".($selection->student->getSexo() == "F" ? "a." : "o." ));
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
    
            Session::flash('alert-success', ($selection->student->getSexo() == "F" ? "A monitora " : "O monitor " ).$selection->student->nome_exibicao." deixou de ser voluntári".($selection->student->getSexo() == "F" ? "a." : "o." ));
            return back();
        }else{
            Session::flash('alert-warning', 'Esta monitoria encontra-se com status '.$selection->sitatl.'.');
            return back();
        }

    }
}
