@extends('parent')

@section('title', 'Registro de Frequência')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Registro de Frequência</h1>
            <h4 class='text-center mb-5'>{{ $turma->schoolterm->period . ' de ' . $turma->schoolterm->year }} ({{ $turma->schoolterm->status }})</h4>
            <p class='text-center text-muted'>A retificação retroativa é permitida enquanto o período estiver Em Andamento.</p>
            <h4 class='text-center mb-5'>
                <b>Monitor(a):</b> {{$monitor->nome_exibicao}} <b>N.° USP:</b> {{$monitor->codpes}}
            </h4>
            <h4 class='text-center mb-5'>
                <b>Disciplina:</b>  {{ $turma->nomdis }} <b>Turma:</b> {{ $turma->codtur }}
            </h4>

            @if ( !is_null($monitor->frequencies) && count($monitor->frequencies) > 0)
                <div class="row justify-content-center">
                    <div class="col-md-6">
                        <table aria-label="Tabela: Registro de Frequência" class="table table-bordered table-striped table-hover" style="font-size:12px;">
                            <thead>
                            <tr class="text-center">
                                <th scope="col">Mês</th>
                                <th scope="col">Presente</th>
                                <th scope="col"><span class="sr-only">Ações</span></th>
                            </tr>

                                </thead>
                            @foreach($monitor->frequencies()->whereBelongsTo($turma)->get() as $frequencia)
                                <tr class="text-center" style="font-size:12px;">
                                    <td>{{ $frequencia->month }}</td>
                                    <td>{{ $frequencia->registered ? 'Sim' : 'Não' }}</td>

                                    @if($frequencia->registered)
                                        <td style="width: 150px;"><a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('frequencies.confirm', $expires, ['frequency'=>$frequencia->id,'registered'=>0]) }}" class="btn btn-outline-danger btn-sm">Desmarcar</a></td>
                                    @else
                                        <td style="width: 150px;"><a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('frequencies.confirm', $expires, ['frequency'=>$frequencia->id,'registered'=>1]) }}" class="btn btn-outline-success btn-sm">Registrar</a></td>
                                    @endif
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </div>
            @else
                <p class="text-center">Este monitor não possui frequências para serem registradas.</p>
            @endif
        </div>
    </div>
</div>
@endsection