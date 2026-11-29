@extends('parent')

@section('title', 'Confirmar Vaga de Monitoria')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-8">
            <h1 class='text-center mb-4'>Confirmar Vaga de Monitoria</h1>

            <p class="text-center">
                Você foi selecionado(a) como monitor(a) na disciplina
                <b>{{ $selection->schoolclass->coddis }} - {{ $selection->schoolclass->nomdis }}</b>
                (turma {{ $selection->schoolclass->codtur }}), no período
                {{ $selection->schoolclass->schoolterm->period }} de {{ $selection->schoolclass->schoolterm->year }}.
            </p>

            @if($selection->isOverdueConfirmation())
                <p class="alert alert-warning">
                    O prazo informativo de confirmação (3 dias) já passou. A Secretaria pode entrar em contato.
                </p>
            @endif

            <p class="text-center">
                Ao confirmar, sua monitoria passa a <b>Ativo</b> e os meses de frequência do semestre são criados.
                Ao recusar, a vaga é liberada e você pode ser eleito(a) em outra turma.
            </p>

            <div class="d-flex justify-content-center gap-3">
                <form method="POST" action="{{ route('selections.confirmStore', $selection) }}">
                    @csrf
                    <button class="btn btn-success" type="submit">Confirmar vaga</button>
                </form>

                <form method="POST" action="{{ route('selections.decline', $selection) }}">
                    @csrf
                    <button class="btn btn-outline-danger" type="submit">Recusar vaga</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
