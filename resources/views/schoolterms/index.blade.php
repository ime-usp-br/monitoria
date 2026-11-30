@extends('parent')

@section('title', 'Período Letivo')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Período Letivo</h1>

            @can('criar periodo letivo')
                <p class="text-right">
                    <a class="btn btn-outline-primary" href="{{ route('schoolterms.create') }}">
                        <i class="fas fa-plus-circle"></i>
                        Cadastrar período letivo
                    </a>
                </p>
            @endcan


            @if (count($periodos) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:15px;">
                    <caption class="sr-only">Períodos letivos cadastrados</caption>
                    <thead>
                    <tr>
                        <th scope="col">Ano</th>
                        <th scope="col">Período</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Máximo de<br> inscrições por<br> aluno</th>
                        <th scope="col">Edital</th>
                        <th scope="col">Data inicial</th>
                        <th scope="col">Data final</th>
                        <th scope="col">Data inicial<br> de avaliação</th>
                        <th scope="col">Data final<br> de avaliação</th>
                        <th scope="col">Data inicial<br> dos pedidos<br> pelos docentes</th>
                        <th scope="col">Data final<br> dos pedidos<br> pelos docentes</th>
                        <th scope="col">Data inicial<br> das inscrições<br> pelos alunos</th>
                        <th scope="col">Data final<br> das inscrições<br> pelos alunos</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>

                        </thead>
                    @foreach($periodos as $periodo)
                        <tr class="text-center">
                            <td>{{ $periodo->year }}</td>
                            <td style="white-space: nowrap;">{{ $periodo->period }}</td>
                            <td>{{ $periodo->status }}</td>
                            <td>{{ $periodo->max_enrollments }}</td>
                            <td>
                                @if($periodo->public_notice_file_path)
                                    <a class="btn btn-link"
                                        href="{{ route('schoolterms.publicNotice', $periodo) }}" target="_blank" rel="noopener"
                                        data-toggle="tooltip" data-placement="top"
                                        title="Baixar Edital" aria-label="Baixar Edital"
                                    >
                                        Download
                                    </a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>{{ $periodo->started_at }}</td>
                            <td>{{ $periodo->finished_at }}</td>
                            <td>{{ $periodo->start_date_evaluations }}</td>
                            <td>{{ $periodo->end_date_evaluations }}</td>
                            <td>{{ $periodo->start_date_requisitions }}</td>
                            <td>{{ $periodo->end_date_requisitions }}</td>
                            <td>{{ $periodo->start_date_enrollments }}</td>
                            <td>{{ $periodo->end_date_enrollments }}</td>
                            <td>
                                <a class="text-dark text-decoration-none"
                                    data-toggle="tooltip" data-placement="top"
                                    title="Editar" aria-label="Editar"
                                    href="{{ route('schoolterms.edit', $periodo) }}"
                                >
                                    <i class="fas fa-edit"></i>
                                </a>

                                @can('deletar periodo letivo')
                                    @php $decision = app(\App\Services\DeletionGuard::class)->canDelete($periodo); @endphp
                                    @if($decision['allowed'])
                                        <button type="button" class="btn btn-link text-danger text-decoration-none p-0 ml-2"
                                            data-toggle="modal"
                                            data-target="#deleteSchoolTermModal{{ $periodo->id }}"
                                            title="Excluir cadastro vazio" aria-label="Excluir cadastro vazio"
                                        >
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                        @include('partials.deleteConfirm', [
                                            'modalId' => 'deleteSchoolTermModal'.$periodo->id,
                                            'action' => route('schoolterms.destroy', $periodo),
                                            'entityLabel' => 'o período letivo '.$periodo->period.' de '.$periodo->year,
                                            'dependencies' => $decision['dependencies'],
                                        ])
                                    @else
                                        <span class="text-muted ml-2" title="{{ $decision['reason'] }}" aria-label="{{ $decision['reason'] }}">
                                            <i class="fas fa-trash-alt"></i>
                                        </span>
                                    @endif
                                @endcan
                            </td>
                        </tr>
                    @endforeach
                </table>
            @else
                <p class="text-center">Não há períodos letivos cadastrados</p>
            @endif
        </div>
    </div>
</div>
@endsection