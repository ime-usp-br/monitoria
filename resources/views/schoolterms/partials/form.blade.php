<div class="row custom-form-group justify-content-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="year">Ano *</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:200px;" type="number" min="1" step="1" required
            name="year" id="year"
            value='{{ old('year', $periodo->year ?? "") }}'
            {!! \App\Support\FormFeedback::attributes($errors, 'year') !!}
        />
        @include('partials.fieldError', ['field' => 'year'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="period">Período *</label>
    </div>
    <div class="col-12 col-md-6">
        <select class="custom-form-control" style="max-width:200px;" name="period"
            id="period" required
            {!! \App\Support\FormFeedback::attributes($errors, 'period') !!}
        >
            <option value="" {{ ( $periodo->period) ? '' : 'selected'}}></option>

            @foreach ([
                        '1° Semestre',
                        '2° Semestre',
                     ] as $period)
                <option value="{{ $period }}" {{ ( $periodo->period === $period) ? 'selected' : ''}}>{{ $period }}</option>
            @endforeach
        </select>
        @include('partials.fieldError', ['field' => 'period'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="status">Estado *</label>
    </div>
    <div class="col-12 col-md-6">
        <select class="custom-form-control" style="max-width:250px;" name="status"
            id="status" required
            {!! \App\Support\FormFeedback::attributes($errors, 'status') !!}
        >
            <option value="" {{ ( $periodo->status) ? '' : 'selected'}}></option>

            @foreach ([
                        'Em Preparação',
                        'Em Andamento',
                        'Encerrado',
                     ] as $status)
                <option value="{{ $status }}" {{ ( $periodo->status === $status) ? 'selected' : ''}}>{{ $status }}</option>
            @endforeach
        </select>
        @include('partials.fieldError', ['field' => 'status'])
        <small class="form-text text-muted">
            Em Preparação: organização do próximo semestre (máximo 1).
            Em Andamento: aulas em curso (máximo 1).
            Encerrado: consulta histórica (sem limite).
        </small>
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="justificativa">Justificativa de reabertura</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:400px;" type="text" name="justificativa" id="justificativa"
            value="{{ old('justificativa') }}"
            maxlength="{{ config('monitoria.forms.school_term_justificativa_max', 500) }}"
            placeholder="Obrigatória apenas para reabertura/ajuste por Admin"
            {!! \App\Support\FormFeedback::attributes($errors, 'justificativa') !!}
        />
        @include('partials.fieldError', ['field' => 'justificativa'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="max_enrollments">Máximo de inscrições por aluno *</label>
    </div>
    <div class="col-12 col-md-6">
        <input class="custom-form-control" style="max-width:200px;" type="number" min="1" step="1" required
            name="max_enrollments" id="max_enrollments"
            value='{{ old('max_enrollments', $periodo->max_enrollments ?? "") }}'
            {!! \App\Support\FormFeedback::attributes($errors, 'max_enrollments') !!}
        />
        @include('partials.fieldError', ['field' => 'max_enrollments'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="started_at">Data inicial *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="started_at" id="started_at" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('started_at') ?? $periodo->started_at ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'started_at') !!}
        />
        @include('partials.fieldError', ['field' => 'started_at'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="finished_at">Data final *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="finished_at" id="finished_at" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{  old('finished_at') ?? $periodo->finished_at ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'finished_at') !!}
        />
        @include('partials.fieldError', ['field' => 'finished_at'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="start_date_evaluations">Data inicial de avaliação *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="start_date_evaluations" id="start_date_evaluations" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('start_date_evaluations') ?? $periodo->start_date_evaluations ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'start_date_evaluations') !!}
        />
        @include('partials.fieldError', ['field' => 'start_date_evaluations'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="end_date_evaluations">Data final de avaliação *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="end_date_evaluations" id="end_date_evaluations" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{  old('end_date_evaluations') ?? $periodo->end_date_evaluations ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'end_date_evaluations') !!}
        />
        @include('partials.fieldError', ['field' => 'end_date_evaluations'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="start_date_requisitions">Data inicial dos pedidos pelos docentes *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="start_date_requisitions" id="start_date_requisitions" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('start_date_requisitions') ?? $periodo->start_date_requisitions ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'start_date_requisitions') !!}
        />
        @include('partials.fieldError', ['field' => 'start_date_requisitions'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="end_date_requisitions">Data final dos pedidos pelos docentes *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="end_date_requisitions" id="end_date_requisitions" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{  old('end_date_requisitions') ?? $periodo->end_date_requisitions ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'end_date_requisitions') !!}
        />
        @include('partials.fieldError', ['field' => 'end_date_requisitions'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="start_date_enrollments">Data inicial das inscrições pelos alunos *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="start_date_enrollments" id="start_date_enrollments" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{ old('start_date_enrollments') ?? $periodo->start_date_enrollments ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'start_date_enrollments') !!}
        />
        @include('partials.fieldError', ['field' => 'start_date_enrollments'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="end_date_enrollments">Data final das inscrições pelos alunos *</label>
    </div>

    <div class="col-12 col-md-6" style="white-space: nowrap;">
        <input class="custom-form-control custom-datepicker" style="max-width:200px;"
            type="text" name="end_date_enrollments" id="end_date_enrollments" autocomplete="off" placeholder="dd/mm/aaaa"
            pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required
            value="{{  old('end_date_enrollments') ?? $periodo->end_date_enrollments ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'end_date_enrollments') !!}
        />
        @include('partials.fieldError', ['field' => 'end_date_enrollments'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-md-6 text-md-right">
        <label for="public_notice_file">Edital em PDF (até 1 MB) {{ $buttonText === 'Cadastrar' ? '*' : '' }}</label>
    </div>

    <div class="col-12 col-md-6">
        <input id="public_notice_file" class="custom-form-input2" type='file' name='public_notice'
            accept="application/pdf" {{ $buttonText === 'Cadastrar' ? 'required' : '' }}
            value="{{  old('public_notice_file') ?? $periodo->public_notice_file_path ?? ''}}"
            {!! \App\Support\FormFeedback::attributes($errors, 'public_notice') !!}
        >
        <small class="form-text text-muted">Arquivo PDF de até 1 MB.</small>
        @include('partials.fieldError', ['field' => 'public_notice'])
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
            href="{{ route('schoolterms.index') }}"
        >
            Cancelar
        </a>
    </div>
</div>
