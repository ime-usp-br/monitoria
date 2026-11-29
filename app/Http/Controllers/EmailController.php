<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Requests\TriggerSelectionsRequest;
use App\Http\Requests\TriggerSelectionConfirmationsRequest;
use App\Http\Requests\TriggerAttendanceRecordsRequest;
use App\Http\Requests\TriggerSelfEvaluationsRequest;
use App\Http\Requests\TriggerInstructorEvaluationsRequest;
use App\Http\Requests\IndexAttendanceRecordsRequest;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Services\MailOutboxService;
use Illuminate\Support\Facades\Gate;
use \Illuminate\Support\Facades\URL;
use App\Models\SchoolClass;
use App\Models\MailTemplate;
use App\Models\SchoolTerm;
use App\Models\Frequency;
use App\Models\Selection;
use App\Enums\SelectionStatus;
use App\Services\SchoolTermLocator;
use App\Services\SelectionConfirmationService;
use Illuminate\Validation\ValidationException;
use Session;

class EmailController extends Controller
{
    public function index()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        return view('emails.index');
    }

    public function indexSelections()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $turmas = SchoolClass::whereBelongsTo($schoolterm)->whereHas('selections')->get();

        return view('emails.indexSelections', compact(["turmas", "schoolterm"]));
    }

    public function indexSelectionConfirmations()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $selections = Selection::where('sitatl', SelectionStatus::AguardandoConfirmacao->value)
            ->whereHas('schoolclass', function($query) use ($schoolterm){
                $query->whereBelongsTo($schoolterm);
            })->get()->sortBy('student.nompes');

        return view('emails.indexSelectionConfirmations', compact(['selections', 'schoolterm']));
    }

    public function triggerSelectionConfirmations(TriggerSelectionConfirmationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();
        $selections = Selection::whereIn('id', $validated['selections_id'])->get();

        try {
            $sent = app(SelectionConfirmationService::class)->sendBatch($selections, request()->user());
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        }

        Session::flash('alert-info', $sent.' convocação(ões) adicionada(s) à fila de envio.');
        return back();
    }
    
    public function indexAttendanceRecords(IndexAttendanceRecordsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('frequencia');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $months = $schoolterm->period == "1° Semestre" ? [3,4,5,6] : [8,9,10,11];

        $validated = $request->validated();

        if(isset($validated['month'])){
            if(in_array($validated['month'], $months)){
                $month = $validated["month"];
            }else{
                Session::flash('alert-warning', 'Mês invalido para o '.$schoolterm->period.'.');
                return back();
            }
        }else{
            $month = date("d") >= 20 ? date("m") : ((int)date("m"))-1; 
            if(!in_array($month, $months)){
                $month_for_comparison_str = str_pad((int)$month, 2, '0', STR_PAD_LEFT);
                $current_year_for_comparison = date("Y");
                if ((int)$month == 0 && (int)date("m") == 1 && (int)date("d") < 20) {
                    $current_year_for_comparison = (int)date("Y") - 1;
                    $month_for_comparison_str = "12";
                }


                if($current_year_for_comparison."-".$month_for_comparison_str < $schoolterm->year."-".str_pad($months[0], 2, '0', STR_PAD_LEFT)){
                    $month = $months[0];
                }elseif($current_year_for_comparison."-".$month_for_comparison_str > $schoolterm->year."-".str_pad($months[3], 2, '0', STR_PAD_LEFT)){
                    $month = $months[3];
                }
            }
        }

        $month = (int)$month;

        $frequencies = Frequency::where('month', $month)
        ->where('registered', false)
        ->whereHas('schoolclass.schoolterm', function ($query) use ($schoolterm) {
            $query->where('id', $schoolterm->id);
        })
        ->whereHas('student.selections', function ($query) {
            $query->where('sitatl', 'Ativo')
                  ->whereColumn('selections.school_class_id', 'frequencies.school_class_id');
        })
        ->get()->sortBy('student.nompes');

        return view('emails.indexAttendanceRecords', compact(["schoolterm","frequencies", "month"]));
    }

    public function indexSelfEvaluations()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('avaliacao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $selections = Selection::whereHas("schoolclass", function($query)use($schoolterm){
            $query->whereBelongsTo($schoolterm);
        })->whereIn("sitatl", [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->doesntHave("selfevaluation")->get()->sortBy("student.nompes");

        return view('emails.indexSelfEvaluations', compact(["schoolterm", "selections"]));
    }

    public function indexInstructorEvaluations()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('avaliacao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $selections = Selection::whereHas("schoolclass", function($query)use($schoolterm){
            $query->whereBelongsTo($schoolterm);
        })->whereIn("sitatl", [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->doesntHave("instructorevaluation")->get()->sortBy("requisition.instructor.nompes");

        return view('emails.indexInstructorEvaluations', compact(["schoolterm", "selections"]));
    }

    public function triggerSelections(TriggerSelectionsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();
        
        $mailtemplate_instructor = MailTemplate::where("mail_class", "NotifyInstructorAboutSelectAssistant")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate_instructor){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre o resultado da seleção.');
            return back();
        }
        
        $mailtemplate_tutor = MailTemplate::where("mail_class", "NotifySelectStudent")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate_tutor){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os monitores sobre o resultado da seleção.');
            return back();
        }

        foreach($validated['school_classes_id'] as $id){
            $turma = SchoolClass::find($id);

            foreach($turma->instructors as $docente){
                if(empty($docente->codema)){
                    continue;
                }

                app(MailOutboxService::class)->queue(
                    new NotifyInstructorAboutSelectAssistant($turma, $mailtemplate_instructor),
                    $docente->codema
                );
            }

            foreach($turma->selections as $selecao){
                if(empty($selecao->student->codema)){
                    continue;
                }

                app(MailOutboxService::class)->queue(
                    new NotifySelectStudent($selecao->student, $turma, $mailtemplate_tutor),
                    $selecao->student->codema
                );
            }
        }
        Session::flash('alert-info', 'Os emails foram adicionados a fila e serão enviados assim que possível');
        return back();
    }

    public function triggerAttendanceRecords(TriggerAttendanceRecordsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyInstructorAboutAttendanceRecord")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre a frequência dos monitores.');
            return back();
        }

        foreach($validated["frequencies_id"] as $id){
            $frequency = Frequency::find($id);

            $ativa = $frequency?->schoolclass?->selections()
                ->where('student_id', $frequency->student_id)
                ->where('sitatl', 'Ativo')
                ->exists();

            if(!$frequency || !$ativa){
                continue;
            }

            $link = URL::signedRoute('frequencies.show', [
                'schoolclass' => $frequency->schoolclass->id,
                'tutor' => $frequency->student->id,
            ]);

            foreach($frequency->schoolclass->instructors as $docente){
                if(empty($docente->codema)){
                    continue;
                }

                app(MailOutboxService::class)->queue(
                    new NotifyInstructorAboutAttendanceRecord($frequency, $link, $mailtemplate, $docente),
                    $docente->codema
                );
            }
        }
        Session::flash('alert-info', 'Os emails foram adicionados a fila e serão enviados assim que possível');
        return back();
    }

    public function triggerSelfEvaluations(TriggerSelfEvaluationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyStudentAboutSelfEvaluation")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os monitores sobre a auto avaliação.');
            return back();
        }

        foreach($validated["selections_id"] as $id){
            $selection = Selection::find($id);

            if(!$selection || empty($selection->student->codema)){
                continue;
            }

            app(MailOutboxService::class)->queue(
                new NotifyStudentAboutSelfEvaluation(
                    $selection,
                    URL::signedRoute('selfevaluations.create', ['selectionID' => $selection->id]),
                    $mailtemplate
                ),
                $selection->student->codema
            );
        }

        Session::flash('alert-info', 'Os emails foram adicionados a fila e serão enviados assim que possível');
        return back();
    }

    public function triggerInstructorEvaluations(TriggerInstructorEvaluationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyInstructorAboutEvaluation")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre a avaliação.');
            return back();
        }

        foreach($validated["selections_id"] as $id){
            $selection = Selection::find($id);

            if(!$selection || $selection->sitatl !== 'Ativo'){
                continue;
            }

            $link = URL::signedRoute('instructorevaluations.create', ['selectionID' => $selection->id]);

            foreach($selection->schoolclass->instructors as $docente){
                if(empty($docente->codema)){
                    continue;
                }

                app(MailOutboxService::class)->queue(
                    new NotifyInstructorAboutEvaluation($selection, $link, $mailtemplate, $docente),
                    $docente->codema
                );
            }
        }
        Session::flash('alert-info', 'Os emails foram adicionados a fila e serão enviados assim que possível');
        return back();
    }
}
