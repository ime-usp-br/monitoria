@extends('parent')

@section('title', 'Turmas com Monitores Eleitos')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Comunicar Resultado das Seleções</h1>


            <h2 class="h4 text-center mb-5">{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h2>

            <form method="GET" action="{{ route('emails.indexSelections') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            <form method="POST"
                action="{{ route('emails.triggerSelections') }}"
            >
            @csrf
            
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
            @if (count($turmas) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Turmas com monitores eleitos</caption>
                    <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                        <th scope="col">Código da Disciplina</th>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Departamento</th>
                        <th scope="col">Prof(a) Solicitante</th>
                        <th scope="col">Monitor(es) Eleito(s)</th>
                    </tr>

                        </thead>
                    @foreach($turmas as $turma)
                        <tr style="font-size:12px;">
                            <td>
                                <input class="checkbox" type="checkbox" name="school_classes_id[]" value="{{ $turma->id }}"
                                    aria-label="Selecionar turma {{ $turma->coddis }} - {{ $turma->codtur }}">
                            </td>
                            <td>{{ $turma->coddis }}</td>
                            <td>{{ $turma->codtur }}</td>
                            <td>{{ $turma->nomdis }}</td>
                            <td style="text-align: center">{{ $turma->department->nomabvset }}</td>
                            <td style="white-space: nowrap;">
                                @foreach($turma->instructors as $instrutor)
                                    {{ $instrutor->nome_exibicao }} <br/>
                                @endforeach
                            </td>
                            <td style="white-space: nowrap;">
                                @foreach($turma->selections as $selecao)
                                    {{ $selecao->student->nome_exibicao }} <br/>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </table>
            </form>

            {{ $turmas->links() }}
            @else
                <p class="text-center">Não há turmas com monitores eleitos</p>
            @endif
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
    @endsection