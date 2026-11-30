@extends('parent')

@section('title', 'Meus Dados')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-10">
            <h1 class="text-center mb-4">Meus Dados</h1>

            <p>
                Esta área permite consultar e exportar os dados pessoais que o Sistema de Monitoria
                mantém sobre você. A exportação é gerada a partir da sua própria conta autenticada e
                registra a solicitação de atendimento.
            </p>

            <section aria-labelledby="dados-titular">
                <h2 id="dados-titular" class="h4">Titular autenticado</h2>
                <dl class="row">
                    <dt class="col-sm-3">Nome</dt>
                    <dd class="col-sm-9">{{ Auth::user()->getNomeExibicaoAttribute() }}</dd>

                    <dt class="col-sm-3">Número USP</dt>
                    <dd class="col-sm-9">{{ Auth::user()->codpes }}</dd>

                    <dt class="col-sm-3">E-mail</dt>
                    <dd class="col-sm-9">{{ Auth::user()->email }}</dd>
                </dl>
            </section>

            <section aria-labelledby="exportacao" class="mt-4">
                <h2 id="exportacao" class="h4">Exportação dos seus dados</h2>
                <p>
                    O arquivo JSON reúne sua identificação, inscrições, seleções, frequências,
                    cursos, históricos escolares, atestados e a trilha de auditoria relacionada às
                    suas monitorias. Dados de terceiros que aparecem em solicitações compartilhadas,
                    indicações, bolsas, autoria docente e trilha de auditoria são substituídos por
                    <strong>***</strong> antes da geração do arquivo.
                </p>

                <form method="POST" action="{{ route('personal-data.export') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">
                        Exportar meus dados (JSON)
                    </button>
                </form>
            </section>

            <section aria-labelledby="outros-direitos" class="mt-4">
                <h2 id="outros-direitos" class="h4">Correção, eliminação e outros direitos</h2>
                <p>
                    Para solicitar correção, eliminação, portabilidade ou esclarecimentos, procure a
                    Secretaria do IME ou o encarregado de proteção de dados da USP pelo canal
                    <a href="mailto:lgpd@usp.br">lgpd@usp.br</a>. Consulte também o
                    <a href="{{ route('privacy') }}">Aviso de Privacidade</a> e o inventário de
                    subprocessadores.
                </p>
            </section>
        </div>
    </div>
</div>
@endsection
