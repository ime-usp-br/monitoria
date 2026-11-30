@extends('parent')

@section('title', 'Logar Como')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Logar Como</h1>

            <p class="alert alert-warning text-center">
                Impersonação excepcional. O início e o fim são registrados na auditoria
                com ator, alvo, motivo e expiração. Alvos Administrador são recusados.
            </p>

            <form method="POST" action="{{ route('SenhaunicaLoginAs') }}">
                @csrf

                <div class="row custom-form-group justify-content-md-center">
                    <div class="col col-md-2 text-lg-right">
                        <label for="codpes">Número USP</label>
                    </div>
                    <div class="col col-md-auto">
                        <input class="custom-form-control" type="text" name="codpes"
                            id="codpes" required
                        />
                    </div>
                </div>

                <div class="row custom-form-group justify-content-md-center mt-2">
                    <div class="col col-md-2 text-lg-right">
                        <label for="reason">Motivo</label>
                    </div>
                    <div class="col col-md-6">
                        <input class="custom-form-control" type="text" name="reason"
                            id="reason" required maxlength="500"
                        />
                    </div>
                </div>

                <div class="row custom-form-group justify-content-md-center mt-2">
                    <div class="col col-md-2 text-lg-right">
                        <label for="expires_at">Expira em</label>
                    </div>
                    <div class="col col-md-4">
                        <input class="custom-form-control" type="datetime-local" name="expires_at"
                            id="expires_at" required
                            value="{{ now()->addMinutes(config('senhaunica.impersonation.ttl_minutes', 30))->format('Y-m-d\TH:i') }}"
                        />
                    </div>
                </div>

                <div class="row custom-form-group justify-content-md-center mt-3">
                    <div class="col col-md-2"></div>
                    <div class="col col-md-auto">
                        <button class="btn btn-outline-primary" type="submit">Logar</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
