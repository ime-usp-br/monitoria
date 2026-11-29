@php
    $field = $field ?? null;
    $errorId = $field ? \App\Support\FormFeedback::errorId($field) : null;
@endphp

@if($field && $errors->has($field))
    <div id="{{ $errorId }}" class="invalid-feedback d-block mt-1" role="alert">
        {{ $errors->first($field) }}
    </div>
@endif
