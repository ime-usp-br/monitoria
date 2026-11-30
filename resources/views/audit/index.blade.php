@extends('parent')

@section('title', 'Auditoria')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class="text-center mb-4">Trilha de Auditoria</h1>

            <p class="text-muted text-center">
                Leitura restrita a Administrador e Secretaria. Este acesso também é registrado.
            </p>

            <form method="GET" action="{{ route('audit.index') }}" class="form-inline justify-content-center mb-3">
                <label class="mr-2" for="audit-action">Ação</label>
                <input class="form-control mr-2" type="search" name="action" id="audit-action"
                    value="{{ $filters['action'] ?? '' }}" placeholder="Ex.: impersonation.started">

                <label class="mr-2" for="audit-actor">Ator</label>
                <input class="form-control mr-2" type="search" name="actor" id="audit-actor"
                    value="{{ $filters['actor'] ?? '' }}" placeholder="Nome ou codpes">

                <label class="mr-2" for="audit-from">De</label>
                <input class="form-control mr-2" type="date" name="from" id="audit-from"
                    value="{{ $filters['from'] ?? '' }}">

                <label class="mr-2" for="audit-to">Até</label>
                <input class="form-control mr-2" type="date" name="to" id="audit-to"
                    value="{{ $filters['to'] ?? '' }}">

                <button class="btn btn-outline-dark" type="submit">Filtrar</button>
            </form>

            <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                <caption class="sr-only">Eventos da trilha de auditoria</caption>
                <thead>
                    <tr>
                        <th scope="col">#</th>
                        <th scope="col">Data</th>
                        <th scope="col">Ator</th>
                        <th scope="col">Ação</th>
                        <th scope="col">Entidade</th>
                        <th scope="col">IP</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td>{{ $log->id }}</td>
                        <td>{{ $log->created_at?->format('d/m/Y H:i:s') }}</td>
                        <td>
                            {{ $log->actor?->nome_exibicao ?: ($log->actor_codpes !== '' ? $log->actor_codpes : 'Não identificado') }}
                        </td>
                        <td>{{ $log->action }}</td>
                        <td>
                            {{ class_basename($log->entity_type) }}
                            @if ($log->entity_id)
                                #{{ $log->entity_id }}
                            @endif
                        </td>
                        <td>{{ $log->ip ?? '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center">Nenhum evento registrado.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>

            {{ $logs->links() }}
        </div>
    </div>
</div>
@endsection
