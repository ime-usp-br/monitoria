<div class="row custom-form-group align-items-center">
    <div class="col-12 col-lg-4 text-lg-right">
        <label for="name">Nome *</label>
    </div>
    <div class="col-12 col-md-5">
        <input class="custom-form-control" type="text" name="name" id="name"
            value='{{ old('name', $usuario->name ?? '') }}'
            maxlength="255" required
            {!! \App\Support\FormFeedback::attributes($errors, 'name') !!}
        />
        @include('partials.fieldError', ['field' => 'name'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-lg-4 text-lg-right">
        <label for="email">E-mail *</label>
    </div>
    <div class="col-12 col-md-5">
        <input class="custom-form-control" type="email" name="email"
            id="email" value='{{ old('email', $usuario->email ?? '') }}'
            maxlength="255" required
            {!! \App\Support\FormFeedback::attributes($errors, 'email') !!}
        />
        @include('partials.fieldError', ['field' => 'email'])
    </div>
</div>

<div class="row custom-form-group align-items-center">
    <div class="col-12 col-lg-4 text-lg-right">
        <span class="font-weight-bold">Perfis *</span>
    </div>
    <div class="col-12 col-md-5">
        @php
            $administratorFromEnvironment = $administratorFromEnvironment ?? false;
            $administratorSource = $administratorSource ?? 'LOG_AS_ADMINISTRATOR';
        @endphp
        <fieldset aria-required="true" {!! \App\Support\FormFeedback::attributes($errors, 'roles') !!}>
            <legend class="sr-only">Perfis do usuário</legend>
            @foreach ($roles as $role)
                @if ($role->name === 'Administrador')
                    <div class="mb-2">
                        <input class="checkbox" type="checkbox" id="role-{{ $role->id }}"
                            value="{{ $role->name }}"
                            {{ $administratorFromEnvironment ? 'checked' : '' }} disabled
                            aria-describedby="administrator-source-{{ $role->id }}" />
                        @if ($administratorFromEnvironment)
                            <input type="hidden" name="roles[]" value="{{ $role->name }}" />
                        @endif
                        <label for="role-{{ $role->id }}">{{ $role->name }}</label>
                        <small id="administrator-source-{{ $role->id }}" class="form-text text-muted d-block">
                            Fonte única: <code>{{ $administratorSource }}</code>.
                            @if ($administratorFromEnvironment)
                                Concedido pelo ambiente.
                            @else
                                Não concedido pelo ambiente.
                            @endif
                            Alterações por esta tela são revertidas.
                        </small>
                    </div>
                @else
                    <div>
                        <input class="checkbox" type="checkbox" name="roles[]" id="role-{{ $role->id }}"
                            value="{{ $role->name }}"
                            {{ $usuario->roles->contains('name', $role->name) ? 'checked' : '' }} />
                        <label for="role-{{ $role->id }}">{{ $role->name }}</label>
                    </div>
                @endif
            @endforeach
        </fieldset>
        @include('partials.fieldError', ['field' => 'roles'])
    </div>
</div>

<div class="row">
    <div class="col-4 d-none d-lg-block"></div>
    <div class="col-md-12 col-lg-6">
        <button type="submit" class="btn btn-outline-dark">
            {{ $buttonText }}
        </button>
        <a class="btn btn-outline-dark"
            href="{{ route('users.index') }}"
        >
            Cancelar
        </a>
    </div>
</div>
