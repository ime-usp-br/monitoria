@extends('parent')

@section('title', 'Aviso de Privacidade')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-10">
            <h1 class="text-center mb-4">Aviso de Privacidade</h1>

            <p>
                O Sistema de Monitoria do IME-USP trata dados pessoais estritamente necessários à
                seleção, ao acompanhamento e à emissão de atestados de monitoria, com base nas
                finalidades institucionais de ensino, pesquisa e administração acadêmica.
            </p>

            <h4>Dados tratados</h4>
            <ul>
                <li>Identificação acadêmica: nome, número USP, e-mail institucional e vínculo.</li>
                <li>Dados de participação: inscrições, seleções, frequências e avaliações.</li>
                <li>Dados de solicitação: turma, disciplina, departamento e atividades previstas.</li>
            </ul>

            <h4>Minimização e acesso</h4>
            <p>
                Telefone, sexo e outros dados sensíveis não são exibidos nas telas do sistema.
                Membros de comissão acessam apenas o próprio departamento; Presidência, Vice-Presidência,
                Secretaria e Administração mantêm a visão global necessária à operação.
            </p>

            <h4>Campos livres</h4>
            <p>
                Os campos de observações e comentários não devem conter dados médicos ou informações
                pessoais sensíveis. A edição de e-mails e atestados adota redação neutra.
            </p>

            <h4>Segurança e retenção</h4>
            <p>
                O acesso é autenticado pela SenhaÚnica USP, as respostas com dados pessoais não são
                armazenadas em cache do navegador e as operações relevantes são auditadas. Os dados
                são mantidos pelo prazo necessário ao cumprimento das obrigações institucionais e legais.
            </p>

            <h4>Canal do titular</h4>
            <p>
                Para exercer direitos de acesso, correção ou eliminação, procure a Secretaria do IME
                ou o encarregado de proteção de dados da USP pelo canal institucional
                <a href="mailto:lgpd@usp.br">lgpd@usp.br</a>.
            </p>
        </div>
    </div>
</div>
@endsection
