@extends('parent')

@section('title', 'Alunos Inscritos')

@section('content')
@parent
@php
    $canViewSensitive = $canViewSensitive ?? \App\Services\DepartmentScope::canViewSensitive(Auth::user(), $turma);
    $maskedValue = '***';
@endphp
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Alunos Inscritos</h1>
            <h2 class='text-center mb-5'>
                Departamento de {{ $turma->department->nomset }}
            </h2>
            <h4 class='text-center mb-5'>
                <b>Disciplina:</b>  {{ $turma->nomdis }} <b>Turma:</b> {{ $turma->codtur }}
            </h4>

            <p class="text-right">
                <a class="btn btn-outline-primary"
                    data-toggle="tooltip" data-placement="top"
                    title="Voltar" aria-label="Voltar"
                    href="{{ url()->previous() }}"
                >
                    <i class="fas fa-arrow-left"></i>
                    Voltar
                </a>
            </p>

            @if (count($turma->enrollments) > 0)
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
                        <th scope="col">Observações</th>
                        <th scope="col">Aluno indicado</th>
                    </tr>

                        </thead>
                    @foreach($turma->enrollments as $inscricao)
                        <tr>
                            <td class="text-center">{{ $inscricao->student->codpes }}</td>
                            <td style="white-space: nowrap;">{{ $inscricao->student->nome_exibicao }}</td>
                            <td class="text-center">
                                @php
                                    $schoolrecord = $inscricao->student->currentSchoolRecordForTerm($inscricao->schoolclass->schoolterm);
                                @endphp
                                @if($schoolrecord)
                                    <form method="POST" action="{{ route('schoolrecords.download') }}" target="_blank">
                                        @csrf
                                        <input type='hidden' name='schoolrecord_id' value="{{ $schoolrecord->id }}">
                                        <button class="btn btn-link"
                                            data-toggle="tooltip" data-placement="top"
                                            title="Download" aria-label="Download"
                                        >
                                            Download
                                        </button>
                                    </form> 
                                @else
                                    Não Encontrado
                                @endif                           
                            </td>
                            <td class="text-center">{{ $inscricao->disponibilidade_diurno ? 'Sim' : 'Não'}}</td>
                            <td class="text-center">{{ $inscricao->disponibilidade_noturno ? 'Sim' : 'Não'}}</td>
                            <td class="text-center">{{ $inscricao->preferencia_horario }}</td>
                            <td class="text-center">{{ $inscricao->voluntario ? 'Sim' : 'Não'}}</td>
                            <td class="text-center">{{ $canViewSensitive ? $inscricao->observacoes : $maskedValue }}</td>
                            <td class="text-center">
                                @if($turma->requisition)
                                    {{ $turma->requisition->isStudentRecommended($inscricao->student) ? 'Sim' : 'Não' }} <br/>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            @else
                <p class="text-center">Não há inscrições para monitoria nesta disciplina</p>
            @endif
        </div>
    </div>
</div>
@endsection