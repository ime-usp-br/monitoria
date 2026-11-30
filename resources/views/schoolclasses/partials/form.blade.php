@php
    $createRequired = $buttonText === "Cadastrar" ? "required" : "";
@endphp

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="codtur">Código da Turma {{ $buttonText === "Cadastrar" ? "*":"" }}</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:200px;" type="text" name="codtur" id="codtur"
            inputmode="numeric" pattern="[0-9]+" title="Informe apenas dígitos" {{ $createRequired }}
            value="{{ old('codtur') ?? $turma->codtur ?? '' }}" {{ $buttonText === "Editar" ? "disabled":"" }}
            {!! \App\Support\FormFeedback::attributes($errors, 'codtur') !!}
        />
        @include('partials.fieldError', ['field' => 'codtur'])
    </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="coddis">Código da Disciplina {{ $buttonText === "Cadastrar" ? "*":"" }}</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:200px;" type="text" name="coddis" id="coddis"
            {{ $createRequired }}
            value="{{ old('coddis') ?? $turma->coddis ?? ''}}" {{ $buttonText === "Editar" ? "disabled":"" }}
            {!! \App\Support\FormFeedback::attributes($errors, 'coddis') !!}
        />
        @include('partials.fieldError', ['field' => 'coddis'])
    </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="nomdis">Nome da Disciplina {{ $buttonText === "Cadastrar" ? "*":"" }}</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:520px;" type="text" name="nomdis" id="nomdis"
            {{ $createRequired }}
            value="{{ old('nomdis') ?? $turma->nomdis ?? ''}}" {{ $buttonText === "Editar" ? "disabled":"" }}
            {!! \App\Support\FormFeedback::attributes($errors, 'nomdis') !!}
        />
        @include('partials.fieldError', ['field' => 'nomdis'])
    </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="tiptur">Tipo da Turma {{ $buttonText === "Cadastrar" ? "*":"" }}</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:200px;" type="text" name="tiptur" id="tiptur"
            {{ $createRequired }}
            value="{{ old('tiptur') ?? $turma->tiptur ?? ''}}" {{ $buttonText === "Editar" ? "disabled":"" }}
            {!! \App\Support\FormFeedback::attributes($errors, 'tiptur') !!}
        />
        @include('partials.fieldError', ['field' => 'tiptur'])
    </div>
</div>
@if ($buttonText === "Cadastrar")
<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="department_id" >Departamento *</label>
    </div>
    <div class="col-12 col-md-6">
        <select id="department_id" name="department_id" class="custom-form-control" style="max-width:520px;" required
            {!! \App\Support\FormFeedback::attributes($errors, 'department_id') !!}
        >
                <option value="" {{ old('department_id') ? '' : 'selected'}}></option>
            @foreach(App\Models\Department::where('sglund', 'IME')->get() as $department)
                <option value={{ $department->id }} {{ old('department_id') == $department->id ? 'selected' : ''}}>Departamento de {{ $department->nomset }}</option>
            @endforeach
        </select>
        @include('partials.fieldError', ['field' => 'department_id'])
    </div>
</div>
@endif
<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <span class="font-weight-bold">Horários</span>
    </div>
    <div class="col-12 col-md-6">
        <span id="count-classSchedule" value=0>
        @foreach($turma->classschedules as $horario)
            <div id="horario-{{ $horario->id }}">
                <input id="horarios[{{$horario->id}}][diasmnocp]" name="horarios[{{$horario->id}}][diasmnocp]" type="hidden" value={{ $horario->diasmnocp }}>
                <input id="horarios[{{$horario->id}}][horent]" name="horarios[{{$horario->id}}][horent]" type="hidden" value={{ $horario->horent }}>
                <input id="horarios[{{$horario->id}}][horsai]" name="horarios[{{$horario->id}}][horsai]" type="hidden" value={{ $horario->horsai }}>
                <label id="label-horario-{{$horario->id}}" class="font-weight-normal">{{ $horario->diasmnocp . ' ' . $horario->horent . ' ' . $horario->horsai }}</label>

                <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"
                    style="padding-left:0px"
                    id="btn-remove-horario-{{ $horario->id }}"
                    data-remove-horario="{{ $horario->id }}"
                    title="Remover" aria-label="Remover horário"
                >
                    <i class="fas fa-trash-alt"></i>
                </button>
                <br/>
            </div>
        @endforeach

        <div id="novos-horarios"></div>
        <label class="font-weight-normal">Adicionar horário</label>
        <input id="count-new-classSchedule" value=0 type="hidden" disabled>
        <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none" id="btn-addCassSchedule"
            data-toggle="modal" data-target="#addClassScheduleModal"
            title="Adicionar" aria-label="Adicionar horário">
            <i class="fas fa-plus-circle"></i>
        </button>

        @include('partials.fieldError', ['field' => 'horarios'])
        </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <span class="font-weight-bold">Professor(a)</span>
    </div>
    <div class="col-12 col-md-6" aria-required="true">
        @foreach($turma->instructors as $instrutor)
            <div id="instrutor-{{ $instrutor->id }}">
                <input id="instrutores[{{$instrutor->id}}][codpes]" name="instrutores[{{$instrutor->id}}][codpes]" type="hidden" value="{{ $instrutor->codpes }}">
                <label id="label-instrutor-{{ $instrutor->id }}" class="font-weight-normal">{{ $instrutor->nome_exibicao }}</label>

                <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"
                    style="padding-left:0px"
                    id="btn-remove-instrutor-{{ $instrutor->id }}"
                    data-remove-instrutor="{{ $instrutor->id }}"
                    title="Remover" aria-label="Remover professor(a)"
                >
                    <i class="fas fa-trash-alt"></i>
                </button>
                <br/>
            </div>
        @endforeach

        <div id="novos-instrutores"></div>
        <label class="font-weight-normal">Adicionar professor(a)</label>
        <input id="count-new-instructor" value=0 type="hidden" disabled>
        <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none" id="btn-addInstructor"
            data-toggle="modal" data-target="#addInstructorModal"
            title="Adicionar" aria-label="Adicionar professor(a)">
            <i class="fas fa-plus-circle"></i>
        </button>

        @include('partials.fieldError', ['field' => 'instrutores'])
        </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="dtainitur">Início *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="dtainitur" id="dtainitur" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('dtainitur') ?? $turma->dtainitur ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'dtainitur') !!}
        />
        @include('partials.fieldError', ['field' => 'dtainitur'])
    </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="dtafimtur">Fim *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="dtafimtur" id="dtafimtur" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('dtafimtur') ?? $turma->dtafimtur ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'dtafimtur') !!}
        />
        @include('partials.fieldError', ['field' => 'dtafimtur'])
    </div>
</div>


<div class="row custom-form-group justify-content-center">
    <div class="col-sm-6 text-center text-sm-right my-1">
        <button type="submit" class="btn btn-outline-dark">
            {{ $buttonText }}
        </button>
    </div>
    <div class="col-sm-6 text-center text-sm-left my-1">
        <a class="btn btn-outline-dark"
            href="{{ route('schoolclasses.index') }}"
        >
            Cancelar
        </a>
    </div>
</div>
