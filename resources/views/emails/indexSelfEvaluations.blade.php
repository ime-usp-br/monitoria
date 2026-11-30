@extends('parent')

@section('title', 'Informar sobre Auto Avaliações')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Informar sobre Auto Avaliações</h1>


            <h2 class="h4 text-center mb-5">{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h2>

            <form method="GET" action="{{ route('emails.indexSelfEvaluations') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou docente">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            <form method="POST"
                action="{{ route('emails.triggerSelfEvaluations') }}"
            >
            @csrf

            <p class="alert alert-info rounded-0">
                <b>Atenção:</b>
                Lembre-se que o monitor só poderá cadastrar a auto avaliação de {{ $schoolterm->start_date_evaluations }} à {{ $schoolterm->end_date_evaluations }}.
            </p>
            
            <p class="text-right">
                    <button id="btn-dispatchEmails" type="button" class="btn btn-outline-primary" value="0">
                    <i class="icon-check"></i>
                    Marcar Todos
                </button>
                <button type="submit" class="btn btn-outline-primary">
                    <i class="fas fa-envelope"></i>
                    Disparar e-mails
                </button>
            </p>
            @if (count($selections) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Autoavaliações a comunicar</caption>
                    <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                        <th scope="col">Monitor</th>
                        <th scope="col">Código da Disciplina</th>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Prof(a) Solicitante</th>
                    </tr>

                        </thead>
                    @foreach($selections as $selection)
                        <tr style="font-size:12px;">
                            <td>
                                <input class="checkbox" type="checkbox" name="selections_id[]" value="{{ $selection->id }}"
                                    aria-label="Selecionar autoavaliação de {{ $selection->student->nome_exibicao }} em {{ $selection->schoolclass->coddis }}">
                            </td>
                            <td style="white-space: nowrap;">
                                {{ $selection->student->nome_exibicao }}
                            </td>
                            <td>{{ $selection->schoolclass->coddis }}</td>
                            <td>{{ $selection->schoolclass->codtur }}</td>
                            <td>{{ $selection->schoolclass->nomdis }}</td>
                            <td style="white-space: nowrap;">
                                {{ $selection->requisition->instructor->nome_exibicao }}
                            </td>
                        </tr>
                    @endforeach
                </table>
            </form>

            {{ $selections->links() }}
            @else
                <p class="text-center">Não foram encontradas auto avaliações por se fazer</p>
            @endif
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
    @endsection