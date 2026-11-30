@extends('parent')

@section('title', 'Caixa de Saída')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class="text-center mb-4">Caixa de Saída</h1>

            <form method="GET" action="{{ route('mailoutbox.index') }}" class="form-inline justify-content-center mb-3">
                <label class="mr-2">Status:</label>
                <select name="status" class="custom-form-control mr-2">
                    <option value="">Todos</option>
                    @foreach (['queued' => 'Na fila', 'sending' => 'Enviando', 'sent' => 'Enviado', 'failed' => 'Falhou'] as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Destinatário ou mailable">
                <button class="btn btn-outline-dark btn-sm" type="submit">Filtrar</button>
            </form>

            <form method="POST" action="{{ route('mailoutbox.retryFailed') }}" class="text-right mb-2">
                @csrf
                <button class="btn btn-outline-warning btn-sm" type="submit">Reenviar apenas falhas</button>
            </form>

            @php($canSeeTechnicalError = Gate::allows('visualizar monitor de fila'))

            <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                <caption class="sr-only">Caixa de saída de e-mails</caption>
                <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">Mailable</th>
                    <th scope="col">Destinatário</th>
                    <th scope="col">Status</th>
                    <th scope="col">Tentativas</th>
                    <th scope="col">Erro</th>
                    <th scope="col">Enviado em</th>
                    <th scope="col"><span class="sr-only">Ações</span></th>
                </tr>
                @forelse ($outbox as $item)
                    </thead>
                    <tr>
                        <td>{{ $item->id }}</td>
                        <td>{{ class_basename($item->mailable) }}</td>
                        <td>{{ $item->recipient }}</td>
                        <td>
                            @if ($item->status === 'sent') <span class="badge badge-success">Enviado</span>
                            @elseif ($item->status === 'failed') <span class="badge badge-danger">Falhou</span>
                            @elseif ($item->status === 'sending') <span class="badge badge-info">Enviando</span>
                            @else <span class="badge badge-secondary">Na fila</span>
                            @endif
                        </td>
                        <td>{{ $item->attempts }}</td>
                        <td class="text-danger">
                            @if ($item->error)
                                @if ($canSeeTechnicalError)
                                    {{ \App\Services\MailOutboxService::sanitizeErrorText($item->error, 120) }}
                                @else
                                    <span title="Detalhe técnico restrito ao suporte">Falha no envio (detalhe técnico restrito).</span>
                                @endif
                            @endif
                        </td>
                        <td>{{ $item->sent_at?->format('d/m/Y H:i') }}</td>
                        <td>
                            @if ($item->isFailed())
                                <form method="POST" action="{{ route('mailoutbox.retry', $item) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button class="btn btn-outline-dark btn-sm" type="submit">Reenviar</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center">Nenhum envio registrado.</td></tr>
                @endforelse
            </table>

            {{ $outbox->links() }}
        </div>
    </div>
</div>
@endsection
