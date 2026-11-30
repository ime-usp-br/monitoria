@extends('parent')

@section('title', 'Editar Avaliação de Monitor')

@section('content')
@parent
<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <h1 class='text-center'>
                Editar Avaliação de Monitor
            </h1>

            <h4 class='text-center mb-5'>{{ $selection->schoolclass->schoolterm->period . ' de ' . $selection->schoolclass->schoolterm->year }}</h4>

            <form method="POST"
                action="{{ route('instructorevaluations.update', $selection->instructorevaluation) }}"
            >
                @csrf
                @method("patch")
                @if($requireJustification ?? false)
                    <div class="card mb-3">
                        <div class="card-body">
                            <label class="pb-1" for="justificativa">Justificativa da Secretaria para edição fora do prazo de avaliação:*</label>
                            <textarea class="custom-form-control" name="justificativa" id="justificativa" rows="3" maxlength="1000"
                                {!! \App\Support\FormFeedback::attributes($errors, 'justificativa') !!}
                            >{{ old('justificativa') }}</textarea>
                            @include('partials.fieldError', ['field' => 'justificativa'])
                        </div>
                    </div>
                @endif
                @include('instructorevaluations.partials.form', ['buttonText' => 'Salvar'])
            </form>
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
 @parent
@endsection