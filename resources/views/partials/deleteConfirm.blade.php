@php
    $modalId = $modalId ?? 'deleteConfirmModal';
    $buttonText = $buttonText ?? 'Excluir cadastro vazio';
@endphp

<div class="modal fade" id="{{ $modalId }}"
    role="dialog" aria-labelledby="{{ $modalId }}Label" aria-hidden="true"
>
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="{{ $modalId }}Label">
                    Confirmar exclusão
                </h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <p>
                    Você vai excluir <strong>{{ $entityLabel }}</strong>.
                </p>

                @if(!empty($dependencies))
                    <p>Serão verificados os seguintes vínculos antes da exclusão:</p>
                    <ul>
                        @foreach($dependencies as $dependency)
                            <li>{{ $dependency['label'] }}: {{ $dependency['count'] }}</li>
                        @endforeach
                    </ul>
                @else
                    <p>Este cadastro não possui histórico vinculado e pode ser removido.</p>
                @endif

                <p class="text-muted mb-0">
                    Somente cadastros vazios podem ser excluídos. A exclusão é definitiva
                    e será registrada na trilha de auditoria.
                </p>
            </div>
            <div class="modal-footer">
                <form method="POST" action="{{ $action }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger">
                        {{ $buttonText }}
                    </button>
                </form>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    Cancelar
                </button>
            </div>
        </div>
    </div>
</div>
