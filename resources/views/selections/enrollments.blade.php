@extends('parent')

@section('title', 'Alunos Inscritos')

@section('content')
@parent
@php
    $termoDaTurma = $turma->schoolterm;
    $periodoEncerrado = $termoDaTurma?->status_enum === \App\Enums\SchoolTermStatus::Encerrado;
    $podeUsarExcecao = $periodoEncerrado && Auth::user()->hasRole(['Secretaria', 'Administrador']);
    $canViewSensitive = $canViewSensitive ?? \App\Services\DepartmentScope::canViewSensitive(Auth::user(), $turma);
    $maskedValue = '***';
@endphp
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Seleção de Monitores</h1>
            <h2 class='text-center mb-5'>
                Departamento de {{ $turma->department->nomset }}<br>
            </h2>
            <h2 class="h4 text-center mb-5">
                <b>Disciplina:</b>  {{ $turma->coddis }} - {{ $turma->nomdis }} <b>Turma:</b> {{ $turma->codtur }}
            </h2>

            <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Dados da solicitação de monitoria</caption>
                    <thead>
                    <tr class="text-center">
                        <th scope="col">Professor(a) solicitante</th>
                        <th scope="col">N.° de Monitores Solicitados</th>
                        <th scope="col">Atividades atribuídas</th>
                        <th scope="col">Prioridade</th>
                        <th scope="col">Alunos indicados</th>
                        <th scope="col">Outras<br>Bolsas<br>Solicitadas</th>
                        <th scope="col">Comentários</th>
                    </tr>

                    </thead>
                    <tbody>
                    <tr class="text-center">
                        <td style="white-space: nowrap;">{{ $turma->requisition->instructor->nome_exibicao}}</td>
                        <td>{{$turma->requisition->requested_number}}</td>
                        <td class="text-left"  style="white-space: nowrap;">
                            @foreach($turma->requisition->activities as $atividade)
                                {{ $atividade->description }} <br/>
                            @endforeach
                        </td>
                        <td>{{ $turma->requisition->getPriority()}}</td>
                        <td class="text-left" style="white-space: nowrap;">
                            @if($turma->requisition->recommendations)
                                @foreach($turma->requisition->recommendations as $indicacao)
                                    {{ $indicacao->student->nome_exibicao }} <br/>
                                @endforeach
                            @endif
                        </td>
                        <td class="text-left" style="white-space: nowrap;">
                            @if($canViewSensitive)
                                @foreach($turma->requisition->others_scholarships as $scholarship)
                                    {{ $scholarship->name }} <br/>
                                @endforeach
                            @else
                                {{ $maskedValue }}
                            @endif
                        </td>
                        <td class="text-left">
                            @if($canViewSensitive)
                                {!! nl2br(e($turma->requisition->comments)) !!}
                            @else
                                {{ $maskedValue }}
                            @endif
                        </td>
                    </tr>
                    </tbody>
                </table> <br/>

            <h2 class="h4 text-center mb-5">
                Alunos Inscritos
            </h2>

            @if($pending > 0)
                <div class="alert alert-info">
                    {{ $pending }} monitor(es) aguardam confirmação do aluno. Enquanto não confirmarem,
                    não recebem frequência e não podem ser desligados — use <b>Preterir</b> para liberar a vaga.
                </div>
            @endif

            @if($cotaExcedida)
                <div class="alert alert-warning" role="alert">
                    <b>Cota informativa atingida:</b> a solicitação de referência pede
                    {{ $requestedNumber }} monitor(es) e a turma já possui {{ $occupiedCount }} seleção(ões) ocupando vaga.
                    Eleger um novo monitor excede a meta e exige justificativa registrada.
                </div>
            @endif

            <p class="text-right">
                <a class="btn btn-outline-primary"
                    data-toggle="tooltip" data-placement="top"
                    title="Voltar" aria-label="Voltar"
                    href="{{ route('selections.index') }}"
                >
                    <i class="fas fa-arrow-left"></i>
                    Voltar
                </a>

                <button type="button" class="btn btn-outline-primary"
                    data-toggle="modal" data-target="#selectUnenrolledStudentModal"
                    title="Eleger como monitor aluno não inscrito na Turma" aria-label="Eleger como monitor aluno não inscrito na Turma">
                    Eleger Não Inscrito
                </button>
            </p>

            @include('selections.modals.selectUnenrolledStudentModal')

            <form method="GET" action="{{ route('selections.enrollments', $turma) }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Nome, N.º USP ou e-mail">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if ($inscricoes->total() > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Alunos inscritos na turma</caption>
                    <thead>
                    <tr class="text-center">
                        <th scope="col">N.° USP</th>
                        <th scope="col">Nome do Aluno</th>
                        <th scope="col">Histórico Escolar</th>
                        <th scope="col">Disponibilidade para trabalhar de dia</th>
                        <th scope="col">Disponibilidade para trabalhar de noite</th>
                        <th scope="col">Preferência de trabalhar no período</th>
                        <th scope="col">Voluntário</th>
                        <th scope="col">Outras<br>Bolsas</th>
                        <th scope="col">Observações</th>
                        <th scope="col">Aluno indicado</th>
                        <th scope="col">Eleito</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($inscricoes as $inscricao)
                        @php
                            $schoolrecord = $inscricao->student->schoolrecords->first(
                                fn ($record) => (int) $record->schoolterm_id === (int) $schoolterm?->id && $record->is_current
                            ) ?? $inscricao->student->schoolrecords->firstWhere('schoolterm_id', $schoolterm?->id);
                            $otherSelection = $inscricao->student->selections->first(fn ($selection) => (int) $selection->school_class_id !== (int) $turma->id && (int) $selection->schoolclass?->school_term_id === (int) $schoolterm?->id);
                        @endphp
                        <tr class="text-center">
                            <td >{{ $inscricao->student->codpes }}</td>
                            <td class="text-left" style="{{ $otherSelection ? 'text-decoration: Line-Through;white-space: nowrap;' : 'white-space: nowrap;'}}">{{ $inscricao->student->nome_exibicao }}</td>
                            <td>
                                @if($schoolrecord)
                                    <form method="POST" action="{{ route('schoolrecords.download') }}" target="_blank">
                                        @csrf
                                        <input type='hidden' name='schoolrecord_id' value="{{ $schoolrecord->id }}">
                                        <button class="btn btn-link"
                                            data-toggle="tooltip" data-placement="top"
                                            title="Baixar Histórico Escolar" aria-label="Baixar Histórico Escolar"
                                        >
                                            Download
                                        </button>
                                    </form>
                                @endif
                            </td>
                            <td>{{ $inscricao->disponibilidade_diurno ? 'Sim' : 'Não'}}</td>
                            <td>{{ $inscricao->disponibilidade_noturno ? 'Sim' : 'Não'}}</td>
                            <td>{{ $inscricao->preferencia_horario }}</td>
                            <td>{{ $inscricao->voluntario ? 'Sim' : 'Não'}}</td>
                            <td class="text-left" style="white-space: nowrap;">
                                @if($canViewSensitive)
                                    @foreach($inscricao->others_scholarships as $scholarship)
                                        {{ $scholarship->name }} <br/>
                                    @endforeach
                                @else
                                    {{ $maskedValue }}
                                @endif
                            </td>
                            <td class="text-left">
                                @if($inscricao->selection)
                                    @if($inscricao->selection->sitatl == "Desligado")
                                        Esta pessoa foi eleita monitora desta disciplina, mas foi desligada
                                        {{ " em ".$inscricao->selection->dtafimvin." por ".($canViewSensitive ? $inscricao->selection->motdes : $maskedValue)."."}}<br>
                                    @endif
                                @endif
                                {{ $canViewSensitive ? $inscricao->observacoes : $maskedValue }}
                            </td>
                            <td>
                                @if($turma->requisition)
                                    {{ $turma->requisition?->recommendations->contains('student_id', $inscricao->student_id) ? 'Sim' : 'Não' }} <br/>
                                @endif
                            </td>
                            <td>
                                @php
                                    $selecaoAtual = $inscricao->selection;
                                    $statusAtual = $selecaoAtual?->status_enum;
                                @endphp
                                <b>
                                    @if(!$selecaoAtual)
                                        Não
                                    @elseif($statusAtual === \App\Enums\SelectionStatus::AguardandoConfirmacao)
                                        Aguardando Confirmação
                                    @elseif($statusAtual === \App\Enums\SelectionStatus::Ativo)
                                        Sim
                                    @elseif($statusAtual === \App\Enums\SelectionStatus::Concluido)
                                        Concluído
                                    @else
                                        Não
                                    @endif
                                </b>
                            </td>
                            <td style="text-decoration-skip: all;">
                                @if($selecaoAtual)
                                    @if($statusAtual === \App\Enums\SelectionStatus::AguardandoConfirmacao)
                                        <form method="POST" action="{{ route('selections.destroy', $selecaoAtual) }}"
                                            data-confirm="Preterir este monitor? A ação não pode ser desfeita.">
                                            @method('delete')
                                            @csrf
                                            <button class='btn btn-outline-danger btn-sm'>Preterir Monitor</button>
                                        </form>
                                    @elseif($statusAtual === \App\Enums\SelectionStatus::Ativo)
                                        <a class='btn btn-outline-danger btn-sm'
                                            href="{{ route('tutors.index') }}"
                                            title="Desligar (com motivo) somente no menu Monitores" aria-label="Desligar (com motivo) somente no menu Monitores"
                                        >Desligar no menu Monitores</a>
                                    @elseif(in_array($statusAtual, [\App\Enums\SelectionStatus::Desligado, \App\Enums\SelectionStatus::Recusado], true))
                                        <form method="POST" action="{{ route('selections.store') }}">
                                            <input name="enrollment_id" value="{{$inscricao->id}}" type="hidden">
                                            @csrf
                                            @if($podeUsarExcecao)
                                                <input class="form-control form-control-sm mb-1" type="text" name="motivo_excecao"
                                                    required maxlength="1000" placeholder="Motivo da exceção (obrigatório)"
                                                    aria-label="Motivo da exceção para eleição em período encerrado">
                                            @endif
                                            @if($cotaExcedida)
                                                <label class="sr-only" for="justificativa-cota-reeleicao-{{ $inscricao->id }}">Justificativa para exceder a cota informativa</label>
                                                <textarea class="form-control form-control-sm mb-1" name="justificativa_cota"
                                                    id="justificativa-cota-reeleicao-{{ $inscricao->id }}" required maxlength="1000"
                                                    placeholder="Justificativa para exceder a cota (obrigatória)"
                                                    aria-label="Justificativa para exceder a cota informativa"></textarea>
                                            @endif
                                            <button class='btn btn-outline-dark btn-sm'>Eleger Monitor Novamente</button>
                                        </form>
                                    @else
                                        <span class="text-muted">Monitoria encerrada</span>
                                    @endif
                                @elseif($otherSelection)
                                    Já foi eleito monitor da turma
                                    {{ $otherSelection->schoolclass->codtur }} da disciplina
                                    {{ $otherSelection->schoolclass->coddis }}
                                @else
                                    <form method="POST" action="{{ route('selections.store') }}">
                                        <input name="enrollment_id" value="{{$inscricao->id}}" type="hidden">
                                        @csrf
                                        @if($podeUsarExcecao)
                                            <input class="form-control form-control-sm mb-1" type="text" name="motivo_excecao"
                                                required maxlength="1000" placeholder="Motivo da exceção (obrigatório)"
                                                aria-label="Motivo da exceção para eleição em período encerrado">
                                        @endif
                                        @if($cotaExcedida)
                                            <label class="sr-only" for="justificativa-cota-{{ $inscricao->id }}">Justificativa para exceder a cota informativa</label>
                                            <textarea class="form-control form-control-sm mb-1" name="justificativa_cota"
                                                id="justificativa-cota-{{ $inscricao->id }}" required maxlength="1000"
                                                placeholder="Justificativa para exceder a cota (obrigatória)"
                                                aria-label="Justificativa para exceder a cota informativa"></textarea>
                                        @endif
                                        <button class='btn btn-outline-dark btn-sm'>Eleger Monitor</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <div class="d-flex justify-content-center">
                    {{ $inscricoes->links() }}
                </div>
            @else
                <p class="text-center">Não há inscrições para monitoria nesta disciplina</p>
            @endif
        </div>
    </div>
</div>
@endsection