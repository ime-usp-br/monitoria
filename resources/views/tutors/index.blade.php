@extends('parent')

@section('title', 'Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Monitores</h1>
            @if(Auth::user()->hasRole(["Administrador", "Secretaria", "Presidente de Comissão"]))
                <h2 class="h4 text-center mb-3">Todos Departamentos</h2>
            @elseif(Auth::user()->hasRole('Membro Comissão'))
                <h2 class="h4 text-center mb-3">Departamento de {{ App\Models\Instructor::where(['codpes'=>Auth::user()->codpes])->first()->department->nomset }}</h2>
            @endif

            <h2 class="h4 text-center mb-3">{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h2>

            @if($pending > 0)
                <div class="alert alert-info">
                    {{ $pending }} monitor(es) aguardam confirmação do aluno.
                    @if($overdue > 0)
                        <b>{{ $overdue }}</b> convocação(ões) passaram do prazo informativo de 3 dias.
                    @endif
                    Monitores pendentes não aparecem na frequência, atestado ou avaliações.
                </div>
            @endif

            @include('tutors.modals.chooseSchoolTerm')
            @include('tutors.modals.revoke')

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

            <form method="GET" action="{{ route('tutors.index') }}" class="form-inline justify-content-center mb-3">
                <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($selections) > 0)
                <table id="table_id" class="table table-bordered table-striped table-hover" style="font-size:12px;">
                <caption class="sr-only">Monitores do período</caption>
                <thead>
                    <tr>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;"><span class="sr-only">Ações</span></th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Monitor</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Email</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Curso</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Situação</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Sigla da<br>Disciplina</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Nome da Disciplina</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Voluntário</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Auto<br>Avaliação</th>
                        <th scope="col" class="text-center" colspan="5">Frequência</th>
                    </tr>
                    <tr class="text-center">
                        @if($schoolterm->period == "1° Semestre")
                            <th scope="col">Mar</th>
                            <th scope="col">Abr</th>
                            <th scope="col">Maio</th>
                            <th scope="col">Jun</th>
                        @elseif($schoolterm->period == "2° Semestre")
                            <th scope="col">Ago</th>
                            <th scope="col">Set</th>
                            <th scope="col">Out</th>
                            <th scope="col">Nov</th>
                        @endif
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($selections as $selection)
                        <tr class="text-center">
                            <td>
                                <button class="btn btn-outline-danger btn-sm btn-revokeModal"
                                    data-toggle="modal"
                                    data-target="#revokeModal"
                                    data-href="{{ route('tutors.revoke', $selection) }}"
                                    title="{{ $selection->status_enum === \App\Enums\SelectionStatus::Ativo ? 'Desligar Monitor' : 'Somente monitorias Ativo podem ser desligadas' }}" aria-label="{{ $selection->status_enum === \App\Enums\SelectionStatus::Ativo ? 'Desligar Monitor' : 'Somente monitorias Ativo podem ser desligadas' }}"
                                    href="{{ route('tutors.revoke', $selection) }}"
                                    {{ $selection->status_enum !== \App\Enums\SelectionStatus::Ativo ? 'disabled' : '' }}
                                >
                                    Desligar
                                </button>
                            </td>
                            <td class="text-left">{{ $selection->student->nome_exibicao }}</td>
                            <td class="text-left">{{ $selection->student->codema }}</td>
                            <td class="text-left">{{ $selection->student->courses->firstWhere('schoolterm_id', $schoolterm->id)->nomcur ?? "Não Encontrado" }}</td>
                            <td>
                                {{ $selection->sitatl }}
                                @if($selection->status_enum === \App\Enums\SelectionStatus::AguardandoConfirmacao)
                                    <br><span class="badge badge-warning">Aguardando Confirmação</span>
                                    @if($selection->isOverdueConfirmation())
                                        <br><span class="badge badge-danger">Convocação vencida</span>
                                    @endif
                                @endif
                            </td>
                            <td>{{ $selection->schoolclass->coddis }}</td>
                            <td class="text-left">{{ $selection->schoolclass->nomdis }}</td>
                            <td class="text-center" style="white-space: nowrap;">
                                @if($selection->enrollment->voluntario)
                                    @if($selection->sitatl == "Ativo")
                                        <form id="revokeForm-{{ $selection->id }}" method="POST" 
                                        enctype="multipart/form-data" action="{{ route('tutors.turnintononvolunteer',$selection) }}"
                                        >
                                            @csrf
                                            @method("PATCH")

                                            <div class="d-inline">
                                                Sim
                                                <button class="btn btn-outline-warning btn-sm" title="Remunerar Monitor" aria-label="Remunerar Monitor" type="submit">Mudar</button>
                                            </div>
                                            
                                        </form>
                                    @else
                                        Sim
                                    @endif
                                @else
                                    @if($selection->sitatl == "Ativo")
                                        <form id="revokeForm-{{ $selection->id }}" method="POST"
                                        enctype="multipart/form-data" action="{{ route('tutors.turnintovolunteer',$selection) }}"
                                        >
                                            @csrf
                                            @method("PATCH")
                                                                        
                                            <div class="d-inline">
                                                Não
                                                <button class="btn btn-outline-info btn-sm" title="Tornar Monitor Voluntário" aria-label="Tornar Monitor Voluntário" type="submit">Mudar</button>
                                            </div>
                                        </form>
                                    @else
                                        Não
                                    @endif
                                @endif
                            </td>
                            <td>
                                @if($selection->selfevaluation)
                                    <a  href="{{ route('selfevaluations.show',$selection->selfevaluation) }}" 
                                        class="btn btn-outline-dark btn-sm">
                                        Visualizar
                                    </a>
                                @else
                                    Pendente
                                @endif
                            </td>
                            @foreach(range(3,6) as $month)
                                @php
                                    $registered = $selection->student->frequencies->first(fn ($frequency) => (int) $frequency->school_class_id === (int) $selection->school_class_id && (int) $frequency->month === (int) ($schoolterm->period === '1° Semestre' ? $month : $month + 5))->registered ?? false;
                                @endphp
                                <td>{{ $registered ? 'S' : 'N' }}</td>
                            @endforeach        
                        </tr>
                    @endforeach

                    </tbody>
                </table>
                <div class="d-flex justify-content-center">
                    {{ $selections->links() }}
                </div>
            @else
                <p class="text-center">Não há monitores</p>
            @endif
        </div>
    </div>
</div>
@endsection 