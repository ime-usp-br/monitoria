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

            <form method="GET" action="{{ route('instructors.index') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Nome, N.º USP ou e-mail">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($docentes) > 0)
                <table class="table table-bordered table-striped table-hover">
                    <caption class="sr-only">Docentes cadastrados</caption>
                    <thead>
                    <tr class="text-center">
                        <th scope="col">Nome</th>
                        <th scope="col">N.° USP</th>
                        <th scope="col">E-mail</th>
                        <th scope="col">Departamento</th>
                        <th scope="col">Solicitações de monitores</th>
                        @can('deletar docente')
                            <th scope="col"><span class="sr-only">Ações</span></th>
                        @endcan
                    </tr>

                        </thead>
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
                                        title="Solicitações" aria-label="Solicitações"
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
                                        <button type="button" class="btn btn-link text-danger text-decoration-none p-0"
                                            data-toggle="modal"
                                            data-target="#deleteInstructorModal{{ $docente->id }}"
                                            title="Excluir cadastro vazio" aria-label="Excluir cadastro vazio"
                                        >
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                        @include('partials.deleteConfirm', [
                                            'modalId' => 'deleteInstructorModal'.$docente->id,
                                            'action' => route('instructors.destroy', $docente),
                                            'entityLabel' => 'o docente '.$docente->nome_exibicao,
                                            'dependencies' => $decision['dependencies'],
                                        ])
                                    @else
                                        <span class="text-muted" title="{{ $decision['reason'] }}" aria-label="{{ $decision['reason'] }}">
                                            <i class="fas fa-trash-alt"></i>
                                        </span>
                                    @endif
                                </td>
                            @endcan
                        </tr>
                    @endforeach
                </table>

                {{ $docentes->links() }}
            @else
                <p class="text-center">Não há docentes cadastrados</p>
            @endif
        </div>
    </div>
</div>
@endsection