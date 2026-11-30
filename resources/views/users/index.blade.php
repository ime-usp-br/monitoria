@extends('parent')

@section('title', 'Usuários')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Usuários</h1>

            <p class="text-right">
                <button class="btn btn-outline-primary" id="btn-search" data-toggle="modal" data-target="#usersSearchModal">
                    <i class="fas fa-search"></i>
                    Buscar
                </button>
            </p>

            @include('users.modals.search')

            <form method="GET" action="{{ route('users.index') }}" class="form-inline justify-content-center mb-3">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Nome, e-mail ou N.º USP">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($usuarios) > 0)
                <table class="table table-bordered table-striped table-hover">
                    <caption class="sr-only">Usuários cadastrados</caption>
                    <thead>
                    <tr>
                        <th scope="col">Nome</th>
                        <th scope="col">Número USP</th>
                        <th scope="col">E-mail</th>
                        <th scope="col">Perfil</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>

                        </thead>
                    @foreach($usuarios as $usuario)
                        <tr>
                            <td>{{ $usuario->name }}</td>
                            <td>{{ $usuario->codpes }}</td>
                            <td>{{ $usuario->email }}</td>
                            <td>{{ $usuario->getRoleNames()->implode(', ') }}</td>
                            <td class="text-center">
                                <a class="text-dark text-decoration-none"
                                    data-toggle="tooltip" data-placement="top"
                                    title="Editar" aria-label="Editar"
                                    href="{{ route('users.edit', $usuario) }}"
                                >
                                    <i class="fas fa-edit"></i>
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </table>
                <div class="d-flex justify-content-center">
                    {{ $usuarios->links() }}
                </div>
            @else
                <p class="text-center">Não há usuários cadastrados</p>
            @endif
        </div>
    </div>
</div>
@endsection