<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMailTemplateRequest;
use App\Http\Requests\UpdateMailTemplateRequest;
use App\Http\Requests\TestMailTemplateRequest;
use App\Models\MailTemplate;
use App\Models\Selection;
use App\Models\Frequency;
use Illuminate\Support\Facades\Gate;
use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Mail\NotifyStudentAboutSelectionConfirmation;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Services\AuditLogger;
use App\Support\PublicLink;
use Session;

class MailTemplateController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }

        $mailtemplates = MailTemplate::all();

        return view("mailtemplates.index", compact("mailtemplates"));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }

        $mailtemplate = new MailTemplate;

        return view("mailtemplates.create", compact("mailtemplate"));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreMailTemplateRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreMailTemplateRequest $request)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }
        
        $validated = $request->validated();

        $description_and_class_name = json_decode($validated["description_and_mail_class"], true);
        $validated["description"] = $description_and_class_name['description'];
        $validated["mail_class"] = $description_and_class_name['mail_class'];
        unset($validated["description_and_mail_class"]);
        
        if(MailTemplate::where("name",$validated["name"])->exists()){
            Session::flash('alert-warning', 'Já existe um modelo com esse nome.');
            return back();
        }

        MailTemplate::create($validated);

        Session::flash('alert-success', 'Modelo de e-mail cadastrado com sucesso.');
        return redirect("mailtemplates");
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\MailTemplate  $mailTemplate
     * @return \Illuminate\Http\Response
     */
    public function show(MailTemplate $mailTemplate)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\MailTemplate  $mailTemplate
     * @return \Illuminate\Http\Response
     */
    public function edit(MailTemplate $mailtemplate)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }
        
        return view("mailtemplates.edit", compact("mailtemplate"));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateMailTemplateRequest  $request
     * @param  \App\Models\MailTemplate  $mailTemplate
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateMailTemplateRequest $request, MailTemplate $mailtemplate)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }
        
        $validated = $request->validated();

        $description_and_class_name = json_decode($validated["description_and_mail_class"], true);
        $validated["description"] = $description_and_class_name['description'];
        $validated["mail_class"] = $description_and_class_name['mail_class'];
        unset($validated["description_and_mail_class"]);
        
        if(MailTemplate::where("name",$validated["name"])->where("id", "!=", $mailtemplate->id)->exists()){
            Session::flash('alert-warning', 'Já existe um modelo com esse nome.');
            return back();
        }

        $active = array_key_exists("active", $validated)
            ? (bool) $validated["active"]
            : (bool) $mailtemplate->active;

        if($active && MailTemplate::hasOtherActive($validated["mail_class"], $validated["sending_frequency"], $mailtemplate->id)){
            Session::flash('alert-warning', 'Já existe um modelo ativo para essa aplicação e frequência; não é possível manter dois modelos para o mesmo disparo manual ou agendado.');
            return back();
        }

        if($validated["sending_frequency"]=="Manual"){
            $validated["sending_date"] = null;
            $validated["sending_hour"] = null;
        }

        $validated["active"] = $active;

        $mailtemplate->update($validated);

        Session::flash('alert-success', 'Modelo de e-mail atualizado com sucesso.');
        return redirect("mailtemplates");
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\MailTemplate  $mailTemplate
     * @return \Illuminate\Http\Response
     */
    public function destroy(MailTemplate $mailtemplate)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }

        $mailtemplate->delete();

        return back();
    }

    public function activate(MailTemplate $mailtemplate)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }

        if(! $mailtemplate->hasValidConfiguration()){
            Session::flash('alert-warning', 'O modelo possui aplicação ou frequência inválida e não pode ser ativado.');
            return back();
        }

        if(MailTemplate::hasOtherActive($mailtemplate->mail_class, $mailtemplate->sending_frequency, $mailtemplate->id)){
            Session::flash('alert-warning', 'Já existe um modelo ativo para essa aplicação e frequência; não é possível manter dois modelos para o mesmo disparo manual ou agendado.');
            return back();
        }

        $mailtemplate->active = true;
        $mailtemplate->save();

        return back();
    }

    public function deactivate(MailTemplate $mailtemplate)
    {
        if(!Gate::allows('Editar E-mails')){
            abort(403);
        }

        $mailtemplate->active = false;
        $mailtemplate->save();


        return back();
    }

    public function test(TestMailTemplateRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::findOrFail($validated["mailtemplate_id"]);

        // Revalidação no disparo manual (CTN-026): o status é relido do banco
        // no momento do disparo; modelo inativo não é enviado.
        if(! $mailtemplate->active){
            Session::flash('alert-warning', 'Somente modelos ativos podem ser disparados. Ative o modelo antes de testá-lo.');
            return back();
        }

        if(! $mailtemplate->hasValidConfiguration()){
            Session::flash('alert-warning', 'O modelo possui aplicação ou frequência inválida e não pode ser disparado.');
            return back();
        }

        // O teste vai para o próprio operador. O Form Request já descarta
        // qualquer destinatário enviado no formulário e canonicaliza este
        // campo para o e-mail do usuário autenticado (DTC-016/SEG-011).
        $operatorEmail = trim((string) $validated['email']);

        if(empty($operatorEmail)){
            Session::flash('alert-warning', 'Não foi possível identificar o e-mail do operador para o envio de teste.');
            return back();
        }

        // Link inerte: um clique no e-mail de teste não executa confirmação,
        // avaliação ou registro real (CTN-026).
        $testLink = route('mailtemplates.index', ['teste' => 1]);

        $outbox = app(\App\Services\MailOutboxService::class);
        $dispatched = false;

        if($mailtemplate->mail_class == "NotifyInstructorAboutAttendanceRecord"){
            $frequency = Frequency::whereHas("schoolclass.selections", function($query){
                $query->where("sitatl","Ativo");
            })->first() ?? Frequency::first();

            if(!$frequency){
                Session::flash('alert-warning', 'Não foi encontrada nenhuma frequência para ser usada de exemplo.');
                return back();
            }

            $instructor = $frequency->schoolclass->instructors->first();

            $outbox->queue(
                new NotifyInstructorAboutAttendanceRecord(
                    $frequency,
                    $testLink,
                    $mailtemplate,
                    $instructor
                ),
                $operatorEmail
            );
            $dispatched = true;
        }elseif($mailtemplate->mail_class == "NotifyInstructorAboutSelectAssistant"){
            $selection = Selection::latest()->first();

            if(!$selection){
                Session::flash('alert-warning', 'Não foi encontrado nenhum monitor para ser usado de exemplo.');
                return back();
            }

            $outbox->queue(
                new NotifyInstructorAboutSelectAssistant($selection->schoolclass, $mailtemplate),
                $operatorEmail
            );
            $dispatched = true;
        }elseif($mailtemplate->mail_class == "NotifySelectStudent"){
            $selection = Selection::latest()->first();

            if(!$selection){
                Session::flash('alert-warning', 'Não foi encontrado nenhum monitor para ser usado de exemplo.');
                return back();
            }

            $outbox->queue(
                new NotifySelectStudent($selection->student, $selection->schoolclass, $mailtemplate),
                $operatorEmail
            );
            $dispatched = true;
        }elseif($mailtemplate->mail_class == "NotifyStudentAboutSelectionConfirmation"){
            $selection = Selection::latest()->first();

            if(!$selection){
                Session::flash('alert-warning', 'Não foi encontrado nenhum monitor para ser usado de exemplo.');
                return back();
            }

            $outbox->queue(
                new NotifyStudentAboutSelectionConfirmation(
                    $selection,
                    $testLink,
                    $mailtemplate
                ),
                $operatorEmail
            );
            $dispatched = true;
        }elseif($mailtemplate->mail_class == "NotifyStudentAboutSelfEvaluation"){
            $selection = Selection::latest()->first();

            if(!$selection){
                Session::flash('alert-warning', 'Não foi encontrado nenhum monitor para ser usado de exemplo.');
                return back();
            }

            $outbox->queue(
                new NotifyStudentAboutSelfEvaluation(
                    $selection,
                    $testLink,
                    $mailtemplate
                ),
                $operatorEmail
            );
            $dispatched = true;
        }elseif($mailtemplate->mail_class == "NotifyInstructorAboutEvaluation"){
            $selection = Selection::latest()->first();

            if(!$selection){
                Session::flash('alert-warning', 'Não foi encontrado nenhum monitor para ser usado de exemplo.');
                return back();
            }

            $outbox->queue(
                new NotifyInstructorAboutEvaluation(
                    $selection,
                    $testLink,
                    $mailtemplate
                ),
                $operatorEmail
            );
            $dispatched = true;
        }

        if(! $dispatched){
            Session::flash('alert-warning', 'Este modelo não possui um cenário de teste disponível.');
            return back();
        }

        app(AuditLogger::class)->record(
            'mail_template.tested',
            MailTemplate::class,
            $mailtemplate->getKey(),
            null,
            [
                'recipient' => $operatorEmail,
                'mail_class' => $mailtemplate->mail_class,
                'sending_frequency' => $mailtemplate->sending_frequency,
                'test_link' => $testLink,
            ]
        );

        Session::flash('alert-info', 'O e-mail de teste foi enviado com sucesso.');
        return back();
    }
}
