@extends('parent')

@section('title', 'Monitoria')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Sistema de Monitoria</h1>

            <p>O Programa de Monitoria do IME-USP tem o objetivo de incentivar alunos com destacado desempenho acadêmico a obterem 
                    vivência em ensino-aprendizagem através da assistência supervisionada a alunos e docentes nas disciplinas da graduação, 
                    fornecendo às turmas um canal acessível para atendimento de dúvidas.            </p>

            <p class="text-muted">
                <a href="{{ route('privacy') }}">Aviso de Privacidade</a> — saiba como seus dados são tratados.
            </p>

            @auth
                @php
                    $estudanteAutenticado = \App\Models\Student::where('codpes', Auth::user()->codpes)->first();
                    $vagasPendentes = $estudanteAutenticado
                        ? \App\Models\Selection::where('student_id', $estudanteAutenticado->id)
                            ->where('sitatl', \App\Enums\SelectionStatus::AguardandoConfirmacao->value)
                            ->get()
                        : collect();
                @endphp
                @if($vagasPendentes->isNotEmpty())
                    <div class="alert alert-info">
                        <h5>Vagas aguardando sua confirmação</h5>
                        <ul class="mb-0">
                            @foreach($vagasPendentes as $vaga)
                                <li>
                                    {{ $vaga->schoolclass->coddis }} - {{ $vaga->schoolclass->nomdis }}
                                    (turma {{ $vaga->schoolclass->codtur }})
                                    — <a href="{{ route('selections.confirm', $vaga) }}">confirmar ou recusar</a>
                                    @if($vaga->isOverdueConfirmation())
                                        <span class="badge badge-danger">prazo informativo vencido</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endauth

            @php $schoolterm = app(\App\Services\SchoolTermLocator::class)->forStage('selecao'); @endphp
            @if($schoolterm)
                <form method="POST" action="{{ route('schoolterms.download') }}" target="_blank">
                    @csrf
                    <input type='hidden' name='path' value="{{ $schoolterm->public_notice_file_path }}">
                    <button class="btn btn-link"
                        data-toggle="tooltip" data-placement="top"
                        title="Baixar Edital" aria-label="Baixar Edital"
                    >
                        Edital de Seleção - Monitoria {{ $schoolterm->period . " " . $schoolterm->year }} - Período de inscrição 
                        de {{ $schoolterm->start_date_enrollments }} até {{ $schoolterm->end_date_enrollments }}
                    </button>
                </form>       
            @endif
        </div>
    </div>
</div>

@endsection