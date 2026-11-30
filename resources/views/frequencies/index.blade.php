@extends('parent')

@section('title', 'Frequência dos Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-3'>Frequência dos Monitores</h1>

            <h2 class="h4 text-center mb-5">{{ $schoolterm->period . ' de ' . $schoolterm->year }} ({{ $schoolterm->status }})</h2>
            <p class='text-center text-muted'>Somente monitorias confirmadas (Ativo) aparecem nesta tela.</p>

            <form method="GET" action="{{ route('frequencies.index') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($selections) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                <caption class="sr-only">Frequência dos monitores do período</caption>
                <thead>
                    <tr>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Monitor</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Email</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Curso</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Sigla da<br>Disciplina</th>
                        <th scope="col" class="text-center" rowspan="2" style="vertical-align: middle;">Nome da Disciplina</th>
                        <th scope="col" class="text-center" colspan="5">Frequência</th>
                    </tr>
                    <tr class="text-center">
                        @if($schoolterm->period == "1° Semestre")
                            <th scope="col">Mar</th>
                            <th scope="col">Abr</th>
                            <th scope="col">Maio</th>
                            <th scope="col">Jun</th>
                            <th scope="col"><span class="sr-only">Ações</span></th>
                        @elseif($schoolterm->period == "2° Semestre")
                            <th scope="col">Ago</th>
                            <th scope="col">Set</th>
                            <th scope="col">Out</th>
                            <th scope="col">Nov</th>
                            <th scope="col"><span class="sr-only">Ações</span></th>
                        @endif
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($selections as $selection)
                        <tr class="text-center">
                            <td class="text-left">{{ $selection->student->nome_exibicao }}</td>
                            <td class="text-left">{{ $selection->student->codema }}</td>
                            <td class="text-left">{{ $selection->student->courses()->whereBelongsTo($selection->schoolclass->schoolterm)->first()->nomcur ?? "Não Encontrado" }}</td>
                            <td>{{ $selection->schoolclass->coddis }}</td>
                            <td class="text-left">{{ $selection->schoolclass->nomdis }}</td>
                            @foreach(range(3,6) as $month)
                                <td>{{ $selection->student->frequencies()->where(['school_class_id'=>$selection->schoolclass->id, 'month'=>($schoolterm->period == '1° Semestre' ? $month : $month+5)])->exists() ? 
                                        $selection->student->frequencies()->where(['school_class_id'=>$selection->schoolclass->id, 'month'=>($schoolterm->period == '1° Semestre' ? $month : $month+5)])->first()->registered ? 'S' : 'N' : 'N' }}</td>
                            @endforeach        
                            <td class="text-center"><a href="{{ route('frequencies.show',['schoolclass'=>$selection->schoolclass->id,'tutor'=>$selection->student->id]) }}" class="btn btn-outline-dark btn-sm">Registrar</a></td>        
                        </tr>
                    @endforeach

                    </tbody>
                </table>

                {{ $selections->links() }}
            @else
                <p class="text-center">Não há monitores ativos sob sua responsabilidade</p>
            @endif
        </div>
    </div>
</div>
@endsection 