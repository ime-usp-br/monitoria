{{--
    Modal acessível canônico (RGN-006 / WCAG 2.1/2.2 AA).

    Uso:
        @component('partials.modal', ['modalId' => 'xModal', 'title' => 'Título'])
            <div class="modal-body">...</div>
            <div class="modal-footer">...</div>
        @endcomponent

    O wrapper sempre recebe tabindex="-1", role="dialog", aria-modal e um
    rótulo (aria-labelledby) apontando para o título; o foco é devolvido ao
    acionador por resources/js/app-legacy.js ao fechar.
--}}
@php
    $modalId = $modalId ?? 'modal';
    $labelledby = $labelledby ?? $modalId . 'Label';
    $headerClass = $headerClass ?? '';
@endphp
<div class="modal fade" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="{{ $labelledby }}">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header {{ $headerClass }}">
                <h4 class="modal-title" id="{{ $labelledby }}">{{ $title ?? '' }}</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            {{ $slot }}
        </div>
    </div>
</div>
