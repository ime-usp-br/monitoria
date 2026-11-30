@extends('parent')

@section('title', 'Seleção de Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Seleção de Monitores</h1>
            @if(Auth::user()->hasRole(['Secretaria', 'Administrador', 'Presidente de Comissão']))
                <h4 class='text-center'>Todos Departamentos</h4>
            @elseif(Auth::user()->hasRole('Membro Comissão'))
                <h4 class='text-center'>Departamento de {{ App\Models\Instructor::where(['codpes'=>Auth::user()->codpes])->first()->department->nomset }}</h4>
            @endif

            <h4 class='text-center mb-5'>{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h4>

            <form method="GET" action="{{ route('selections.index') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($solicitacoes) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Seleção de monitores</caption>
                    <thead>
                    <tr class="text-center">
                        <th scope="col">Sigla da Disciplina</th>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Horários</th>
                        <th scope="col">Professor(a) Solicitante</th>
                        <th scope="col">N.° de Monitores Solicitados</th>
                        <th scope="col">N.° de Inscritos na(s) vaga(s)</th>
                        <th scope="col">N.° de Inscritos na turma</th>
                        <th scope="col">Monitores Eleitos</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>

                        </thead>
                    @foreach($solicitacoes as $solicitacao)
                        <tr class="text-center">
                            <td>{{ $solicitacao->schoolclass->coddis }}</td>
                            <td>{{ $solicitacao->schoolclass->codtur }}</td>
                            <td class="text-left">{{ $solicitacao->schoolclass->nomdis }}</td>
                            <td style="white-space: nowrap;">
                                @foreach($solicitacao->schoolclass->classschedules as $horario)
                                    {{ $horario->diasmnocp . ' ' . $horario->horent . ' ' . $horario->horsai }} <br/>
                                @endforeach
                            </td>
                            <td class="text-left" style="white-space: nowrap;">{{ $solicitacao->instructor->nome_exibicao }}</td>
                            <td>{{$solicitacao->requested_number}}</td>
                            <td>{{count($solicitacao->schoolclass->enrollments)}}</td>
                            <td>{{$solicitacao->schoolclass->calcEstimadedEnrollment()}}</td>
                            <td class="text-left" style="white-space: nowrap;">
                                @foreach($solicitacao->schoolclass->selections()->where("sitatl", "!=", "Desligado")->get() as $selecionado)
                                    <b>{{$selecionado->student->nome_exibicao}}</b> <br/>
                                @endforeach
                            </td>
                            <td>
                                <a class='btn btn-outline-dark btn-sm'
                                    data-toggle="tooltip" data-placement="top"
                                    title="Inscritos" aria-label="Inscritos"
                                    href="{{ route('selections.enrollments', $solicitacao->schoolclass) }}"
                                >
                                    Selecionar Monitores
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </table>

                {{ $solicitacoes->links() }}
            @else
                <p class="text-center">Não há solicitações de monitores cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection