@extends('parent')

@section('title', 'Informar sobre Frequências')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Informar sobre Frequências</h1>

            @php
                $meses = [1=>"janeiro", 2=>"fevereiro", 3=>"março", 4=>"abril", 5=>"maio", 6=>"junho", 7=>"julho", 8=>"agosto", 9=>"setembro", 10=>"outubro", 11=>"novembro", 12=>"dezembro"];
            @endphp

            @include('emails.modals.chooseMonth')

            <form method="GET" action="{{ route('emails.indexAttendanceRecords') }}" class="form-inline justify-content-center mb-3">
                <input type="hidden" name="month" value="{{ $month }}">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($frequencies) > 0)
                <h2 class="h4 text-center mb-5">{{ ucfirst($meses[$month]) . ' de ' . $schoolterm->year }}</h2>

                <form method="POST"
                    action="{{ route('emails.triggerAttendanceRecords') }}"
                >
                @csrf
            @endif

            <p class="text-right">
                <button type="button"  id="btn-chooseMonthModal"
                    class="btn btn-outline-primary"
                    data-toggle="modal"
                    data-target="#chooseMonthModal"
                    title="Escolher Outro Mês" aria-label="Escolher Outro Mês" 
                >
                    Escolher Mês
                </button>

                @if (count($frequencies) > 0)
                    <button id="btn-dispatchEmails" type="button" class="btn btn-outline-primary" value="0">
                        <i class="icon-check"></i>
                        Marcar Todos
                    </button>
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="fas fa-envelope"></i>
                        Disparar e-mails
                    </button>
                @endif
            </p>

            @if (count($frequencies) > 0)

                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Frequências a comunicar</caption>
                    <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                        <th scope="col">Código da Disciplina</th>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Prof(a) Solicitante</th>
                        <th scope="col">Monitor</th>
                    </tr>

                        </thead>
                    @foreach($frequencies as $frequency)
                        <tr style="font-size:12px;">
                            <td>
                                <input class="checkbox" type="checkbox" name="frequencies_id[]" value="{{ $frequency->id }}"
                                    aria-label="Selecionar frequência de {{ $frequency->student->nome_exibicao }} em {{ $frequency->schoolclass->coddis }}">
                            </td>
                            <td>{{ $frequency->schoolclass->coddis }}</td>
                            <td>{{ $frequency->schoolclass->codtur }}</td>
                            <td>{{ $frequency->schoolclass->nomdis }}</td>
                            <td style="white-space: nowrap;">
                                {{ $frequency->schoolclass->requisition->instructor->nome_exibicao }}
                            </td>
                            <td style="white-space: nowrap;">
                                {{ $frequency->student->nome_exibicao }}
                            </td>
                        </tr>
                    @endforeach
                </table>
            </form>

            {{ $frequencies->links() }}
            @else
                <p class="text-center mt-5">Não foram encontradas frequências a serem registradas em {{ $meses[$month] . ' de ' . $schoolterm->year }}</p>
            @endif
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
    @endsection