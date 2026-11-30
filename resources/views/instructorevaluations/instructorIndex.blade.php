@extends('parent')

@section('title', 'Avaliações dos Monitores')

@section('content')
@parent
@php($evaluationTerm = app(\App\Services\SchoolTermLocator::class)->activeWindowFor('avaliacao'))
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Avaliações dos Monitores</h1>

            @if (count($selections) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Avaliações dos monitores</caption>
                    <thead>
                    <tr>
                        <th scope="col">Código da Disciplina</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Monitor</th>
                        <th scope="col">Data</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                        </thead>
                    @foreach($selections as $selection)
                        <tr class="text-center">
                            <td>{{ $selection->schoolclass->coddis }}</td>
                            <td>{{ $selection->schoolclass->nomdis }}</td>
                            <td>{{ $selection->student->nome_exibicao }}</td>
                            <td>{{ $selection->schoolclass->schoolterm->period }} de {{ $selection->schoolclass->schoolterm->year }}</td>
                            <td>{{ $selection->sitatl }}</td>
                            <td>
                                @if($selection->instructorevaluation)
                                    <a href="{{ route('instructorevaluations.show', $selection->instructorevaluation) }}" class="btn btn-outline-dark btn-sm">Visualizar</a>
                                @endif
                                @if($evaluationTerm)
                                    @if($selection->schoolclass->schoolterm->id == $evaluationTerm->id)
                                        @if($selection->instructorevaluation)
                                            <a href="{{ route('instructorevaluations.edit', $selection->instructorevaluation) }}" class="btn btn-outline-dark btn-sm">Editar</a>
                                        @else
                                            <form action="{{ route('instructorevaluations.create') }}" method="GET">
                                                <input name="selectionID" value="{{$selection->id}}" type="hidden">
                                                <button class="btn btn-outline-dark btn-sm" type="submit">Gerar</button>

                                            </form>
                                        @endif
                                    @endif
                                @else
                                    @if(!$selection->instructorevaluation)
                                        @if($selection->sitatl == "Concluido")
                                            Monitoria concluída sem relatório de Atividades
                                        @elseif($selection->sitatl == "Ativo")
                                            Período de avaliação de {{ $selection->schoolclass->schoolterm->start_date_evaluations." à ".$selection->schoolclass->schoolterm->end_date_evaluations}}
                                        @endif
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach

                </table>
            @else
                <p class="text-center">Você não é responsável por nenhum monitor</p>
            @endif
        </div>
    </div>
</div>
@endsection 