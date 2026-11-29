@extends('parent')

@section('title', 'Formulário de Requisição de Monitor(es)')

@section('content')
@parent
<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <h1 class='text-center'>
                Formulário de Requisição de Monitor(es)
            </h1>
            
            <form method="POST"
                action="{{ route('requisitions.update', $turma->requisition) }}"
            >
                @method('patch')
                @csrf
                @include('requisitions.partials.form', ['buttonText' => 'Salvar'])
            </form>

            @if($manager ?? false)
                <hr/>
                <div class="row mt-3">
                    <div class="col-md-6">
                        <h5>Transferir docente responsável</h5>
                        <form method="POST" action="{{ route('requisitions.transfer', $turma->requisition) }}">
                            @csrf
                            @method('PATCH')
                            <select name="instructor_id" class="custom-form-control mb-2" required>
                                @foreach($instructors as $docente)
                                    <option value="{{ $docente->id }}" @selected((int) $docente->id === (int) $turma->requisition->instructor_id)>
                                        {{ $docente->nome_exibicao }} ({{ $docente->codpes }})
                                    </option>
                                @endforeach
                            </select>
                            <button class="btn btn-outline-primary w-100" type="submit">Transferir responsável</button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <h5>Excluir solicitação</h5>
                        <p class="text-muted small">Permitido apenas sem monitorias vinculadas. Se houver monitoria, use Preterir/Desligar em Monitores.</p>
                        <form method="POST" action="{{ route('requisitions.destroy', $turma->requisition) }}"
                            onsubmit="return confirm('Excluir esta solicitação vazia?');">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-outline-danger w-100" type="submit">Excluir solicitação</button>
                        </form>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
 @parent
@endsection