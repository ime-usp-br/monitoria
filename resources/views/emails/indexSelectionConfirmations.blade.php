@extends('parent')

@section('title', 'Convocações de Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Convocar Monitores Aguardando Confirmação</h1>
            <h4 class='text-center mb-5'>{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h4>

            <form method="POST" action="{{ route('emails.triggerSelectionConfirmations') }}">
                @csrf

                <p class="text-right">
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="fas fa-envelope"></i>
                        Disparar convocações
                    </button>
                </p>

                @if (count($selections) > 0)
                    <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                        <tr>
                            <th></th>
                            <th>Aluno</th>
                            <th>E-mail</th>
                            <th>Disciplina</th>
                            <th>Turma</th>
                            <th>Situação</th>
                        </tr>

                        @foreach($selections as $selection)
                            <tr style="font-size:12px;">
                                <td>
                                    <input class="checkbox" type="checkbox" name="selections_id[]" value="{{ $selection->id }}">
                                </td>
                                <td>{{ $selection->student->nome_exibicao }}</td>
                                <td>{{ $selection->student->codema }}</td>
                                <td>{{ $selection->schoolclass->coddis }} - {{ $selection->schoolclass->nomdis }}</td>
                                <td>{{ $selection->schoolclass->codtur }}</td>
                                <td>{{ $selection->sitatl }}</td>
                            </tr>
                        @endforeach
                    </table>
                @else
                    <p class="text-center">Não há monitores aguardando confirmação.</p>
                @endif
            </form>
        </div>
    </div>
</div>
@endsection
