@extends('parent')

@section('title', 'Docentes')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Docentes</h1>

            <p class="text-right">
                <button class="btn btn-outline-primary" id="btn-search" data-toggle="modal" data-target="#instructorsSearchModal">
                    <i class="fas fa-search"></i>
                    Buscar
                </button>
            </p>

            @include('instructors.modals.search')

            @if (count($docentes) > 0)
                <table class="table table-bordered table-striped table-hover">
                    <tr class="text-center">
                        <th>Nome</th>
                        <th>N.° USP</th>
                        <th>E-mail</th>
                        <th>Departamento</th>
                        <th>Solicitações de monitores</th>
                        @can('deletar docente')
                            <th></th>
                        @endcan
                    </tr>

                    @foreach($docentes as $docente)
                        <tr>
                            <td>{{ $docente->nome_exibicao }}</td>
                            <td class="text-center">{{ $docente->codpes }}</td>
                            <td>{{ $docente->codema }}</td>
                            <td class="text-center">{{ $docente->department->nomabvset }}</td>
                            <td class="text-center">
                                @if($docente->requisitions()->exists())
                                    <a 
                                        data-toggle="tooltip" data-placement="top"
                                        title="Solicitações"
                                        href="{{ route('instructors.requisitions', $docente) }}"
                                        class="btn btn-outline-dark btn-sm"
                                    >
                                        Solicitações
                                    </a>
                                @else
                                    Nenhuma Solicitação
                                @endif
                            </td>
                            @can('deletar docente')
                                @php $decision = app(\App\Services\DeletionGuard::class)->canDelete($docente); @endphp
                                <td class="text-center">
                                    @if($decision['allowed'])
                                        <a class="text-danger text-decoration-none"
                                            data-toggle="modal"
                                            data-target="#deleteInstructorModal{{ $docente->id }}"
                                            title="Excluir cadastro vazio"
                                            href="{{ route('instructors.destroy', $docente) }}"
                                        >
                                            <i class="fas fa-trash-alt"></i>
                                        </a>
                                        @include('partials.deleteConfirm', [
                                            'modalId' => 'deleteInstructorModal'.$docente->id,
                                            'action' => route('instructors.destroy', $docente),
                                            'entityLabel' => 'o docente '.$docente->nome_exibicao,
                                            'dependencies' => $decision['dependencies'],
                                        ])
                                    @else
                                        <span class="text-muted" title="{{ $decision['reason'] }}">
                                            <i class="fas fa-trash-alt"></i>
                                        </span>
                                    @endif
                                </td>
                            @endcan
                        </tr>
                    @endforeach
                </table>
            @else
                <p class="text-center">Não há docentes cadastrados</p>
            @endif
        </div>
    </div>
</div>
@endsection