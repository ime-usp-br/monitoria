@extends('parent')

@section('title', 'Solicitações de Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Solicitações de Monitores</h1>
            <h4 class='text-center mb-5'>{{ $docente->getPronountreatment() . $docente->nome_exibicao }}</h4>

            <p class="text-right">
                <a class="btn btn-outline-primary"
                    data-toggle="tooltip" data-placement="top"
                    title="Voltar" aria-label="Voltar"
                    href="{{ route('instructors.index') }}"
                >
                    <i class="fas fa-arrow-left"></i>
                    Voltar
                </a>
            </p>

            @if (count($docente->getRequests()) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Solicitações de monitores do docente</caption>
                    <thead>
                    <tr class="text-center">
                        <th scope="col">Sigla da Disciplina</th>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">N.° de Monitores</th>
                        <th scope="col">Atividades atribuídas</th>
                        <th scope="col">Prioridade</th>
                        <th scope="col">Alunos indicados</th>
                        <th scope="col">Comentários</th>
                        <th scope="col">Inscritos</th>
                        <th scope="col">Monitores eleitos</th>
                    </tr>

                        </thead>
                    @foreach($docente->getRequests() as $solicitacao)
                        @php
                            $canViewSensitive = \App\Services\DepartmentScope::canViewSensitive(Auth::user(), $solicitacao->schoolclass);
                        @endphp
                        <tr>
                            <td class="text-center">{{ $solicitacao->schoolclass->coddis }}</td>
                            <td class="text-center">{{ $solicitacao->schoolclass->codtur }}</td>
                            <td>{{ $solicitacao->schoolclass->nomdis }}</td>
                            <td class="text-center">{{$solicitacao->requested_number}}</td>
                            <td style="white-space: nowrap;">
                                @foreach($solicitacao->activities as $atividade)
                                    {{ $atividade->description }} <br/>
                                @endforeach
                            </td>
                            <td>{{$solicitacao->getPriority()}}</td>
                            <td class="text-left" style="white-space: nowrap;">
                                @if($canViewSensitive)
                                    @if($solicitacao->recommendations)
                                        @foreach($solicitacao->recommendations as $indicacao)
                                            {{ $indicacao->student->getNomAbrev() }} <br/>
                                        @endforeach
                                    @endif
                                @else
                                    ***
                                @endif
                            </td>
                            <td class="text-left">
                                @if($canViewSensitive)
                                    {!! nl2br(e($solicitacao->comments)) !!}
                                @else
                                    ***
                                @endif
                            </td>
                            <td class="text-center">
                                @if($solicitacao->schoolclass->enrollments()->exists())
                                    <a href="{{ route('schoolclasses.enrollments', $solicitacao->schoolclass) }}" class="btn btn-outline-dark btn-sm">Inscritos</a>
                                @else
                                    Nenhuma Inscrição
                                @endif
                            </td>
                            <td class="text-center">
                                @if($solicitacao->schoolclass->selections()->exists())
                                    <a href="/schoolclasses/{{$solicitacao->schoolclass->id}}/electedTutors" class="btn btn-outline-dark btn-sm">Monitores</a>
                                @else
                                    Nenhum Monitor
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            @else
                <p class="text-center">Não há solicitações de monitores cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection