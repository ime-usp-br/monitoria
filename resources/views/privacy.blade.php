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

            <h4>Seus direitos e a área Meus Dados</h4>
            <p>
                Usuários autenticados podem acessar a área
                <a href="{{ route('personal-data.show') }}">Meus Dados</a> para consultar e exportar
                os próprios dados pessoais em formato JSON. Cada exportação é registrada na trilha de
                auditoria. Para solicitar correção, eliminação, portabilidade ou esclarecimentos,
                procure a Secretaria do IME ou o encarregado de proteção de dados da USP pelo canal
                institucional <a href="mailto:lgpd@usp.br">lgpd@usp.br</a>.
            </p>

            <h4>Subprocessadores e DPAs</h4>
            <p>
                O inventário de subprocessadores e o registro das atividades de tratamento (ROPA)
                estão documentados em <code>docs/auditoria/privacidade/inventario-dados-pessoais-ropa.md</code>.
                A situação contratual (DPA) de cada fornecedor é acompanhada no parecer jurídico
                institucional (DPV-007).
            </p>
            <table class="table table-sm" aria-describedby="subprocessadores-descricao">
                <caption id="subprocessadores-descricao">
                    Subprocessadores que podem receber dados pessoais e situação do DPA.
                </caption>
                <thead>
                    <tr>
                        <th scope="col">Serviço</th>
                        <th scope="col">Finalidade</th>
                        <th scope="col">Dados</th>
                        <th scope="col">DPA / situação</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <th scope="row">SenhaÚnica USP</th>
                        <td>Autenticação e identidade institucional.</td>
                        <td>codpes, nome, e-mail e vínculo.</td>
                        <td>Instrumento institucional da USP; registrar em DPV-007.</td>
                    </tr>
                    <tr>
                        <th scope="row">Replicado USP</th>
                        <td>Consulta de pessoas, turmas e vínculos.</td>
                        <td>Dados acadêmicos e funcionais.</td>
                        <td>Sistema interno da USP; registrar em DPV-007.</td>
                    </tr>
                    <tr>
                        <th scope="row">SMTP institucional</th>
                        <td>Envio de convocações, confirmações e atestados.</td>
                        <td>Nome, codpes, e-mail e conteúdo da comunicação.</td>
                        <td>Contrato do provedor a anexar ao inventário.</td>
                    </tr>
                    <tr>
                        <th scope="row">Sentry/GlitchTip</th>
                        <td>Observabilidade e tratamento de erros.</td>
                        <td>Metadados de erro com PII removida por scrubber.</td>
                        <td>Contrato e localização de processamento a registrar.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
