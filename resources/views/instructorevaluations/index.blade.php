@extends('parent')

@section('title', 'Avaliações dos Docentes')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-12">
            <h1 class='text-center mb-5'>Avaliações dos Docentes</h1>

            @if($schoolterm)
                <h4 class='text-center mb-5'>{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h4>
            @endif

            @include('instructorevaluations.modals.chooseSchoolTerm')

            <p class="text-right">
                <button type="button"  id="btn-chooseSchoolTermModal"
                    class="btn btn-outline-primary"
                    data-toggle="modal"
                    data-target="#chooseSchoolTermModal"
                    title="Escolher Semestre" aria-label="Escolher Semestre" 
                >
                    Escolher Semestre
                </button>
            </p>

            <form method="GET" action="{{ route('instructorevaluations.index') }}" class="form-inline justify-content-center mb-3">
                @if($schoolterm)
                    <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                @endif
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou docente">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($ies) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Avaliações dos docentes</caption>
                    <thead>
                    <tr>
                        <th scope="col">Professor Responsável</th>
                        <th scope="col">Monitor</th>
                        <th scope="col">Código<br> da<br> Disciplina</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                        </thead>
                    @foreach($ies as $ie)
                        <tr style="font-size:12px;">
                            <td>{{ $ie->instructor->nome_exibicao }}</td>
                            <td>{{ $ie->student->nome_exibicao }}</td>
                            <td class="text-center">{{ $ie->schoolclass->coddis }}</td>
                            <td>{{ $ie->schoolclass->nomdis }}</td>
                            <td class="text-center"><a href="{{ route('instructorevaluations.show', $ie) }}" class="btn btn-outline-dark btn-sm">Visualizar</a></td>
                        </tr>
                    @endforeach
                </table>

                {{ $ies->links() }}
            @else
                <p class="text-center">Não há auto avaliações cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection