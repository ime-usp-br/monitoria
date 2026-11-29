# ESPECIFICAÇÃO NORMATIVA VIGENTE — Sistema de Monitoria do IME-USP

## Cabeçalho de Vigência

- **Último ciclo consolidado:** Ciclo 01
- **Data de consolidação:** 2026-11-29 13:13:17
- **Deliberação de origem deste ciclo:** `docs/auditoria/consolidado/deliberacao-ciclo-01.md`
- **Escopo da reforma deste ciclo:** 34 `DOS-xxx` (15 deliberações de política e negócio, 13 diretrizes técnicas homologadas e 6 correções técnicas unânimes) que consolidam calendário, vínculo de frequência, acessibilidade, integração com o Replicado, documentos oficiais, privacidade, auditoria, entrega e baseline.
- **Regras ativas:** 11 `INV`, 22 `RGN`, 17 `DTC` e 39 `CTN` (total de 89 itens normativos ativos); 11 riscos residuais ativos (`RRS`).

## 1. Invariantes Canônicas Globais (`INV-001` a `INV-011`)

### INV-001 — Fonte única de período letivo vigente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O período letivo vigente deve ser resolvido por uma única fonte canônica baseada no status do período, com reconciliação explícita entre status e datas; nenhum componente pode implementar resolvedor concorrente de período vigente.
- **Gatilhos e pré-condições:** Toda decisão de inscrição, solicitação, eleição, confirmação de vaga, frequência, avaliação, relatório, atestado ou importação que dependa de período letivo vigente.
- **Comportamento obrigatório:** Resolver o período por status canônico reconciliado com as datas, registrar o período efetivamente utilizado na operação e expor o resolvedor único aos consumidores internos.
- **Vedações:** Consultar período vigente por data isolada; manter resolvedores paralelos (`SchoolTermLocator`, `getSchoolTermIn*Period`, `getOpenSchoolTerm`); inferir vigência sem status.
- **DOS de origem:** `DOS-001`
- **Arquivos/componentes afetados:** `SchoolTerm`, `SchoolTermLocator`, `ClosureService`, `SchoolTermClosureService`, `SchoolTermService`, `SelectionController`, `EnrollmentController`, `StoreSchoolTermRequest`, migrations `2026_11_29_000003` e `2026_11_29_000005`.

### INV-002 — Coerência entre status de seleção e exercício

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Os estados de seleção e de período letivo devem ser mutuamente coerentes; nenhuma seleção pode permanecer `Ativo` em período `Encerrado`, e "monitor eleito" designa exclusivamente seleção `Ativo` ou `Concluído`.
- **Gatilhos e pré-condições:** Encerramento de período, reabertura, confirmação de vaga, geração de relatório interno ou externo e emissão de atestado.
- **Comportamento obrigatório:** Aplicar cascata de encerramento que converta `Ativo` em `Concluído`; segregar pendentes e recusados das contagens de eleitos; rejeitar transição que produza seleção `Ativo` em período `Encerrado`.
- **Vedações:** Contabilizar `Aguardando Confirmação` ou `Recusado` como eleito; manter seleção `Ativo` após encerramento; reabrir período sem reconciliar os estados das seleções.
- **DOS de origem:** `DOS-001`, `DOS-009`
- **Arquivos/componentes afetados:** `ClosureService`, `SchoolTermService`, `SchoolTerm`, `SelectionConfirmationService`, `ReportService`, views LaTeX do relatório.

### INV-003 — Escopo departamental obrigatório em leitura

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Toda leitura de inscritos, requisições, avaliações, comentários e relatórios realizada por Membro de Comissão deve ser limitada ao departamento vinculado ao seu papel; acesso global exige permissão explícita e registrada.
- **Gatilhos e pré-condições:** Qualquer listagem, detalhe, exportação, relatório ou endpoint que exponha dados de alunos, docentes, inscrições, requisições ou avaliações a Membro de Comissão.
- **Comportamento obrigatório:** Aplicar filtro departamental na consulta e na policy; mascarar texto livre e bolsas socioeconômicas para não envolvidos; negar acesso fora do escopo com resposta auditável.
- **Vedações:** Depender apenas de Gate ou de policy de turma sem filtro departamental; listar dados globalmente; exibir campos livres e bolsas sem necessidade de decisão.
- **DOS de origem:** `DOS-011`
- **Arquivos/componentes afetados:** `SelectionController@enrollments`, `SchoolClassController@enrollments`, `SchoolClassPolicy`, `InstructorController`, `SelfEvaluationController`, `InstructorEvaluationController`, `ReportService`, `config/permissions.php`, views de inscritos.

### INV-004 — Não repúdio da trilha de auditoria

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** A trilha de auditoria deve registrar ator, ação, alvo, correlação e momento de toda operação crítica, incluindo autenticação, impersonação e operações executadas por links públicos, e deve ser imutável fora do ORM.
- **Gatilhos e pré-condições:** Login, logout, impersonação, inscrição, seleção, alteração de modelo de e-mail, alteração de turma, alteração de histórico escolar, dispensa e acesso à própria trilha.
- **Comportamento obrigatório:** Registrar evento com ator identificado (ou marcador explícito de link público), propagar `correlation_id`, aplicar controle de imutabilidade no banco e definir retenção da trilha.
- **Vedações:** Imutabilidade restrita ao Eloquent; ator nulo em operações rastreáveis; ausência de eventos de autenticação e impersonação; leitura da auditoria sem registro do próprio acesso.
- **DOS de origem:** `DOS-014`
- **Arquivos/componentes afetados:** `AuditLogger`, `AuditLog`, `AuthServiceProvider`, `config/senhaunica.php`, rotas `/loginas` e `/undologinas`, migration `2026_11_29_000001_create_audit_logs_table.php`.

### INV-005 — Integridade física e vocabulário canônico de status

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O schema deve impor por construção as invariantes centrais de unicidade, referência e domínio de status, e o vocabulário de status deve ser único entre banco, ORM e interface.
- **Gatilhos e pré-condições:** Criação ou alteração de migrations, modelos, enums, formulários e consultas que leiam ou gravem status, vínculos e relações.
- **Comportamento obrigatório:** Sanear órfãos e duplicatas antes de aplicar constraints; impor `UNIQUE`, `FOREIGN KEY` e `CHECK` compatíveis com o legado; centralizar valores de status em enum ou constante única.
- **Vedações:** Status `VARCHAR` sem `CHECK`; pivôs sem `FOREIGN KEY` ou `UNIQUE`; valores legados divergentes do enum; denormalização sem coerência com a entidade de origem.
- **DOS de origem:** `DOS-007`
- **Arquivos/componentes afetados:** migrations `2026_11_29_000002`, `000003`, `000005`, `000007`, `000011`, `000013`; `selections`; `school_terms`; `model_has_scholarships`; pivôs `instructor_school_class`, `class_schedule_school_class`, `activity_requisition`; `SelectionStatus`; `SchoolTermStatus`.

### INV-006 — Comunicação assíncrona via outbox transacional

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Todo envio de e-mail ou comunicação assíncrona deve ser persistido em `mail_outbox` na mesma transação da regra de negócio e processado por worker dedicado com chave de idempotência; não é permitido disparo direto fora da outbox.
- **Gatilhos e pré-condições:** Convocações, confirmações, avisos, reenvios, disparos em massa e comunicações agendadas.
- **Comportamento obrigatório:** Gravar a outbox e a regra de negócio atomicamente; processar por worker dedicado; aplicar idempotência e varredura de linhas órfãs; separar filas por domínio.
- **Vedações:** `Mail::to()->queue()` direto; payload não versionado; linha `queued` sem varredura; worker único para todas as filas sem isolamento.
- **DOS de origem:** `DOS-016`
- **Arquivos/componentes afetados:** `MailOutboxService`, `EmailController`, `SelectionConfirmationService`, `ScheduledTasks`, `MarkMailOutboxFailed`, `entrypoint.sh`, `config/queue.php`.

### INV-007 — Falha fechada de produção

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Em produção, configuração insegura de autenticação, URL, proxy, e-mail ou banco deve impedir a inicialização da aplicação; a prontidão do serviço deve verificar banco e fila.
- **Gatilhos e pré-condições:** Boot da aplicação em `APP_ENV=production`, deploy e verificação de saúde do container.
- **Comportamento obrigatório:** Validar `SENHAUNICA_DEV`, `SENHAUNICA_DEBUG`, `SENHAUNICA_DISABLE_LOGINAS`, `APP_URL` HTTPS, `FORCE_HTTPS`, `TRUSTED_PROXIES` restrito ao proxy, `MAIL_ENCRYPTION` seguro e TLS de banco; separar liveness de readiness.
- **Vedações:** Aceitar defaults de desenvolvimento em produção; validador parcial; healthcheck que não consulta dependências; tratar `/up` como prova de prontidão.
- **DOS de origem:** `DOS-019`
- **Arquivos/componentes afetados:** `ProductionConfigValidator`, `config/senhaunica.php`, `config/mail.php`, `config/database.php`, `docker-compose.yml`, `.env.example`, `scripts/healthcheck.sh`, `TrustHosts`.

### INV-008 — Autoria e versão de documento oficial

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Avaliações e atestados devem registrar o docente responsável por `instructor_id` e snapshot de nome e cargo; todo documento oficial deve ter versão vigente inequívoca e fotografia datada, sem reescrita de autoria histórica.
- **Gatilhos e pré-condições:** Criação e edição de avaliação, criação, reemissão e consulta de atestado, geração de relatório e substituição de histórico escolar.
- **Comportamento obrigatório:** Congelar responsável e snapshot no momento do registro; versionar documentos com marcador de vigência; invalidar cache por evento e por hash de template, script e configuração.
- **Vedações:** Derivar docente de solicitação mutável; reescrever autoria em transferência de solicitação; servir PDF antigo como atual; descartar versões sem política de retenção.
- **DOS de origem:** `DOS-008`, `DOS-028`
- **Arquivos/componentes afetados:** `InstructorEvaluation`, `CertificateService`, `CertificateController`, `CertificateRequest`, `ReportService`, `ReportPdfCache`, `ReportCacheObserver`, `SchoolRecordController`, `SchoolRecord`, views LaTeX.

### INV-009 — Ciclo de vida de dados pessoais

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Toda entidade que armazene dado pessoal deve ter prazo de retenção definido, base legal associada à atividade, mecanismo de expurgo ou anonimização e canal de atendimento ao titular.
- **Gatilhos e pré-condições:** Persistência de PII em outbox, logs de auditoria, histórico escolar, atestados, PDFs e relatórios; solicitação de titular; descarte por idade.
- **Comportamento obrigatório:** Aplicar prazos por entidade com job idempotente de expurgo; anonimizar de forma irreversível preservando agregados; manter inventário de subprocessadores e DPA; disponibilizar exportação e solicitação de titular.
- **Vedações:** Retenção indefinida; `hard delete` bloqueado sem alternativa de anonimização; payload de e-mail com PII sem TTL; ausência de canal de DSAR.
- **DOS de origem:** `DOS-012`
- **Arquivos/componentes afetados:** `MailOutboxService`, `AuditLogger`, `AuditLog`, `DeletionGuard`, `StudentController`, `SchoolRecordController`, `ReportPdfCache`, `config/replicado.php`, migrations de `audit_logs` e `mail_outbox`.

### INV-010 — Identidade canônica e papéis por vínculo

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** `codpes` deve ter tipo único e canônico em todo o sistema; os papéis de Aluno e Docente devem resultar da união dos vínculos ativos; o papel Administrador deve ter fonte única no ambiente.
- **Gatilhos e pré-condições:** Sincronização de vínculos, login, edição de usuário, concessão ou revogação de papéis e consultas que relacionem pessoa a aluno ou docente.
- **Comportamento obrigatório:** Unir os vínculos ativos para compor papéis; tratar Administrador como derivado exclusivamente do ambiente, com a interface indicando a fonte; normalizar `codpes` como string única com referência lógica.
- **Vedações:** Aplicar apenas o vínculo mais recente; revogar Administrador silenciosamente em gravação; manter tipos divergentes de `codpes`.
- **DOS de origem:** `DOS-015`
- **Arquivos/componentes afetados:** `User`, `UserController`, `VinculoData`, migration `2026_11_29_000011`.

### INV-011 — Semântica explícita de indisponibilidade externa

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Toda resposta de fonte externa deve distinguir indisponibilidade de ausência de dados; indisponibilidade não pode ser convertida em lista vazia, em sucesso de importação ou em escrita em branco.
- **Gatilhos e pré-condições:** Consultas ao Replicado, importação de turmas, login de aluno, atualização de docente e qualquer leitura ou escrita dependente de fonte externa.
- **Comportamento obrigatório:** Retornar estado tipificado (`unavailable` ou `vazio`); falhar fechado em escrita; usar cache ou snapshot somente em leitura; resetar conexão em falha e interromper o fluxo com erro observável.
- **Vedações:** Converter falha em `[]`; permitir `die()` no caminho de runtime; executar `updateOrCreate` com dados vazios; reutilizar conexão morta em retry.
- **DOS de origem:** `DOS-004`
- **Arquivos/componentes afetados:** `ReplicadoService`, `vendor/uspdev/replicado`, `MainController`, `Student`, `Instructor`, `SchoolClass`, `ProcessGetSchoolClassesFromReplicado`.

## 2. Regras Normativas Vigentes (`RGN-001` a `RGN-022`)

### RGN-001 — Janela inclusiva e fechamento após o último dia

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O último dia do período letivo conta para frequência e avaliação, e o fechamento automático ocorre após 23:59:59 desse dia.
- **Gatilhos e pré-condições:** Cálculo de janelas de frequência e avaliação; execução do fechamento automático; exibição de prazo ao usuário.
- **Comportamento obrigatório:** Comparar instantes, e não apenas datas, e manter a janela inclusiva até o fim do último dia.
- **Vedações:** Encerrar o período às 00:00 do último dia; tratar o último dia como não operacional.
- **DOS de origem:** `DOS-001`
- **Arquivos/componentes afetados:** `ClosureService`, `SchoolTerm`.

### RGN-002 — Cascata transacional de encerramento e destino de pendências

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Todo encerramento de período, manual ou automático, deve executar cascata transacional que converta seleções `Ativo` em `Concluído`; pendências seguem decadência com aviso e confirmação da Secretaria.
- **Gatilhos e pré-condições:** Encerramento manual pela Secretaria, fechamento automático pelo scheduler ou reabertura de período.
- **Comportamento obrigatório:** Executar a cascata na mesma transação do encerramento; notificar pendências; registrar o efeito e o responsável; impedir estado parcial.
- **Vedações:** Gravar `Encerrado` sem converter seleções; scheduler que ignora período encerrado manualmente; encerramento que deixa pendências sem destino.
- **DOS de origem:** `DOS-001`
- **Arquivos/componentes afetados:** `SchoolTermService`, `SchoolTermClosureService`, `SelectionConfirmationService`, `ClosureService`, `SchoolTerm`.

### RGN-003 — Eleição restrita ao período aberto com exceção auditada

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** A eleição de monitor é permitida apenas em período aberto e para turma e inscrição pertencentes ao período; a exceção da Secretaria é permitida somente com registro e auditoria.
- **Gatilhos e pré-condições:** Tentativa de eleição por Membro de Comissão, Docente ou Secretaria; eleição sobre turma ou inscrição de período distinto.
- **Comportamento obrigatório:** Validar status do período e vínculo da turma e da inscrição; registrar motivo, ator e período quando a exceção da Secretaria for aplicada.
- **Vedações:** Eleger em período fechado sem exceção; eleger turma ou inscrição de outro período; executar exceção sem trilha.
- **DOS de origem:** `DOS-001`
- **Arquivos/componentes afetados:** `SelectionController`, `EnrollmentController`, `SchoolTerm`, `ClosureService`.

### RGN-004 — Reaproveitamento de frequência e vínculo explícito

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Na reposição após desligamento, as frequências existentes devem ser reaproveitadas e vinculadas ao novo registro de seleção; a frequência deve armazenar ano e vínculo com a seleção.
- **Gatilhos e pré-condições:** Reeleição de monitor desligado e confirmação do novo registro.
- **Comportamento obrigatório:** Vincular frequências existentes ao novo registro; gravar ano e vínculo; impedir duplicidade de meses; contabilizar para o atestado conforme o vínculo.
- **Vedações:** Recriar os quatro meses e colidir com a unicidade de frequência; buscar a primeira seleção do aluno na turma; manter frequência sem vínculo.
- **DOS de origem:** `DOS-002`
- **Arquivos/componentes afetados:** `Frequency`, `FrequencyService`, `TutorController`, `SelectionConfirmationService`, migrations de frequência.

### RGN-005 — Identificação do docente e retificação com histórico

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O link de registro de frequência deve identificar o docente responsável, e a retificação de frequência é permitida enquanto a seleção estiver `Em Andamento`, com histórico completo.
- **Gatilhos e pré-condições:** Abertura de link assinado de frequência, marcação ou desmarcação de presença e retificação de registro.
- **Comportamento obrigatório:** Identificar o docente no ato do registro; manter trilha de alterações; exibir o histórico da retificação.
- **Vedações:** Link portador sem identificação de autoria; alteração de presença sem trilha; retificação fora de `Em Andamento` sem controle.
- **DOS de origem:** `DOS-002`
- **Arquivos/componentes afetados:** `FrequencyController`, `FrequencyService`, `Frequency`.

### RGN-006 — Compromisso WCAG 2.1/2.2 AA e padrão de interação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O sistema mantém o compromisso com WCAG 2.1/2.2 nível AA; todo elemento interativo deve ser operável por teclado, possuir nome acessível, foco visível e comportamento de modal que preserve o foco.
- **Gatilhos e pré-condições:** Qualquer tela, componente, modal, tabela, formulário, filtro, upload ou ação administrativa.
- **Comportamento obrigatório:** Utilizar botão ou link nativo operável; adotar partial único de modal com `tabindex="-1"` e retorno de foco; preservar foco visível e contraste mínimo.
- **Vedações:** `<a>` sem `href` como botão; `outline:none` sem substituto acessível; modal sem controle de foco; controle sem nome acessível.
- **DOS de origem:** `DOS-003`
- **Arquivos/componentes afetados:** views Blade de turmas, requisições, seleções, relatórios e modelos; `public/css/app.css`; `public/js/app-legacy.js`; `public/js/page-utils.js`; `resources/views/parent.blade.php`; `tests/Feature/UI/AccessibilityStaticTest.php`.

### RGN-007 — Validação por campo, confirmação e internacionalização

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Os erros de validação devem ser apresentados por campo com `aria-invalid` e `aria-describedby`, a partir de fonte única de restrições; ações irreversíveis exigem confirmação e disparos em massa usam dupla etapa; datas são exibidas em `d/m/Y` com fuso explícito.
- **Gatilhos e pré-condições:** Submissão de formulário, execução de ação irreversível, disparo em massa, operação acima de 2 s e exibição de data ou erro técnico.
- **Comportamento obrigatório:** Associar erro ao campo; extrair chaves de i18n; exibir loading em operação acima de 2 s; apresentar erro amigável com detalhe restrito.
- **Vedações:** Erro apenas em sumário global; exibir data ISO na interface sem fuso; expor detalhe técnico ao usuário comum; confirmar ação irreversível em clique único.
- **DOS de origem:** `DOS-003`
- **Arquivos/componentes afetados:** `resources/views/parent.blade.php`, views Blade, Form Requests, `public/css/app.css`, `public/js/app-legacy.js`.

### RGN-008 — Docente responsável e snapshot de autoria

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** A avaliação e o pedido de atestado devem guardar `instructor_id` e snapshot de nome e cargo; o docente principal é designado na seleção e congelado.
- **Gatilhos e pré-condições:** Registro de avaliação, criação de pedido de atestado e transferência de solicitação de docente.
- **Comportamento obrigatório:** Persistir o docente responsável e o snapshot no momento do registro; congelar o responsável na seleção; preservar o histórico em transferência.
- **Vedações:** Derivar docente de solicitação mutável; reescrever avaliação ou atestado histórico em transferência; emitir documento sem responsável identificado.
- **DOS de origem:** `DOS-008`
- **Arquivos/componentes afetados:** `InstructorEvaluation`, `CertificateService`, `CertificateRequest`, `InstructorEvaluationController`, `Selection`.

### RGN-009 — Atestado: unicidade, status real e prazo de avaliação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Novo pedido de atestado só é permitido após estado de `erro` ou cancelamento, com histórico; o status do pedido reflete o estado real da outbox; reemissões são controladas por `UNIQUE(protocol)` e marca de reemissão; a avaliação é editável pelo autor no prazo e, depois, apenas pela Secretaria com justificativa e auditoria.
- **Gatilhos e pré-condições:** Criação, reemissão e consulta de atestado; edição de autoavaliação ou avaliação docente.
- **Comportamento obrigatório:** Vincular status ao resultado real do envio; manter protocolo único; marcar reemissão; aplicar janela e auditoria na edição.
- **Vedações:** Criar novo pedido a cada POST; registrar `enviado` no enfileiramento como se fosse entrega; editar avaliação fora do prazo sem justificativa e auditoria.
- **DOS de origem:** `DOS-008`
- **Arquivos/componentes afetados:** `CertificateService`, `CertificateController`, `certificate_requests`, `SelfEvaluationController`, `InstructorEvaluationController`.

### RGN-010 — Semântica de "monitor eleito"

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** "Monitor eleito" designa exclusivamente seleção `Ativo` ou `Concluído`; seleções pendentes e recusadas são apresentadas em colunas separadas; o PDF e o relatório externo declaram qual série é oficial.
- **Gatilhos e pré-condições:** Geração do relatório interno, do PDF e do relatório externo consumido por token.
- **Comportamento obrigatório:** Calcular eleitos por `Ativo` e `Concluído`; segregar pendentes e recusados; declarar a série oficial no documento.
- **Vedações:** Contar todo status diferente de `Desligado`; misturar seleção e exercício na mesma coluna; omitir a definição da série oficial.
- **DOS de origem:** `DOS-009`
- **Arquivos/componentes afetados:** `ReportService`, views LaTeX do relatório, `ReportController@external`.

### RGN-011 — Cota informativa, prioridade e solicitação de referência

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O número solicitado é meta informativa com alerta e justificativa obrigatória ao ser excedido; a solicitação de referência é escolhida explicitamente pela maior prioridade e, em empate, pela mais recente, com registro de ciência; a relação turma–requisição permanece 1:N com leitura explícita e agregados por turma.
- **Gatilhos e pré-condições:** Eleição acima do número solicitado, seleção de solicitação de referência em turma multi-docente e geração de relatório por turma.
- **Comportamento obrigatório:** Alertar e exigir justificativa ao exceder a meta; registrar a solicitação de referência e a ciência; agregar por turma de forma reconciliada com o relatório.
- **Vedações:** Bloquear sem justificativa; usar `hasOne` sem ordem; escolher solicitação arbitrária; omitir a agregação por turma.
- **DOS de origem:** `DOS-010`
- **Arquivos/componentes afetados:** `SelectionController`, `RequisitionResolver`, `SchoolClass`, `ReportService`, `Instructor::getRequests`, `NotifyInstructorAboutSelectAssistant`.

### RGN-012 — Escopo departamental e mascaramento de dados sensíveis

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Leituras de inscritos, requisições, avaliações e relatório são limitadas ao departamento do Membro; texto livre e bolsas socioeconômicas são mascarados para não envolvidos; ação dependente do Replicado é bloqueada com aviso; o acesso de Membro é definido por departamento vinculado, não por `Instructor`.
- **Gatilhos e pré-condições:** Acesso de Membro de Comissão a listagens, detalhes, avaliações e relatórios; falha do Replicado em fluxo que dependa de cadastro.
- **Comportamento obrigatório:** Aplicar o escopo em todas as leituras; mascarar campos sensíveis; bloquear a ação com aviso quando o Replicado estiver indisponível; autorizar Membro pelo departamento.
- **Vedações:** Leitura cross-departamento; exibir campos livres e bolsas sem necessidade; converter falha do Replicado em cadastro incompleto.
- **DOS de origem:** `DOS-011`
- **Arquivos/componentes afetados:** `SelectionController@enrollments`, `SchoolClassPolicy`, `InstructorController`, `SelfEvaluationController`, `InstructorEvaluationController`, `ReportService`, views de inscritos.

### RGN-013 — Retenção, anonimização, DSAR e subprocessadores

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Cada entidade com dado pessoal tem prazo legal de guarda e job de expurgo; a anonimização é irreversível e preserva agregados; cada atividade de tratamento declara base legal; existe área de acesso do titular com exportação e solicitação; subprocessadores são inventariados com DPA.
- **Gatilhos e pré-condições:** Expurgo por idade, solicitação de titular, descarte de histórico, revisão de subprocessadores e auditoria de retenção.
- **Comportamento obrigatório:** Executar expurgo idempotente; anonimizar preservando agregados; disponibilizar exportação e solicitação; manter inventário e DPA; arquivar histórico com evento.
- **Vedações:** Retenção indefinida; eliminação bloqueada sem anonimização; ausência de inventário de subprocessadores; expurgo que apaga prova de exercício sem política.
- **DOS de origem:** `DOS-012`
- **Arquivos/componentes afetados:** `MailOutboxService`, `AuditLogger`, `AuditLog`, `DeletionGuard`, `SchoolRecordController`, `ReportPdfCache`, `config/replicado.php`.

### RGN-014 — Backup cifrado offsite e restauração comprovada

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O backup deve ser cifrado com chave gerenciada fora do host, ter manifest assinado ou com HMAC e ser armazenado offsite; a execução é diária por cron ou systemd; RTO de 4 a 8 horas e RPO de 24 horas devem ser comprovados por restore trimestral; `.env` é excluído do pacote ou substituído por segredos do cofre.
- **Gatilhos e pré-condições:** Execução diária de backup, restauração, auditoria de continuidade e revisão de segredos.
- **Comportamento obrigatório:** Cifrar e assinar o artefato; enviar offsite; agendar execução; registrar evidência de restore e medir RTO e RPO; remover `.env` ou usar cofre.
- **Vedações:** Backup no mesmo volume sem cifra; `.env` no pacote; restore não testado; RTO e RPO sem evidência.
- **DOS de origem:** `DOS-013`
- **Arquivos/componentes afetados:** `scripts/backup-full.sh`, `scripts/restore-full.sh`, `storage/backups`, `storage/app`, `docs/deploy/README.md`, Portainer.

### RGN-015 — Impersonação desabilitada em produção e auditoria de acesso

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** A impersonação é desabilitada em produção; se houver necessidade real, é restrita a grupo mínimo, com auditoria de início e fim, motivo, expiração e alvos não-Administrador; a leitura da auditoria é restrita a Administrador e Secretaria, com registro do próprio acesso.
- **Gatilhos e pré-condições:** Uso de `/loginas` e `/undologinas`, acesso à trilha de auditoria e configuração de produção.
- **Comportamento obrigatório:** Desabilitar em produção; quando excepcionalmente habilitada, registrar início, fim, motivo, expiração e alvo; registrar o acesso à auditoria.
- **Vedações:** `loginAs` silencioso; impersonação de Administrador por padrão; auditoria sem tela de leitura controlada; ator não identificado.
- **DOS de origem:** `DOS-014`
- **Arquivos/componentes afetados:** `config/senhaunica.php`, rotas `/loginas` e `/undologinas`, `AuditLogger`, `AuditLog`, `AuthServiceProvider`.

### RGN-016 — União de vínculos e Administrador pelo ambiente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Os papéis de Aluno e Docente resultam da união de todos os vínculos ativos; o papel Administrador deriva exclusivamente do ambiente e a interface opera em modo leitura, indicando que alteração fora do ambiente será revertida; `codpes` é string única com referência lógica.
- **Gatilhos e pré-condições:** Sincronização de vínculos, edição de usuário, concessão de papel e consultas de identidade.
- **Comportamento obrigatório:** Unir vínculos ativos; exibir a fonte do Administrador; normalizar `codpes`; auditar alterações de papel.
- **Vedações:** Aplicar apenas o vínculo mais recente; permitir concessão de Administrador pela UI como fonte efetiva; manter `codpes` com tipos divergentes.
- **DOS de origem:** `DOS-015`
- **Arquivos/componentes afetados:** `User`, `UserController`, `VinculoData`, migration `2026_11_29_000011`.

### RGN-017 — Inscrição por disciplina, duplicidade e liberação após recusa

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** A inscrição oficial é lógica por disciplina, sem linhas duplicadas; a eleição escolhe a turma; a exclusão da inscrição ou a liberação do limite após `Recusado` é permitida, preservando o histórico da seleção; duplicidade é tratada sem erro de servidor.
- **Gatilhos e pré-condições:** Inscrição, edição, exclusão, reinscrição e recusa de seleção.
- **Comportamento obrigatório:** Manter uma inscrição lógica por disciplina; escolher turma na eleição; liberar o limite após recusa; preservar o histórico da seleção; tratar duplicidade de forma controlada.
- **Vedações:** Criar uma linha por turma e operar sobre o conjunto; manter inscrição presa consumindo limite após recusa; responder erro 500 em reinscrição.
- **DOS de origem:** `DOS-026`
- **Arquivos/componentes afetados:** `EnrollmentController`, `EnrollmentEligibility`, `EnrollmentPolicy`, `Enrollment`.

### RGN-018 — Modelo de e-mail único por finalidade e frequência

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Existe um único modelo de e-mail ativo por finalidade e frequência, garantido no banco; o disparo manual revalida o status; o link de teste não produz efeito real; `sending_frequency` e `mail_class` são validados contra enum ou catálogo.
- **Gatilhos e pré-condições:** Criação, ativação, edição, teste e disparo manual ou agendado de modelo de e-mail.
- **Comportamento obrigatório:** Garantir unicidade no banco; revalidar status antes do disparo; usar link de teste sem efeito; validar frequência e classe na requisição.
- **Vedações:** Múltiplos modelos ativos para a mesma finalidade e frequência; disparo sem revalidação; link de teste permanente com efeito real; configuração inválida aceita sem falha.
- **DOS de origem:** `DOS-027`
- **Arquivos/componentes afetados:** `MailTemplateController`, `ScheduledTasks`, `EmailController`, `StoreMailTemplateRequest`, `MailTemplate`.

### RGN-019 — Escopo, versionamento e retenção de documentos oficiais

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O relatório oficial cobre os quatro departamentos e uma linha "Outros/Interdepartamental"; a invalidação do cache do PDF inclui inscrição e solicitação ou o PDF é declarado fotografia datada; o histórico escolar mantém múltiplas versões com versão vigente explícita e retenção definida, alinhada à `RGN-013`.
- **Gatilhos e pré-condições:** Geração de relatório, alteração de inscrição ou solicitação, envio de histórico escolar e consulta de documento oficial.
- **Comportamento obrigatório:** Agrupar turmas fora dos quatro departamentos em "Outros"; invalidar o cache por evento ou datar o PDF; marcar versão vigente do histórico; aplicar retenção definida.
- **Vedações:** Omitir turmas reais sem nota; servir PDF desatualizado como atual; descartar versões sem política; manter múltiplas versões sem vigência inequívoca.
- **DOS de origem:** `DOS-028`
- **Arquivos/componentes afetados:** `ReportService`, `ReportPdfCache`, `ReportCacheObserver`, `SchoolRecordController`, `SchoolRecord`, `storage/app`, views LaTeX.

### RGN-020 — Licença interna e vedação de distribuição como MIT

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** O sistema é de uso interno e proprietário; a declaração `license: MIT` deve ser removida; o sistema não pode ser distribuído como MIT; o parecer jurídico é registrado em `PND-014`.
- **Gatilhos e pré-condições:** Publicação, distribuição, abertura de código ou revisão de metadados de licença.
- **Comportamento obrigatório:** Remover a declaração MIT; registrar a decisão de licença interna; bloquear distribuição até parecer jurídico.
- **Vedações:** Manter declaração MIT incompatível com dependências GPL; publicar ou distribuir sem parecer; criar `LICENSE` permissivo sem decisão jurídica.
- **DOS de origem:** `DOS-029`
- **Arquivos/componentes afetados:** `composer.json`, `composer.lock`, ausência de `LICENSE`/`COPYING`, `README.md`.

### RGN-021 — Paridade de validação e permissões entre interface e servidor

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** Todo formulário deve declarar `required`, `min`, `max`, `pattern` e `accept` coerentes com os Form Requests; o limite de `observacoes` deve corresponder ao limite real do backend; erros de `roles` são associados ao grupo; a ação "Cadastrar" só é exibida com a permissão correspondente; todos os erros são apresentados por campo; `preferencia_horario` é restrita ao domínio no servidor.
- **Gatilhos e pré-condições:** Renderização e submissão de formulários de períodos, turmas, requisições, inscrições, autoavaliações, avaliações docentes, modelos de e-mail, usuários e históricos.
- **Comportamento obrigatório:** Espelhar restrições da interface e do servidor; associar erros aos grupos; condicionar a ação à permissão; validar domínio no servidor.
- **Vedações:** Validação apenas no cliente; ação visível que resulta em 403; truncamento silencioso de informação; apresentar apenas o primeiro erro.
- **DOS de origem:** `DOS-025`
- **Arquivos/componentes afetados:** views e Form Requests de `schoolterms`, `schoolclasses`, `requisitions`, `enrollments`, `selfevaluations`, `instructorevaluations`, `mailtemplates`, `users`, `schoolrecords`, `resources/views/parent.blade.php`.

### RGN-022 — Semântica HTML, acessibilidade e formatação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Enunciado normativo:** As views devem corrigir `label for` sem `id`, rotular checkboxes de disparo em massa, usar `table` com `caption`, `scope` e cabeçalhos preenchidos, manter hierarquia de títulos, localizar DataTables para `pt-BR`, formatar `created_at` como `d/m/Y`, corrigir HTML inválido, fazer o skip link transferir foco, remover `outline:none` de `#main-content`, incluir checkbox, radio, number e time na guarda de saída e validar a turma no formulário de inscrição.
- **Gatilhos e pré-condições:** Renderização de qualquer view Blade, execução do teste estático de acessibilidade e submissão do formulário de inscrição.
- **Comportamento obrigatório:** Aplicar as correções de semântica e formatação; manter o teste estático como gate; validar a turma antes da inscrição.
- **Vedações:** HTML inválido; controles sem rótulo; skip link sem transferência de foco; formulário que produz erro 500 por turma inválida.
- **DOS de origem:** `DOS-030`
- **Arquivos/componentes afetados:** views Blade, `public/js/app-legacy.js`, `public/css/app.css`, `AccessibilityStaticTest`, `EnrollmentController@create`.

## 3. Diretrizes Técnicas e Arquiteturais Invariantes (`DTC-001` a `DTC-017`)

### DTC-001 — Replicado via adaptador com timeout e semântica tipificada

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Remover o uso do pacote `uspdev/replicado` dos caminhos de runtime e centralizar o acesso em adaptador PDO com timeout, retorno tipificado e distinção entre `unavailable` e `vazio`; falhar fechado em escrita e usar cache ou snapshot somente em leitura; resetar o PDO em falha e adotar circuit breaker; congelar novos acessos nos models e migrar `Student` e `SchoolClass` para repositório ou DTO.
- **Justificativa:** O pacote executa `die()` não capturável, converte falha em lista vazia, reutiliza conexão morta e permite escrita em branco a partir de dado indisponível.
- **Vedações:** Usar o pacote em caminho de runtime; `try/catch` que não captura `die()`; atualizar registro com resposta vazia; manter SQL do Replicado em models.
- **DOS de origem:** `DOS-004`
- **Arquivos/componentes afetados:** `ReplicadoService`, `MainController`, `Student`, `Instructor`, `SchoolClass`, `ProcessGetSchoolClassesFromReplicado`.

### DTC-002 — Geração assíncrona de documentos e cache versionado

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Gerar relatório e atestado em job assíncrono com estado "gerando" e download ou notificação; pré-gerar PDFs no fechamento como caminho rápido; impedir lock de geração acima do timeout do PHP-FPM; versionar a chave de cache por evento e por hash de template, script e configuração; manifestar e validar a saída do processo Python e LaTeX.
- **Justificativa:** O lock de 120 s excede o timeout de 60 s do FPM, o cache observa apenas `updated_at` de quatro entidades e a geração síncrona compromete a janela de fechamento.
- **Vedações:** Executar geração pesada dentro do request; manter lock superior ao timeout do processo; cachear por `updated_at` isolado; aceitar saída de processo sem validação.
- **DOS de origem:** `DOS-005`
- **Arquivos/componentes afetados:** `ReportController`, `ReportGraphService`, `ReportPdfCache`, `ReportPdfRenderer`, `resources/python/create_graphs.py`, `config/laratex.php`, `docker/php/www.conf`.

### DTC-003 — Estado compartilhado, timeouts e isolamento de I/O

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Migrar sessão, cache e locks para Redis e arquivos para S3 ou NFS quando houver intenção de duas ou mais réplicas; definir timeouts explícitos de banco, bulkhead por rota e readiness com banco e fila; executar I/O externo antes da transação e abrir transação apenas para escritas; cachear o Replicado com TTL e negative caching.
- **Justificativa:** Estado em arquivo impede escala horizontal, `onOneServer()` e locks dependem de cache local e o I/O externo dentro de transação amplia tempo de lock e deadlock.
- **Vedações:** Depender de sessão, cache ou lock em arquivo com múltiplas réplicas; abrir transação ao redor de chamada externa; operar sem timeout de banco ou bulkhead.
- **DOS de origem:** `DOS-006`
- **Arquivos/componentes afetados:** `config/session.php`, `config/cache.php`, `config/filesystems.php`, `config/database.php`, `docker-compose.yml`, `SchoolClassController`, `RequisitionManagementService`, `SelectionController`.

### DTC-004 — Saneamento e integridade física do schema

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Sanear órfãos e duplicatas antes da migration, com quarentena em tabela de rejeitados e backfill idempotente; fixar o vocabulário canônico de status com `CHECK` compatível com o legado e default; impor `UNIQUE` e `FOREIGN KEY RESTRICT` nos pivôs; tipar as bolsas; tratar datas de período como `DATE` com fuso explícito.
- **Justificativa:** A migration de integridade aborta no dump atual, a deduplicação de `codpes` não é restaurável, os pivôs não têm constraint e `selections.sitatl` e `school_terms.status` não têm domínio.
- **Vedações:** Aplicar constraint sem saneamento; deduplicação não reversível; manter pivô sem `UNIQUE` ou `FOREIGN KEY`; denormalização divergente da turma.
- **DOS de origem:** `DOS-007`
- **Arquivos/componentes afetados:** migrations `2026_11_29_000002`, `000003`, `000005`, `000007`, `000011`, `000013`; `selections`; `school_terms`; `model_has_scholarships`; pivôs; `SelectionStatus`; `SchoolTermStatus`.

### DTC-005 — Outbox transacional, filas segregadas e workers

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Adotar outbox transacional com worker dedicado que lê `mail_outbox` e envia com chave de idempotência; separar filas `mail`, `import` e `reports` com pelo menos dois workers de e-mail e um de importação; processar lotes em chunks com teto e progresso; versionar o payload assíncrono em DTO; reduzir a importação a lotes idempotentes por turma e aumentar a drenagem no deploy.
- **Justificativa:** A outbox atual não é transacional com o push da fila, um único worker atende todas as filas com timeout de 3600 s e a importação monopoliza o processamento.
- **Vedações:** Persistir outbox e enfileirar fora de atomicidade; usar worker único sem isolamento; enviar payload sem versão; job longo com `grace` incompatível.
- **DOS de origem:** `DOS-016`
- **Arquivos/componentes afetados:** `MailOutboxService`, `EmailController`, `SelectionConfirmationService`, `ScheduledTasks`, `ProcessGetSchoolClassesFromReplicado`, `MarkMailOutboxFailed`, `entrypoint.sh`, `config/queue.php`.

### DTC-006 — Paginação server-side, streaming e limites de lote

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Adotar paginação server-side obrigatória e busca no servidor em todas as listas operacionais; usar `chunkById` ou cursor nos disparos e reenvios; definir teto explícito de destinatários e de exportação; substituir polling de 1 s por backoff progressivo com parada ao concluir; definir índice compatível com busca por prefixo.
- **Justificativa:** Controllers carregam coleções completas com N+1, o reenvio da caixa de falhas ocorre em um request e a interface faz polling fixo por cliente.
- **Vedações:** `get()` sem `paginate` em lista operacional; carregar lote sem teto em memória; polling fixo; busca sem índice compatível.
- **DOS de origem:** `DOS-017`
- **Arquivos/componentes afetados:** `FrequencyController`, `EmailController`, `SelectionController`, `InstructorController`, `RequisitionController`, `MailOutboxController`, `page-utils.js`.

### DTC-007 — Correlação, observabilidade e dead-man's switch

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Propagar o `correlation_id` da requisição para todo job e para `mail_outbox`; adotar logs JSON e Golden Signals mínimos de latência, erro e saturação de fila; implementar dead-man's switch externo por tarefa e catch-up idempotente de e-mails; alertar no primeiro minuto perdido.
- **Justificativa:** O job gera ID sintético, não há métricas nem alertas para Replicado, fila, outbox, cron ou disco, e o alerta de scheduler só dispara após 26 h.
- **Vedações:** Correlation ID sintético por job; alerta executado dentro do próprio scheduler; detecção de falha apenas após 26 h; ausência de catch-up.
- **DOS de origem:** `DOS-018`
- **Arquivos/componentes afetados:** `ScheduledTasks`, `AlertCommand`, `CorrelationIdMiddleware`, `AttachCorrelationIdToJob`, `config/sentry.php`, `config/monitoria.php`, `HealthCheckService`.

### DTC-008 — Fail-closed, readiness e cadeia de suprimentos

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Ampliar o `ProductionConfigValidator` para falhar fechado em `SENHAUNICA_DEV`, `SENHAUNICA_DEBUG`, `SENHAUNICA_DISABLE_LOGINAS`, `APP_URL` HTTPS, `FORCE_HTTPS`, `TRUSTED_PROXIES` restrito ao NPM, `MAIL_ENCRYPTION` seguro e TLS de banco; separar liveness (`/up`) de readiness com banco e fila; corrigir o Host do healthcheck; atualizar `laravel/framework` e Symfony para versão igual ou superior a 8.1.12 e manter `composer audit` verde; fixar ações de CI por SHA; separar `.env.example` de produção.
- **Justificativa:** O validador cobre quatro campos, o healthcheck é bloqueado por `TrustHosts`, `/up` não consulta dependências, existem advisories em Symfony e o CI usa tags móveis.
- **Vedações:** Validador parcial; readiness sem banco e fila; healthcheck com Host bloqueado; tag móvel em ação de CI; `.env.example` com defaults de desenvolvimento.
- **DOS de origem:** `DOS-019`
- **Arquivos/componentes afetados:** `ProductionConfigValidator`, `config/senhaunica.php`, `config/mail.php`, `config/database.php`, `docker-compose.yml`, `.env.example`, `scripts/healthcheck.sh`, `TrustHosts`, `composer.lock`, `.github/workflows/ci.yml`.

### DTC-009 — Contrato versionado do relatório externo

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Migrar o relatório externo para Bearer obrigatório em produção, com dupla credencial e `Sunset` durante a janela; token com pelo menos 32 bytes aleatórios e rotação documentada; adotar OpenAPI ou JSON Schema e envelope único de erro; versionar a rota; medir uso por credencial antes de desligar o token em query; validar `Content-Type` e schema do webhook CSP e tratar corpo inválido de forma observável.
- **Justificativa:** O token em query vaza por URL, log e referrer; não há spec nem versionamento; os JSONs internos têm formatos concorrentes e o webhook descarta corpo inválido em silêncio.
- **Vedações:** Token em query como padrão de produção; contrato sem versão; formatos concorrentes de sucesso e erro; webhook silencioso.
- **DOS de origem:** `DOS-020`
- **Arquivos/componentes afetados:** `ReportController@external`, `config/monitoria.php`, `routes/web.php`, `docker-compose.yml`, `docs/TECHNICAL_DOCUMENTATION.md`, `CspReportController`.

### DTC-010 — IaC, artefato imutável e governança de release

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** O CI constrói e publica imagem imutável `sha-<commit>` em registry; o Portainer consome a tag imutável; adotar IaC mínimo para host, rede, NPM, DNS e banco; o pipeline tem aprovação, trava de concorrência e rollback oficial; completar a allowlist do Compose e o `.env.example` a partir de contrato único.
- **Justificativa:** O deploy é manual sem aprovação, concorrência, rollback ou proveniência; as imagens usam `${IMAGE_TAG:-local}` e variáveis documentadas não chegam ao container.
- **Vedações:** Deploy manual sem registro; tag móvel; variável documentada ausente da allowlist; release sem rollback.
- **DOS de origem:** `DOS-021`
- **Arquivos/componentes afetados:** `.github/workflows/ci.yml`, `Makefile`, `docker-compose.yml`, `.env.example`, `Dockerfile`, `docker/nginx`, Portainer, NPM.

### DTC-011 — Limites de recursos, lifecycle e FinOps

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Definir `limits` e `reservations` de CPU e RAM; reduzir `pm.max_children` conforme métrica real; podar por idade `queue_monitor`, `mail_outbox` e `failed_jobs`; aplicar lifecycle a PDFs, gráficos e `replicado.log`; adotar labels e tags de custo, sampling e quota de observabilidade e agenda ou scale-to-zero para ambientes não produtivos.
- **Justificativa:** Nenhum serviço declara limites, as tabelas de fila e monitoramento crescem sem poda, os PDFs e logs não têm lifecycle e ambientes não produtivos permanecem sempre ligados.
- **Vedações:** Serviço sem limite de recursos; crescimento sem poda; logs e PDFs sem lifecycle; ausência de atribuição de custo.
- **DOS de origem:** `DOS-022`
- **Arquivos/componentes afetados:** `docker-compose.yml`, `docker/nginx`, `docker/php/www.conf`, `storage/app`, `storage/logs`, `queue_monitor`, `mail_outbox`, `failed_jobs`.

### DTC-012 — Fronteiras de módulo, ownership e autorização central

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Organizar o monólito em módulos por contexto com dono único de escrita por tabela; mover sincronizações de papel para serviços explícitos; centralizar autorização em policy e middleware com escopos aplicados; definir PHP ou DTO como via oficial do relatório e Python apenas como renderizador; injetar tempo, banco e Replicado nos fluxos críticos; eleger um único serviço de importação com job transacional; bloquear cadastro de turma existente e oferecer edição.
- **Justificativa:** Regras centrais estão em controllers, models e views; há três caminhos de importação e de relatório; a autorização é pulverizada e o cadastro de turma existente é aceito sem atualização efetiva.
- **Vedações:** Mais de um dono de escrita por tabela; múltiplos caminhos de importação ou relatório; autorização em Blade; mensagem de sucesso sem alteração efetiva.
- **DOS de origem:** `DOS-023`
- **Arquivos/componentes afetados:** controllers de seleção, inscrição, turma e período; models; observers e listeners; `ReportService`; `ProcessGetSchoolClassesFromReplicado`; `SyncClassInstructorsCommand`; `config/monitoria.php`.

### DTC-013 — Paridade de testes, concorrência e gates

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Executar contrato real do Replicado em job noturno com ASE; executar subconjunto P0 com fila `database` e worker no PR; tornar o limite de inscrições atômico com lock ou constraint e teste concorrente; gravar auditoria de dispensa na mesma transação; adotar reset ou transação por teste no E2E; validar coleta JUnit e proibir `skip` e `xfail` em P0; reduzir o baseline PHPStan por módulo com caminhos relativos e ratchet; exigir unitários P0 para status machine, calendário, elegibilidade, escopo e deleção; adotar Pint e ESLint como gates; planejar migração de Bootstrap 5 e DataTables 3 e banco de teste suportado; fixar dependência VCS por tag ou revisão periódica e adicionar lock com hashes e `pip-audit`.
- **Justificativa:** O Replicado nunca é exercitado, a fila é `sync`, o limite de inscrições é checagem e escrita sem lock, o E2E compartilha banco mutável e o baseline PHPStan não é portável.
- **Vedações:** Suíte verde sem paridade com produção; fila `sync` como prova de assincronia; teste concorrente ausente; gate que valida nome e não execução; baseline com caminhos absolutos.
- **DOS de origem:** `DOS-024`
- **Arquivos/componentes afetados:** `phpunit.xml`, `docker-compose.test.yml`, `docker-compose.e2e.yml`, `tests/`, `e2e/`, `phpstan.neon`, `package.json`, `requirements.txt`, `AccessibilityStaticTest`, matriz E2E.

### DTC-014 — Saneamento documental e remoção de configuração zumbi

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Corrigir rota de atestado, `LATEX_PATH`/`LARATEX_PATH`, afirmação sobre Form Requests, `selection_hash`, regra de frequência, contagens de migrations e testes, variáveis de deploy, retenção de logs, `APP_TIMEZONE`, knobs do Sentry, `REPLICADO_PORT`, `IS_SUPERVISOR_CONFIG`, CORS e Sanctum sem rotas e stubs ou configurações mortas; alinhar `README.md`, documentação técnica, deploy, decisões consolidadas e documentação de testes ao código executado; corrigir a declaração de licença e a política de baseline.
- **Justificativa:** As 12 disciplinas registraram contradições entre documentação e código executado, além de configuração e stubs sem efeito.
- **Vedações:** Documentação que descreve comportamento inexistente; configuração zumbi; declaração licencial incorreta; manutenção de stubs mortos.
- **DOS de origem:** `DOS-031`
- **Arquivos/componentes afetados:** `README.md`, `docs/TECHNICAL_DOCUMENTATION.md`, `docs/deploy/README.md`, `docs/CONSOLIDADO_DECISOES.md`, `docs/SCENARIO_TESTS_DOCUMENTATION.md`, `docs/E2E_TESTS_DOCUMENTATION.md`, `config/*`.

### DTC-015 — Higiene de schema, índices e dependências residuais

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Atribuir dono e remover ou manter explicitamente `personal_access_tokens` e `queue_monitor`; consolidar o `UNIQUE(codpes, nompes)` redundante com `UNIQUE(codpes)`; documentar ou validar o contrato de `audit_logs.before/after` e `mail_outbox.payload`; aplicar a retenção aprovada em `RGN-013`; migrar o tema VCS para tag ou revisão periódica; planejar atualizações menores e lock com hashes para Python.
- **Justificativa:** Existem tabelas sem uso, índice redundante, contratos de payload não documentados e dependência VCS sem tag.
- **Vedações:** Tabela zumbi sem dono; índice redundante; contrato de payload não documentado; dependência sem versão fixa.
- **DOS de origem:** `DOS-034`
- **Arquivos/componentes afetados:** `personal_access_tokens`, `queue_monitor`, índices de `users`, `audit_logs`, `mail_outbox`, `composer.json`, `requirements.txt`.

### DTC-016 — Correções pontuais de segurança de payload e mensagens

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Restringir `allowed_classes` na desserialização de `mail_outbox` ou usar payload estruturado; restringir o destinatário do teste de modelo, com rate limit e auditoria; produzir `LOG_LEVEL=warning` em produção e sanitizar mensagens e URLs; sanitizar a exibição de erro técnico na Caixa de Saída e restringir o detalhe.
- **Justificativa:** A desserialização irrestrita permite execução de classes, o teste de modelo aceita destinatário arbitrário e mensagens técnicas podem expor dados sensíveis.
- **Vedações:** Desserialização irrestrita; teste para destinatário arbitrário; `LOG_LEVEL=debug` em produção; erro técnico exposto ao usuário comum.
- **DOS de origem:** `DOS-032`
- **Arquivos/componentes afetados:** `MailOutboxService`, `TestMailTemplateRequest`, `MailTemplateController`, `CspReportController`, `TechnicalAlertService`, `mailoutbox/index.blade.php`.

### DTC-017 — Integridade da suíte de testes

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Diretriz:** Substituir a asserção tautológica de `assertSame` por verificação do `uniqueId` real; remover ou implementar os `destroy` vazios e ajustar testes que aceitam 200 sem efeito; substituir testes de existência ou fumaça por asserções de regressão; tornar relógio e aleatoriedade determinísticos; corrigir a regex Unicode do inventário de testes.
- **Justificativa:** A suíte contém asserções que comparam a mesma expressão, `destroy` sem efeito e testes de fumaça que não provam regressão.
- **Vedações:** Asserção tautológica; `destroy` vazio; teste que aceita 200 sem efeito; dependência de relógio ou aleatoriedade não determinística.
- **DOS de origem:** `DOS-033`
- **Arquivos/componentes afetados:** `JobScenarioTest.php`, `StudentSchoolRecordScenarioTest.php`, `SelfEvaluationScenarioTest.php`, `AccessibilityStaticTest.php`, inventário de testes.

## 4. Casos de Teste Normativos Obrigatórios (`CTN-001` a `CTN-039`)

### CTN-001 — Fechamento inclusivo do último dia

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-001`, `INV-002`
- **Dado:** Período com fim em 2026-12-20 e seleções `Ativo`.
- **Quando:** O scheduler executa às 23:59:00 de 2026-12-20.
- **Então:** O período permanece aberto e as seleções permanecem `Ativo`.

### CTN-002 — Conclusão após 23:59:59

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-001`, `RGN-002`
- **Dado:** Período com fim em 2026-12-20 e seleções `Ativo`.
- **Quando:** O scheduler executa às 00:00:00 de 2026-12-21.
- **Então:** O período fica `Encerrado` e todas as seleções `Ativo` passam a `Concluído` na mesma transação.

### CTN-003 — Encerramento manual executa cascata

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-002`
- **Dado:** Período em andamento com seleções `Ativo` e pendências.
- **Quando:** A Secretaria executa o encerramento manual.
- **Então:** Não resta seleção `Ativo`, as pendências seguem o fluxo de decadência com aviso e o efeito é registrado.

### CTN-004 — Eleição fora do período é bloqueada

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-003`, `INV-001`
- **Dado:** Período `Encerrado` e turma pertencente a esse período.
- **Quando:** Um Membro de Comissão tenta eleger monitor.
- **Então:** A eleição é recusada com indicação do período.

### CTN-005 — Exceção auditada da Secretaria

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-003`, `INV-004`
- **Dado:** Período `Encerrado` e solicitação de exceção.
- **Quando:** A Secretaria aplica a exceção com motivo.
- **Então:** A eleição é permitida e a trilha registra ator, motivo, período e resultado.

### CTN-006 — Reposição reaproveita frequências

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-004`
- **Dado:** Monitor desligado com meses de frequência registrados.
- **Quando:** A reeleição é confirmada.
- **Então:** As frequências existentes são vinculadas ao novo registro, sem colisão de unicidade e sem meses duplicados.

### CTN-007 — Link de frequência identifica o docente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-005`, `INV-004`
- **Dado:** Link assinado de registro de frequência.
- **Quando:** O docente abre o link e registra presença.
- **Então:** O registro contém a identificação do docente e a alteração entra no histórico.

### CTN-008 — Operação integral por teclado

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-006`
- **Dado:** Tela administrativa com ações, filtros e modal.
- **Quando:** O usuário navega apenas por teclado.
- **Então:** Todas as ações são alcançáveis, com nome acessível e foco visível, e o modal controla e devolve o foco.

### CTN-009 — Erro por campo e confirmação de ação irreversível

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-007`
- **Dado:** Formulário com dois campos inválidos e uma ação irreversível disponível.
- **Quando:** O usuário submete o formulário.
- **Então:** Os dois erros são associados aos campos com `aria-invalid` e `aria-describedby`, e a ação irreversível exige confirmação.

### CTN-010 — Congelamento de autoria

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-008`, `INV-008`
- **Dado:** Avaliação registrada por um docente e solicitação posteriormente transferida.
- **Quando:** A transferência é concluída.
- **Então:** A avaliação e o atestado histórico mantêm o `instructor_id` e o snapshot originais.

### CTN-011 — Status real do atestado

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-009`
- **Dado:** Pedido de atestado com falha assíncrona de envio.
- **Quando:** O pedido é processado pela outbox.
- **Então:** O status reflete a falha real, não `enviado`, e um novo pedido só é permitido após `erro` ou cancelamento.

### CTN-012 — Contagem de monitores eleitos

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-010`, `INV-002`
- **Dado:** Seleções nos estados `Ativo`, `Concluído`, `Aguardando Confirmação`, `Recusado` e `Desligado`.
- **Quando:** O relatório oficial é gerado.
- **Então:** O total de eleitos soma apenas `Ativo` e `Concluído`, com pendentes e recusados em colunas separadas.

### CTN-013 — Solicitação de referência em turma multi-docente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-011`
- **Dado:** Turma com duas requisições de prioridades distintas.
- **Quando:** A seleção e o relatório resolvem a solicitação de referência.
- **Então:** É usada a de maior prioridade, com registro de ciência, e a agregação por turma é consistente.

### CTN-014 — Excesso de cota com justificativa

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-011`
- **Dado:** Turma com número solicitado igual a 2 e tentativa de eleger o terceiro monitor.
- **Quando:** A eleição é submetida.
- **Então:** O sistema alerta e exige justificativa antes de concluir.

### CTN-015 — Escopo departamental negativo

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-012`, `INV-003`
- **Dado:** Membro de Comissão do departamento X.
- **Quando:** Ele consulta inscrições, requisições e avaliações do departamento Y.
- **Então:** O acesso é negado ou retorna vazio conforme a policy, com registro auditável.

### CTN-016 — Mascaramento de dados sensíveis

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-012`
- **Dado:** Inscrição com texto livre e bolsa socioeconômica.
- **Quando:** Um Membro não envolvido abre a listagem.
- **Então:** Os campos sensíveis são mascarados.

### CTN-017 — Expurgo e anonimização com preservação de agregados

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-013`, `INV-009`
- **Dado:** Registro com PII acima do prazo de retenção.
- **Quando:** O job de expurgo é executado.
- **Então:** A PII é eliminada ou anonimizada de forma irreversível e os agregados institucionais permanecem.

### CTN-018 — Canal de atendimento ao titular

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-013`, `INV-009`
- **Dado:** Titular autenticado solicitando exportação de seus dados.
- **Quando:** Ele acessa a área de dados pessoais.
- **Então:** A exportação é disponibilizada e a solicitação fica registrada.

### CTN-019 — Integridade do backup e ausência de segredo no pacote

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-014`
- **Dado:** Execução diária de backup.
- **Quando:** O pacote é gerado e enviado offsite.
- **Então:** O artefato está cifrado, o manifest é assinado ou tem HMAC e o pacote não contém `.env`.

### CTN-020 — Restore comprovado dentro do RTO

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-014`
- **Dado:** Backup offsite válido e ambiente isolado.
- **Quando:** O restore trimestral é executado.
- **Então:** O banco e o storage são restaurados dentro do RTO declarado, com integridade validada e evidência registrada.

### CTN-021 — Impersonação bloqueada em produção

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-015`, `INV-004`
- **Dado:** Ambiente de produção com configuração padrão.
- **Quando:** A rota `/loginas` é acionada.
- **Então:** A impersonação é recusada.

### CTN-022 — Impersonação excepcional auditada

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-015`, `INV-004`
- **Dado:** Grupo mínimo autorizado com motivo e expiração.
- **Quando:** A impersonação é iniciada e encerrada.
- **Então:** A trilha registra início, fim, ator, alvo, motivo e expiração.

### CTN-023 — União de vínculos e Administrador pelo ambiente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-016`, `INV-010`
- **Dado:** Usuário com dois vínculos ativos e papel Administrador ausente do ambiente.
- **Quando:** Os vínculos são sincronizados.
- **Então:** Os papéis de Aluno e Docente são a união dos vínculos e o papel Administrador é revogado ou indicado como revertido.

### CTN-024 — Liberação após recusa e ausência de erro 500

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-017`
- **Dado:** Inscrição com seleção `Recusado`.
- **Quando:** O aluno exclui a inscrição ou solicita nova inscrição.
- **Então:** O limite é liberado, o histórico da seleção é preservado e não ocorre erro 500.

### CTN-025 — Unicidade de modelo de e-mail

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-018`
- **Dado:** Modelo ativo para determinada finalidade e frequência.
- **Quando:** Outro modelo da mesma finalidade e frequência é ativado.
- **Então:** A ativação é recusada.

### CTN-026 — Revalidação de status no disparo manual

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-018`
- **Dado:** Modelo inativo e pedido de disparo manual.
- **Quando:** O disparo é submetido.
- **Então:** O envio é recusado e o link de teste não produz efeito real.

### CTN-027 — Cobertura de "Outros" no relatório

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-019`, `INV-008`
- **Dado:** Turma de departamento fora dos quatro departamentos oficiais.
- **Quando:** O relatório é gerado.
- **Então:** A turma é contabilizada na linha "Outros/Interdepartamental", com nota explícita.

### CTN-028 — Invalidação do PDF por inscrição ou solicitação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-019`, `INV-008`
- **Dado:** PDF em cache e nova inscrição ou solicitação na turma.
- **Quando:** O relatório é solicitado novamente.
- **Então:** O cache é invalidado ou o PDF é declarado fotografia datada.

### CTN-029 — Versão vigente do histórico escolar

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-019`, `INV-008`
- **Dado:** Dois envios de histórico escolar para o mesmo aluno e período.
- **Quando:** A elegibilidade é consultada.
- **Então:** A versão vigente é inequívoca e as versões anteriores permanecem preservadas conforme a retenção.

### CTN-030 — Declaração de licença interna

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-020`
- **Dado:** `composer.json` após a correção.
- **Quando:** Os metadados de licença são inspecionados.
- **Então:** Não existe declaração `MIT` e a licença interna está registrada com referência a `PND-014`.

### CTN-031 — Paridade de limite de observações

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-021`
- **Dado:** Formulário de inscrição com `observacoes` acima do limite real.
- **Quando:** O conteúdo é submetido.
- **Então:** A interface e o servidor aplicam o mesmo limite, sem truncamento silencioso.

### CTN-032 — Permissão de menu e erro por campo

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-021`
- **Dado:** Usuário sem a permissão `criar periodo letivo` e formulário com múltiplos erros.
- **Quando:** A tela é exibida e o formulário é submetido.
- **Então:** A ação "Cadastrar" não é exibida e todos os erros são apresentados por campo.

### CTN-033 — Semântica HTML e skip link

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `RGN-022`
- **Dado:** Conjunto de views submetido ao teste estático de acessibilidade.
- **Quando:** O teste é executado.
- **Então:** Não há `label` sem `id`, tabelas têm `caption` e `scope`, o HTML é válido e o skip link transfere o foco.

### CTN-034 — Replicado indisponível não vira vazio

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-001`, `INV-011`
- **Dado:** Replicado indisponível durante consulta e importação.
- **Quando:** O adaptador executa a operação.
- **Então:** O retorno é `unavailable`, a escrita falha fechado, nenhum aluno ou turma em branco é criado e a importação não conclui como sucesso.

### CTN-035 — Geração assíncrona e cache versionado

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-002`, `INV-008`
- **Dado:** Solicitação de relatório com template ou configuração alterados.
- **Quando:** O relatório é solicitado.
- **Então:** A requisição retorna estado "gerando", o job gera o PDF e a chave de cache muda com o hash de template, script e configuração.

### CTN-036 — Estado compartilhado e I/O fora da transação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-003`
- **Dado:** Implantação com duas réplicas e chamada ao Replicado em fluxo de escrita.
- **Quando:** A operação é executada.
- **Então:** Sessão, cache e locks usam armazenamento compartilhado e a chamada externa ocorre antes da transação de escrita.

### CTN-037 — Saneamento antes da constraint

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-004`, `INV-005`
- **Dado:** Dump com órfãos e duplicatas.
- **Quando:** A migration de integridade é executada.
- **Então:** Os registros inválidos são quarentenados, o backfill é idempotente e a migration aplica `CHECK`, `UNIQUE` e `FOREIGN KEY` sem abortar.

### CTN-038 — Outbox atômica e idempotente

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-005`, `INV-006`
- **Dado:** Falha entre a gravação da regra de negócio e o enfileiramento.
- **Quando:** A transação é revertida e reprocessada.
- **Então:** Não resta linha `queued` órfã e a chave de idempotência impede envio duplicado.

### CTN-039 — Paginação, streaming e correlação

- **Vigência:** Ativa (Criada no Ciclo 01)
- **Vinculação:** `DTC-006`, `DTC-007`
- **Dado:** Lista operacional grande e requisição que dispara job e e-mail.
- **Quando:** A lista é consultada e o fluxo é executado.
- **Então:** A lista é paginada no servidor, o disparo usa chunks com teto e o mesmo `correlation_id` aparece no job e em `mail_outbox`.

## 5. Riscos Residuais Ativos (`RRS-001` a `RRS-011`)

### RRS-001 — Exceção auditada de eleição fora do período

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A exceção da Secretaria pode ser usada para recomposição retroativa indevida.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-001` manteve a exceção auditada para preservar correção operacional legítima.
- **Mitigação remanescente:** Registro de ator, motivo, período e resultado; auditoria da exceção; revisão periódica.
- **DOS de origem:** `DOS-001`

### RRS-002 — Reemissão de atestado gera múltiplos documentos oficiais

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** Reemissões controladas podem produzir documentos com aparência equivalente e gerar disputa sobre qual é o vigente.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-008` priorizou a correção legítima e o histórico em vez de impedir reemissão.
- **Mitigação remanescente:** `UNIQUE(protocol)`, marca de reemissão, estado real vinculado à outbox e auditoria.
- **DOS de origem:** `DOS-008`

### RRS-003 — Cota informativa pode ser excedida

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A meta informativa permite eleição acima do número solicitado, com justificativa que pode se tornar formalidade.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-010` preservou a discricionariedade da Comissão com trilha.
- **Mitigação remanescente:** Alerta, justificativa obrigatória, registro de ciência e revisão da solicitação de referência.
- **DOS de origem:** `DOS-010`

### RRS-004 — Restrição departamental gera pedidos informais de acesso

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A aplicação do escopo departamental pode levar a pedidos de acesso interdepartamental fora da trilha.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-011` priorizou o fechamento de BOLA/BFLA e a conformidade com o aviso de privacidade.
- **Mitigação remanescente:** Permissão explícita, registro de acesso e comunicação institucional.
- **DOS de origem:** `DOS-011`

### RRS-005 — Expurgo pode remover prova de exercício

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** O expurgo por idade ou a anonimização pode eliminar evidência útil de exercício ou de decisão.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-012` priorizou o ciclo de vida e o direito do titular, preservando agregados.
- **Mitigação remanescente:** Prazos legais por entidade, preservação de agregados, arquivamento com evento e parecer jurídico.
- **DOS de origem:** `DOS-012`

### RRS-006 — Perda da chave de backup inviabiliza restauração

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A cifra com chave gerenciada fora do host cria dependência crítica; a perda da chave equivale à perda do backup.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-013` escolheu o caminho auditável de cifra e offsite.
- **Mitigação remanescente:** Gestão de chave documentada, restore trimestral e registro de integridade.
- **DOS de origem:** `DOS-013`

### RRS-007 — Desabilitar impersonação pode induzir compartilhamento de credenciais

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A restrição pode levar a práticas de empréstimo de credenciais, piores que a impersonação auditada.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-014` priorizou o menor privilégio e o não repúdio, admitindo `[B]` apenas com necessidade real.
- **Mitigação remanescente:** Grupo mínimo, auditoria de início e fim, motivo, expiração e alvos restritos.
- **DOS de origem:** `DOS-014`

### RRS-008 — Linha "Outros" pode agregar casos mal cadastrados

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** O agrupamento "Outros/Interdepartamental" pode esconder volume relevante ou servir de depósito de cadastros incorretos.
- **Motivo da aceitação:** Decisão de `DOS-028` adotou `DNG-015 C` para manter comparabilidade e resolver a omissão.
- **Mitigação remanescente:** Critério explícito de agrupamento e nota no relatório.
- **DOS de origem:** `DOS-028`

### RRS-009 — Licença interna depende de parecer jurídico pendente

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** A remoção da declaração MIT não substitui o parecer jurídico nem resolve integralmente as obrigações GPL.
- **Motivo da aceitação:** Decisão `[A]` de `DOS-029` optou por uso interno com parecer registrado em `PND-014`.
- **Mitigação remanescente:** Remoção da declaração MIT, bloqueio de distribuição e acompanhamento de `PND-014`.
- **DOS de origem:** `DOS-029`

### RRS-010 — Operação single-server permanece até migração de estado compartilhado

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** Enquanto sessão, cache e locks estiverem em arquivo, a capacidade e a continuidade ficam limitadas ao servidor único.
- **Motivo da aceitação:** A diretriz de `DOS-006` admite explicitamente a alternativa de single-server documentado, com timeouts e bulkhead.
- **Mitigação remanescente:** Timeouts explícitos, bulkhead por rota, readiness com banco e fila e documentação do teto e do plano de continuidade.
- **DOS de origem:** `DOS-006`

### RRS-011 — Indisponibilidade do Replicado mantém dependência externa

- **Vigência:** Ativa (Aceito no Ciclo 01)
- **Risco:** Mesmo com adaptador, cache e falha fechada, a indisponibilidade do Replicado continua afetando leituras e bloqueando escritas dependentes.
- **Motivo da aceitação:** A diretriz de `DOS-004` priorizou semântica explícita e falha fechada em vez de disponibilidade incondicional sobre fonte externa.
- **Mitigação remanescente:** Timeout, distinção entre `unavailable` e `vazio`, cache ou snapshot somente em leitura, negative caching e circuit breaker.
- **DOS de origem:** `DOS-004`
