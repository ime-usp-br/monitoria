@extends('parent')

@section('title', 'Auto Avaliações')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-12">
            <h1 class='text-center mb-5'>Relatórios das Atividades Desenvolvidas</h1>

            @if($schoolterm)
                <h4 class='text-center mb-5'>{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h4>
            @endif

            @include('selfevaluations.modals.chooseSchoolTerm')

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

            <form method="GET" action="{{ route('selfevaluations.index') }}" class="form-inline justify-content-center mb-3">
                @if($schoolterm)
                    <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                @endif
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou docente">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($ses) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Autoavaliações dos monitores</caption>
                    <thead>
                    <tr>
                        <th scope="col">Monitor</th>
                        <th scope="col">Professor Responsável</th>
                        <th scope="col">Código<br> da<br> Disciplina</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                        </thead>
                    @foreach($ses as $se)
                        <tr style="font-size:12px;">
                            <td>{{ $se->student->nome_exibicao }}</td>
                            <td>{{ $se->selection->requisition->instructor->nome_exibicao }}</td>
                            <td class="text-center">{{ $se->schoolclass->coddis }}</td>
                            <td>{{ $se->schoolclass->nomdis }}</td>
                            <td class="text-center"><a href="{{ route('selfevaluations.show', $se) }}" class="btn btn-outline-dark btn-sm">Visualizar</a></td>
                        </tr>
                    @endforeach
                </table>

                {{ $ses->links() }}
            @else
                <p class="text-center">Não há auto avaliações cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection