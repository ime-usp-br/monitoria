@php
    $mailNameMax = (int) config('monitoria.forms.mail_template_name_max', 255);
    $mailSubjectMax = (int) config('monitoria.forms.mail_template_subject_max', 256);
    $mailBodyMax = (int) config('monitoria.forms.mail_template_body_max', 8192);
@endphp

<div class="custom-form-group align-items-center">
    <div class="col-md-12 text-lg-left">
        <label for="name">Nome do Modelo*:</label>
    </div>
    <div class="col-md-12">
        <input class="custom-form-control" type="text" name="name" id="name"
            maxlength="{{ $mailNameMax }}" required
            value="{{ old('name') ?? $mailtemplate->name ?? ''}}" 
            {!! \App\Support\FormFeedback::attributes($errors, 'name') !!}
        />
        @include('partials.fieldError', ['field' => 'name'])
    </div>
</div>

<div class="custom-form-group align-items-center">
    <div class="col-md-12 text-lg-left">
        <label for="description_and_mail_class">Aplicação*:</label>
    </div>
    <div class="col-md-12">
        <select class="custom-form-control" name="description_and_mail_class" id="description_and_mail_class" required
            {!! \App\Support\FormFeedback::attributes($errors, 'description_and_mail_class') !!}
        >
                <option value="" {{ ($mailtemplate->mail_class) ? '' : 'selected'}}></option>

            @foreach ([
                        "E-mail enviado aos professores ao final do processo de seleção"=>"NotifyInstructorAboutSelectAssistant",
                        "E-mail enviado aos monitores ao final do processo de seleção"=>"NotifySelectStudent",
                        "E-mail de convocação para o aluno confirmar/recusar a vaga de monitoria"=>"NotifyStudentAboutSelectionConfirmation",
                        "E-mail enviado aos professores sobre o registro de frequência dos monitores"=>"NotifyInstructorAboutAttendanceRecord",
                        "E-mail enviado aos monitores sobre a auto avaliação"=>"NotifyStudentAboutSelfEvaluation",
                        "E-mail enviado aos professores sobre a avaliação dos monitores"=>"NotifyInstructorAboutEvaluation",
                        "E-mail enviado à Secretaria sobre a solicitação de Atestado de Monitoria"=>"NotifyCertificateRequest",
                     ] as $key=>$value)
                <option value='{"description":"{{$key}}","mail_class":"{{$value}}"}' {{ ( $mailtemplate->mail_class === $value) ? 'selected' : ''}}>{{ $key }}</option>
            @endforeach
        </select>
        @include('partials.fieldError', ['field' => 'description_and_mail_class'])
    </div>
</div>

<div class="row custom-form-group">
    <div class="col-md">
        <div class="col-md-12 text-lg-left">
            <label for="sending_frequency">Frequência de envio*:</label>
        </div>
        <div class="col-md-10">
            <select class="custom-form-control" name="sending_frequency" id="sending_frequency" required
                {!! \App\Support\FormFeedback::attributes($errors, 'sending_frequency') !!}
            >
                    <option value="" {{ ($mailtemplate->sending_frequency) ? '' : 'selected'}}></option>

                @foreach (config('monitoria.forms.mail_frequencies', [
                            "Manual",
                            "Única",
                            "Mensal",
                            "Inicio do período de avaliação",
                            "Final do período de avaliação"
                        ]) as $frequency)
                    <option value='{{$frequency}}' {{ ( $mailtemplate->sending_frequency === $frequency) ? 'selected' : ''}}>{{ $frequency }}</option>
                @endforeach
            </select>
            @include('partials.fieldError', ['field' => 'sending_frequency'])
        </div>
    </div>
    <div id="date-div" class="col-md">
        @if($mailtemplate->sending_frequency == "Única")
            <div class="col-12 text-left">
                <label for="sending_date">Data*:</label>
            </div>
            <div class="col-12">
                <input  class="custom-form-control custom-datepicker" style="max-width:130px" name="sending_date" autocomplete="off" id="sending_date" value="{{ old('sending_date', $mailtemplate->sending_date) }}"
                    pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
                    {!! \App\Support\FormFeedback::attributes($errors, 'sending_date') !!}
                >
            </div>
        @elseif($mailtemplate->sending_frequency == "Mensal")
            <div class="col-12 text-left">
                <label for="sending_date">Dia*:</label>
            </div>
            <div class="col-12">
                <input  class="custom-form-control" style="max-width:80px" type="number" min="1" max="31" step="1" required
                    name="sending_date" id="sending_date" value="{{ old('sending_date', $mailtemplate->sending_date) }}"
                    {!! \App\Support\FormFeedback::attributes($errors, 'sending_date') !!}
                >
            </div>
        @elseif($mailtemplate->sending_frequency == "Inicio do período de avaliação")
            <div class="col-12 text-left">
                <label for="sending_date">Dias após o inicio do período*:</label>
            </div>
            <div class="col-12">
                <input  class="custom-form-control" style="max-width:80px" type="number" min="0" step="1" required
                    name="sending_date" id="sending_date" value="{{ old('sending_date', $mailtemplate->sending_date) }}"
                    {!! \App\Support\FormFeedback::attributes($errors, 'sending_date') !!}
                >
            </div>
        @elseif($mailtemplate->sending_frequency == "Final do período de avaliação")
            <div class="col-12 text-left">
                <label for="sending_date">Dias antes do final do período*:</label>
            </div>
            <div class="col-12">
                <input  class="custom-form-control" style="max-width:80px" type="number" min="0" step="1" required
                    name="sending_date" id="sending_date" value="{{ old('sending_date', $mailtemplate->sending_date) }}"
                    {!! \App\Support\FormFeedback::attributes($errors, 'sending_date') !!}
                >
            </div>
        @endif
        @include('partials.fieldError', ['field' => 'sending_date'])
    </div>
    <div id="hour-div" class="col-md">
        @if($mailtemplate->sending_frequency != "Manual")
            <div class="col-12 text-left">
                <label for="sending_hour">Hora*:</label>
            </div>
            <div class="col-12">
                <input class="custom-form-control" style="max-width:100px" name="sending_hour" type="time" id="sending_hour" value="{{ old('sending_hour', $mailtemplate->sending_hour) }}" required
                    {!! \App\Support\FormFeedback::attributes($errors, 'sending_hour') !!}
                >
            </div>
        @endif
        @include('partials.fieldError', ['field' => 'sending_hour'])
    </div>
</div>

<div class="custom-form-group align-items-center">
    <div class="col-md-12 text-lg-left">
        <label for="subject">Assunto*:</label>
    </div>
    <div class="col-md-12">
        <input class="custom-form-control" type="text" name="subject" id="subject"
            maxlength="{{ $mailSubjectMax }}" required
            value="{{ old('subject') ?? $mailtemplate->subject ?? ''}}" 
            {!! \App\Support\FormFeedback::attributes($errors, 'subject') !!}
        />
        @include('partials.fieldError', ['field' => 'subject'])
    </div>
</div>

<div class="custom-form-group align-items-center">
    <div class="col-md-12 text-lg-left">
        <label for="bodymailtemplate">Corpo*:</label>
        <button type="button" class="btn btn-link p-0" style="cursor: pointer;"
            data-toggle="modal"
            data-target="#instructionsForUseModal"
            title="Instruções de uso do e-mail" aria-label="Instruções de uso do e-mail" 
        >
            <i class="icon-code"></i>
            Instruções de Uso
        </button>
    </div>
    <div class="col-md-12">
        <textarea class="custom-form-control" name="body" id="bodymailtemplate" maxlength="{{ $mailBodyMax }}" required
            {!! \App\Support\FormFeedback::attributes($errors, 'body') !!}
        >{{ old('body') ?? $mailtemplate->body ?? ''}}</textarea>
        @include('partials.fieldError', ['field' => 'body'])
    </div>
</div>

<div class="row">
    <div class="col-4 d-none d-lg-block"></div>
    <div class="col-md-12 col-lg-6">
        <button type="submit" class="btn btn-outline-dark">
            {{ $buttonText }}
        </button>
        <a class="btn btn-outline-dark"
            href="{{ route('mailtemplates.index') }}"
        >
            Cancelar
        </a>
    </div>
</div>