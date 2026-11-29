@extends('parent')

@section('title', 'Cadastrar Avaliação de Monitor')

@section('content')
@parent
<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <h1 class='text-center'>
                Cadastrar Avaliação de Monitor
            </h1>

            <h4 class='text-center mb-5'>{{ $selection->schoolclass->schoolterm->period . ' de ' . $selection->schoolclass->schoolterm->year }}</h4>

            <form method="POST"
                action="{{ $storeUrl }}"
            >
                @csrf
                <input name="selection_id" value="{{$selection->id}}" type="hidden">

                @include('instructorevaluations.partials.form', ['buttonText' => 'Cadastrar'])
            </form>
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
 @parent
@endsection