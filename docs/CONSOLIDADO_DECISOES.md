# Consolidado Oficial de Decisões de Produto, Negócio, Arquitetura e Operação — Sistema de Monitoria (IME/USP)

**Data de consolidação:** 28/11/2026  
**Status:** Aprovado  
**Objetivo deste documento:** Servir como fonte única da verdade (especificação normativa) para:
1. **Fase 1 (Documentação):** Adequar e unificar toda a documentação oficial do projeto (`README.md`, `docs/TECHNICAL_DOCUMENTATION.md`, `docs/SCENARIO_TESTS_DOCUMENTATION.md`, `docs/E2E_TESTS_DOCUMENTATION.md`, `docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md` e `docs/SEGREDOS_ROTACAO.md`).
2. **Fase 2 (Implementação):** Orientar as correções no código-fonte, esquema de banco de dados, suíte de testes e configuração de deploy.

---

## 1. Premissas Operacionais e Institucionais do Projeto

Todas as decisões abaixo respeitam a realidade operacional do **IME/USP**:
1. **Equipe enxuta (1 único desenvolvedor no instituto):** Soluções devem privilegiar simplicidade operacional, automação leve e baixo custo de manutenção, evitando arquiteturas corporativas pesadas ou burocracia desnecessária.
2. **Infraestrutura em servidor único:** O sistema opera em servidor único (Docker/Portainer) com banco de dados gerenciado pela equipe de DevOps/infraestrutura do instituto e variáveis de configuração geridas via `.env`.
3. **Governança institucional USP:** Autenticação exclusiva via **SenhaÚnica USP**, dados acadêmicos integrados ao **Replicado USP**, assinatura de documentos oficiais via **USP ASSINA** e atendimento administrativo centralizado na **Seção de Estágio e Monitoria (`monitoria@ime.usp.br`)**, sem encarregado de dados (DPO) local no instituto.

---

## 2. GRUPO 1 — Decisões de Negócio, Produto, UX, Risco e Arquitetura

### 2.1 Bloco P0 — Decisões Críticas e Estruturais

#### DEC-01 — Propósito do sistema: Gestão Acadêmica de Monitorias vs. Bolsas Financeiras
- **Referências:** `[A-SEL-007, C-14, DAT-022, DEC-DAT-011, Q01, Sec-§19.6]`
- **Decisão escolhida:** **Opção A — Gestor acadêmico de Monitorias (gestão financeira de bolsas fora do escopo).**
- **Especificação normativa:**
  - O sistema gerencia o **ciclo acadêmico e administrativo da monitoria** (oferta de turmas, solicitação docente, inscrição discente, seleção pela Comissão, registro de frequência, avaliações, relatórios e solicitação/emissão de atestados).
  - Em relação a bolsas, o sistema registra apenas: (a) se a monitoria é **bolsista (remunerada)** ou **voluntária**; e (b) a declaração informativa de **outras bolsas externas** (PAE, PEEG, PAPI, Pós do IME, Outras) na inscrição/solicitação.
  - Controle financeiro, valores em reais, cotas orçamentárias, folha de pagamento e fonte pagadora ocorrem fora do sistema (nos processos/sistemas próprios da USP). Toda a documentação oficial (`README.md`, manuais e telas) deve refletir essa definição.

#### DEC-02 — Regra oficial do Atestado de Monitoria e ciclo no USP ASSINA
- **Referências:** `[A-CRT-001, A-CRT-002, P2-05, QA-007, UX-004, DEC-UX-007, DEC-UX-008, DEC-API-005, DEC-API-013, DEC-PERF-006, Q02, Q03, Sec-§19.1]`
- **Decisão escolhida:** **Opção A — Padronização como "Atestado de Monitoria", regras claras de elegibilidade e protocolo de solicitação (assinatura mantida fora, no USP ASSINA).**
- **Especificação normativa:**
  - **Nome único oficial:** Todo o sistema (menus, títulos, mensagens, e-mails e PDF) passa a adotar exclusivamente o termo **"Atestado de Monitoria"**. O botão na visão do aluno passa a se chamar **"Solicitar Atestado"**.
  - **Duas modalidades explícitas de atestado:**
    1. *Atestado de Vínculo em Andamento:* disponível para monitorias com situação **Ativo**, declarando explicitamente no texto do documento que a monitoria está em andamento no semestre.
    2. *Atestado de Conclusão:* disponível apenas para monitorias com situação **Concluído** (após o encerramento do semestre) **e** que possuam registro mínimo de frequência confirmada (bloqueando emissão automática para monitorias com zero presenças registradas). Monitorias em situação *Desligado*, *Recusado* ou *Aguardando Confirmação* não emitem atestado (retornando mensagem clara de motivo caso acessadas).
  - **Protocolo e fluxo com o USP ASSINA:** Quando o aluno solicita o atestado, o sistema registra um **protocolo de solicitação** (quem pediu, data/hora, semestre de referência e confirmação real de entrega do e-mail à Secretaria com o PDF anexado). A conferência final, assinatura no sistema **USP ASSINA** e envio do documento assinado ao aluno permanecem sob gestão da Secretaria fora do sistema.

#### DEC-03 — Ciclo de vida da Seleção: 5 estados oficiais, confirmação do aluno, re-seleção e "Preterir" vs. "Desligar"
- **Referências:** `[A-SEL-001, A-SEL-003, DAT-006, DAT-007, DEC-DAT-002, DEC-DAT-005, DEC-QA-001, DEC-UX-005, DEC-UX-006, Q11, Q12, Sec-§19.4, Plano .kilo/plans]`
- **Decisão escolhida:** **Opção A — Etapa de confirmação do aluno + preservação rigorosa do histórico.**
- **Especificação normativa:**
  - **5 estados oficiais da monitoria:**
    1. **Aguardando Confirmação** *(ou Selecionado)*: aluno escolhido pela Comissão, ainda sem registros de frequência criados. A Secretaria dispara o e-mail de convocação com prazo informativo de 3 dias.
    2. **Recusado**: o aluno entrou no sistema e recusou a vaga. Libera imediatamente a vaga da turma e libera o aluno para ser eleito em outra disciplina.
    3. **Ativo**: o aluno confirmou a vaga no sistema (ou a Secretaria confirmou em nome dele). Nesse momento os meses de frequência do semestre são criados.
    4. **Concluído**: monitoria ativa encerrada normalmente ao final do semestre.
    5. **Desligado**: encerramento antecipado de uma monitoria que já estava *Ativa*, exigindo **motivo obrigatório** e **data de fim de vínculo**, apagando apenas frequências de meses futuros ainda não registradas e preservando frequências passadas e avaliações.
  - **Diferença normativa entre "Preterir" e "Desligar":**
    - **Preterir** (sempre com modal de confirmação na tela) só é permitido enquanto a monitoria está em **Aguardando Confirmação** (antes de o aluno assumir e antes de existir qualquer frequência ou avaliação).
    - Depois que a monitoria entrou em **Ativo**, não existe mais exclusão física ("Preterir"): qualquer saída exige **Desligar**, preservando todo o histórico.
  - **Proibição de re-seleção destrutiva e regra de reeleição:**
    - É **proibido** clicar em "eleger novamente" por cima de uma monitoria ativa apagando o histórico anterior.
    - Um aluno *Recusado* ou *Preterido* pode ser eleito normalmente em outra turma no mesmo semestre. Um aluno *Desligado* que precise assumir outra turma no mesmo semestre recebe um **novo registro de monitoria** separado, mantendo o registro do desligamento anterior intacto no histórico.

#### DEC-04 — Elegibilidade, unicidade, cotas, prioridades e eleição sem inscrição
- **Referências:** `[A-SEL-002, A-SEL-004, A-SEL-005, A-SEL-006, A-SEL-008, A-ENR-001, A-ENR-003, DAT-001, DAT-002, DAT-016, DAT-023, DEC-DAT-001, DEC-DAT-017, DEC-DAT-018, DEC-PERF-016, Q04, Q05, Q06, Q07, Sec-§19.3]`
- **Decisão escolhida:** **Opção A — Unicidade estrita + Autonomia da Comissão + Reposição flexível e auditável.**
- **Especificação normativa:**
  - **Unicidade:** Cada aluno pode ter **no máximo 1 monitoria vigente** no mesmo semestre (considerando os estados *Aguardando Confirmação* e *Ativo*), garantida também no banco de dados. Em turmas com mais de um docente solicitante, a seleção vincula explicitamente a qual solicitação docente pertence aquela vaga.
  - **Janela de seleção:** Não há bloqueio rígido de data final para seleção — a seleção principal ocorre após o fim das inscrições (com aviso visual caso alguém tente selecionar enquanto as inscrições ainda estão abertas), mas permanece disponível ao longo do semestre para reposições e vagas remanescentes.
  - **Quantidade solicitada e prioridade:** `requested_number` (número de monitores pedidos pelo professor), `priority` (*Imprescindível*, *Extremamente necessário*, *Importante*) e alunos recomendados permanecem como **apoio informativo** à decisão discricionária da Comissão (sem travar a eleição), exibindo alerta visual quando a Comissão eleger acima da quantidade solicitada.
  - **Limite de inscrições e histórico escolar:** O limite máximo de inscrições por aluno conta por **disciplina** (`coddis`, inscrevendo em todas as turmas daquela disciplina) e é validado também no servidor. O **Histórico Escolar em PDF** é obrigatório na inscrição e na seleção (com possibilidade de dispensa excepcional apenas pela Secretaria, mediante justificativa).
  - **Eleição de aluno não inscrito ("Eleger não inscrito"):** Mantida para vagas remanescentes e reposições, restrita à Secretaria/Comissão, mas obrigatoriamente **marcada como exceção formal** no banco (`selecionado_sem_inscricao = true`, registrando autor e motivo) e gerando exatamente a mesma estrutura de vínculo para que o monitor apareça normalmente na frequência e nos avisos.

#### DEC-05 — Preservação histórica, bloqueio de exclusões em cascata, auditoria e retenção
- **Referências:** `[A-CLS-001, A-DAT-001, P1-10, DAT-003, DAT-006, DAT-011, DAT-019, PRI-004, DEC-DAT-002, DEC-DAT-006, DEC-DAT-008, DEC-PRI-002, DEC-PRI-003, DEC-PERF-011, DEC-SRE-017, DEC-UX-005, Q20, Sec-§19.7]`
- **Decisão escolhida:** **Opção A — Bloqueio de exclusão destrutiva + Trilha de auditoria + Retenção em duas camadas.**
- **Especificação normativa:**
  - **Fim do efeito dominó (`CASCADE`):** Fica **proibido** excluir fisicamente qualquer turma, período letivo, docente, solicitação ou aluno que já possua monitorias, frequências, avaliações ou atestados vinculados. A exclusão física só é permitida para cadastros vazios criados por erro operacional, sempre mediante modal de confirmação informando o impacto. Avaliações e registros de curso passam a ter vínculo formal de integridade com a monitoria (fim dos registros órfãos).
  - **Trilha de auditoria de negócio:** O sistema manterá uma tabela de histórico imutável (somente leitura) registrando *quem fez, quando, ação, estado anterior e estado novo* para os eventos críticos: criação/confirmação/recusa/preterição/desligamento de monitoria, alteração de frequência, criação/edição de período letivo, edição/exclusão de solicitação docente, alteração de papéis de usuário, exclusão de cadastros e download de históricos/relatórios.
  - **Retenção em duas camadas:**
    1. *Histórico acadêmico oficial* (quem foi monitor, disciplina, turma, semestre, docente, situação final, resumo de frequência e protocolos de atestado): preservado por longo prazo para emissão futura de 2ª via de atestados e relatórios históricos.
    2. *Anexos e dados operacionais temporários*: substituição de PDF de histórico escolar ou edital apaga imediatamente o arquivo anterior; rotina programada e parametrizável limpa históricos escolares em PDF de semestres antigos encerrados, logs técnicos (ex.: 30 a 90 dias) e registros antigos de fila.

#### DEC-06 — Governança sobre artefatos locais de desenvolvimento
- **Referências:** `[P0-01, PRI-001, DEC-PRI-012, Sec-§19.14]`
- **Decisão escolhida:** **Descartada / Não aplicável como incidente externo.**
- **Especificação normativa:** Os arquivos identificados na auditoria estática estavam localizados exclusivamente na máquina de desenvolvimento do único desenvolvedor do instituto (utilizados para auditoria local sem risco ao banco de produção) e nunca foram enviados ao Git. A gestão de segredos permanece via `.env` (com permissões locais restritas e limpeza de dumps temporários após o uso, conforme `TEC-01`).

#### DEC-07 — Calendário oficial, fuso horário, frequência mensal e agendador automático no Docker
- **Referências:** `[A-EVL-001, A-FRE-001, A-KRN-001, A-TRM-001, P2-06, P2-07, P2-08, P2-09, DAT-008, DAT-009, DAT-018, ARQ-005, SRE-001, SRE-012, PERF-003, API-006, UX-010, DEC-DAT-004, DEC-DAT-015, DEC-SRE-005, DEC-PERF-008, DEC-UX-003, DEC-API-006, Q08, Q09, Q10, Sec-§19.5]`
- **Decisão escolhida:** **Opção A — Calendário inclusivo até 23:59:59 + Frequência com ano/semestre + Agendador dedicado no Docker com recuperação de atrasos.**
- **Especificação normativa:**
  - **Janelas até o fim do último dia:** Todas as janelas de calendário (solicitação docente, inscrição de alunos e avaliação) são datas civis inclusivas válidas **até 23:59:59 do último dia** no fuso horário `America/Sao_Paulo` (exibido claramente na interface).
  - **Proibição de sobrescrita silenciosa de semestre:** O formulário "Cadastrar Período Letivo" deve rejeitar a criação de um `(ano, semestre)` que já exista no banco (qualquer alteração em semestre existente deve ser feita explicitamente pela função "Editar", com confirmação e registro em auditoria).
  - **Frequência mensal com ano/semestre e lançamento retroativo:** A frequência passa a validar o **ano e o período letivo** da monitoria (além do mês: março a junho no 1º semestre; agosto a novembro no 2º). A marcação de cada mês abre a partir do **dia 20**, permitindo lançamento e retificação retroativa pelos docentes da turma ou pela Secretaria **enquanto o semestre estiver Em Andamento** e a monitoria estiver *Ativa* (registrando toda retificação na trilha de auditoria).
  - **Agendador automático no Docker com recuperação de atrasos (catch-up):** A stack Docker passa a incluir um serviço agendador dedicado (`scheduler`), com trava contra execução duplicada e **recuperação automática de atrasos** (se o servidor estiver reiniciando às 23:59 da data final, assim que voltar ele detecta o semestre vencido e conclui as monitorias ativas pendentes, registrando a data de encerramento).

#### DEC-07B — Semestres sobrepostos (preparação do próximo semestre com o atual ainda em andamento)
- **Referências:** `[Desdobramento DEC-07, DEC-04, A-TRM-001, DAT-018]`
- **Decisão escolhida:** **Opção A — Três estados claros para o Período Letivo: "Em Preparação", "Em Andamento" e "Encerrado".**
- **Especificação normativa:**
  - O sistema deixa de assumir um único semestre ativo global e passa a operar os períodos letivos em **3 estados**:
    1. **Em Preparação** *(máximo 1 por vez)*: usado para organizar o próximo semestre (importação e cadastro de turmas, solicitações de docentes, envio de histórico escolar, inscrições de alunos e seleção/confirmação dos futuros monitores) sem interferir no semestre que ainda está em aula.
    2. **Em Andamento** *(máximo 1 por vez)*: semestre cujas aulas estão ocorrendo (registro de frequências mensais, desligamentos, avaliações, atestados em andamento e eventuais seleções de reposição).
    3. **Encerrado**: semestre finalizado (consulta histórica, relatórios semestrais, emissão de atestados de conclusão e eventual janela residual de avaliação regida pela sua própria data final).
  - Cada funcionalidade e tela passa a operar explicitamente sobre o semestre correspondente à sua etapa (e todas as telas administrativas exibem claramente o seletor do semestre ativo na URL e no cabeçalho).

#### DEC-08 — Reconciliação do banco de produção e política de atualizações de banco no deploy
- **Referências:** `[MIG-001, MIG-002, MIG-008, DAT-021, SRE-010, DEC-DAT-012, DEC-DAT-013, DEC-SRE-008, DEC-QA-004, DEC-PERF-013]`
- **Decisão escolhida:** **Opção A — Reconciliação planejada + Atualizações de banco executadas de forma explícita e controlada (fora do boot automático).**
- **Especificação normativa:**
  - **Reconciliação inicial:** Conferir no banco real de produção quais das 78 migrations atuais já estão aplicadas, fazer backup verificado, testar as pendentes (incluindo a atualização da tabela `queue_monitor`) em cópia de homologação e aplicá-las em janela rápida combinada.
  - **Política de deploy em produção:** Desativar a execução automática de migrations na inicialização do container web em produção (`RUN_MIGRATIONS=false`). Deploys apenas de código continuam diretos; deploys que alterem estrutura de banco ou índices seguem o rito de 3 passos pelo desenvolvedor: (1) backup do banco; (2) ensaio em homologação/cópia; (3) execução explícita do comando de migração com trava de execução única antes de liberar a nova versão.

#### DEC-09 — Destino da importação legada (CSV do banco antigo)
- **Referências:** `[A-IMP-001, A-IMP-002, A-IMP-003, A-RPT-001, DAT-012, DAT-015, MIG-010, PERF-009, SRE-006, API-003, API-026, QA-009, PRI-006, DEC-DAT-014, DEC-API-009, DEC-SRE-015, DEC-PRI-009, DEC-PERF-007, Q16]`
- **Decisão escolhida:** **Opção A — Descontinuar e remover a tela/fluxo web de importação do banco antigo.**
- **Especificação normativa:**
  - A tela, rota e job web de upload CSV do banco antigo (`OldDBController` / `ProcessImportOldDB`) serão removidos da interface e da operação contínua.
  - Caso ainda exista algum lote histórico pontual a ser importado ou corrigido (como preencher cursos faltantes de semestres antigos para o gráfico de relatórios), isso será feito uma única vez via script controlado de linha de comando, com backup prévio e validação.

#### DEC-10 — Backup completo, restauração testada e metas de disponibilidade
- **Referências:** `[SRE-005, SRE-021, FMEA-015, PRI-004, DEC-SRE-001, DEC-SRE-002, DEC-SRE-014, DEC-SRE-016, DEC-PRI-015, DEC-QA-014, Sec-§19.9]`
- **Decisão escolhida:** **Opção A — Servidor único assumido + Backup diário completo (banco + PDFs/editais) copiado fora do servidor + Teste semestral de restauração.**
- **Especificação normativa:**
  - **Disponibilidade (RTO/RPO):** O sistema opera oficialmente em arquitetura de servidor único, com meta operacional de recuperação em até **4 a 8 horas** em caso de falha grave de servidor (RTO) e perda máxima de até **24 horas de dados** (RPO), realizando backup extra antes de mudanças estruturais.
  - **Escopo do backup:** O backup automatizado diário deve cobrir obrigatoriamente **banco de dados + volume de arquivos (`storage/app`, contendo históricos escolares em PDF e editais)**, com proteção de acesso/criptografia e cópia depositada fora do servidor principal (storage/servidor secundário do IME), além de cópia segura do `.env`.
  - **Ensaio de restauração:** Realizar **1 teste de restauração por semestre** (antes da abertura das inscrições) em ambiente de homologação/teste, validando tanto a volta do banco quanto a abertura dos PDFs.

---

### 2.2 Bloco P1 — Decisões de Alta Prioridade

#### DEC-11 — Matriz normativa de papéis, permissões e segregação de funções
- **Referências:** `[A-PERM-001, A-USR-001, A-FRE-002, A-ENR-002, P1-02, P1-04, P2-14, P3-05, ARQ-004, DAT-017, UX-017, ADR-PEND-003, DEC-DAT-009, DEC-QA-006, Q13, Q14, Q19, Sec-§19.2, Sec-§19.13]`
- **Decisão escolhida:** **Opção A — Matriz única coerente e prática para a rotina do IME.**
- **Especificação normativa:**
  - **Fonte única:** Menu lateral, políticas e controladores passam a obedecer exatamente à mesma matriz de permissões. O papel sem uso **"Monitor"** é removido do cadastro de papéis.
  - **Permissões por perfil:**
    - **Administrador:** acesso total; único autorizado a atribuir/remover o papel de Administrador e a editar o código/variáveis dos modelos de e-mail.
    - **Secretaria:** opera períodos letivos, turmas, solicitações (inclusive edição/transferência/exclusão conforme `DEC-12B`), inscrições, seleção, desligamento, relatórios, atestados e usuários (exceto papel Admin, com auditoria). **Passa a ter acesso efetivo à tela de frequências** (para apoiar docentes e corrigir atrasos, com auditoria) e detém **exclusividade para alterar a flag bolsista/voluntário após o aluno ter sido selecionado** (o aluno só pode alterá-la enquanto ainda não foi selecionado).
    - **Presidente e Vice-Presidente de Comissão:** visualizam inscritos, históricos escolares, monitores, relatórios e avaliações de **todos os departamentos**. O **Presidente de Comissão** possui permissão efetiva para selecionar e preterir monitores em qualquer departamento.
    - **Membro de Comissão:** visualiza inscritos, baixa históricos escolares, vê avaliações, gera relatórios e seleciona/pretere monitores **estritamente das disciplinas do seu próprio departamento**. Se acumular o papel de Docente, pode atuar normalmente na Comissão do seu departamento, ficando toda seleção registrada na trilha de auditoria.
    - **Docente:** cria/edita solicitações, registra frequência e avalia monitores **apenas das turmas que ministra**. Fica **proibido** para o perfil Docente alterar a lista de professores de uma turma ou criar turma em outro departamento (alteração de docentes da turma é exclusiva da Secretaria/Admin ou da sincronização do Replicado).
    - **Aluno:** envia histórico escolar, gerencia suas inscrições dentro da janela (sem alterar voluntariedade após ser selecionado), confirma/recusa seleção, preenche autoavaliação e solicita atestado das próprias monitorias.
  - **Higiene de acessos:** A configuração `LOG_AS_ADMINISTRATOR` revoga o papel caso o número USP seja removido dela, e a Secretaria/Admin revisa semestralmente a lista de membros da Comissão na abertura do período.

#### DEC-12 — Dependência do Replicado, quedas de conexão, vínculo mais recente, nome social e identidade única (`codpes`)
- **Referências:** `[A-INT-001, ARQ-003, ARQ-014, DAT-005, SRE-004, SRE-017, PERF-011, API-002, API-017, API-020, PRI-018, ADR-PEND-006, DEC-DAT-003, DEC-SRE-012, DEC-API-003, DEC-API-004, DEC-PERF-010, DEC-QA-009, Q17, relatorio-monitoria-priscila.md]`
- **Decisão escolhida:** **Opção A — Camada centralizada para o Replicado + Cache curto + Tolerância a quedas + Número USP único + Vínculo mais recente e Nome Social.**
- **Especificação normativa:**
  - **Acesso centralizado e cache:** Todas as consultas ao Replicado são centralizadas em um único serviço/adaptador interno com tempo limite curto (timeout), captura segura de falhas (sem derrubar o processo PHP com `die()`) e cache temporário para evitar consultas repetidas em listagens (como na tela de atestados).
  - **Tolerância a quedas (nunca remover papel em erro):** O sistema diferencia *"erro/indisponibilidade do Replicado"* de *"pessoa sem vínculo ativo"*. Se o Replicado estiver fora do ar, usuários já cadastrados mantêm seus papéis atuais (`Aluno`/`Docente`) e continuam acessando o sistema normalmente; apenas ações que exigem consulta inédita ao Replicado exibem aviso amigável de indisponibilidade temporária.
  - **Reconhecimento de vínculo e Nome Social (lições do histórico da Secretaria):**
    - A verificação de vínculo consulta **todos os vínculos ativos/mais recentes** da pessoa (tratando corretamente matrículas restabelecidas, alunos de pós-graduação e ex-alunos que se tornaram docentes, atualizando os papéis sem travar a conta no perfil antigo).
    - O sistema prioriza a exibição do **nome social** (quando existente no Replicado) sobre o nome civil em todas as telas, listas, e-mails e atestados.
  - **Identidade única por número USP:** O número USP (`codpes`) passa a ser chave única em `users`, `students` e `instructors`. Quando o nome de uma pessoa mudar no Replicado, o sistema **atualiza o nome no registro existente** em vez de criar uma segunda pessoa duplicada.

#### DEC-12B — Autonomia da Secretaria para trocas de professor, edição de solicitações e troca de disciplina do monitor
- **Referências:** `[relatorio-monitoria-priscila.md, A-ORF-001, A-CLS-002, A-FRE-002, DEC-11]`
- **Decisão escolhida:** **Opção B — Autonomia na interface para editar/transferir/excluir solicitações e sincronizar frequência + Troca de turma do monitor via fluxo padrão (Preterir/Desligar + Nova Eleição).**
- **Especificação normativa:**
  - **Gestão de solicitações pela Secretaria:** A Secretaria (e Admin) passa a poder **editar, trocar o docente responsável ou excluir** solicitações de monitoria diretamente pela interface (com confirmação e registro na auditoria), resolvendo trocas de carga didática sem intervenção manual no banco de dados.
  - **Permissão de frequência sincronizada com os docentes da turma:** Qualquer docente atualmente vinculado à turma pode registrar e visualizar a frequência dos monitores daquela turma (eliminando o erro *"Você não ministra esta disciplina"* quando há troca de professor na turma).
  - **Remanejamento de monitor entre disciplinas/turmas:** Quando um monitor precisar mudar de disciplina/turma:
    - Se estiver em *Aguardando Confirmação* (ou sem exercício): a Secretaria usa **Preterir** na turma antiga e realiza a eleição na nova turma;
    - Se já estiver *Ativo* com exercício: a Secretaria usa **Desligar** na turma antiga (com motivo *"Remanejamento de disciplina/turma"*) e realiza uma **nova eleição** na turma de destino, preservando no histórico os meses trabalhados em cada disciplina.

#### DEC-13 — Funcionamento dos e-mails, histórico de envios e regras dos modelos de mensagem
- **Referências:** `[A-INT-002, A-MAL-001, ARQ-008, DAT-014, SRE-003, SRE-011, PERF-010, API-004, API-015, UX-005, ADR-PEND-008, DEC-DAT-010, DEC-SRE-013, DEC-API-005, DEC-API-012, DEC-PERF-012, DEC-UX-008, Q15]`
- **Decisão escolhida:** **Opção A — Todos os e-mails em fila com histórico de envios na tela + Envio a todos os docentes da turma + Validação de modelos.**
- **Especificação normativa:**
  - **Fila padronizada e histórico de envios (caixa de saída):** Todos os mailables do sistema passam a rodar em segundo plano (fila), com envio isolado por destinatário (a falha de 1 endereço não interrompe o restante do lote) e modal de confirmação nos disparos manuais mostrando o total de destinatários. O sistema grava um **histórico de envios** (destinatário, tipo de mensagem, data/hora, status *Enviado* ou *Erro* e detalhe da falha), permitindo à Secretaria consultar o que saiu e reenviar apenas os que falharam sem duplicar para quem já recebeu.
  - **Destinatários de frequência e avaliação:** Avisos de frequência e avaliação são enviados a **todos os docentes vinculados à turma** e estritamente para monitorias **Ativas** (nunca enviando cobrança para monitorias *Desligadas*, *Recusadas* ou *Aguardando Confirmação*).
  - **Validação de modelos de e-mail:** Garante no máximo 1 modelo ativo por finalidade/frequência de envio, valida ao salvar se todas as variáveis (`placeholders`) usadas no texto pertencem ao catálogo oficial daquela mensagem e ajusta agendamentos mensais (como dia 31) para o último dia válido de meses mais curtos.

#### DEC-14 — Segurança e validade dos links enviados por e-mail para frequência e avaliação
- **Referências:** `[P1-05, A-EVL-001, PRI-010, API-007, DEC-PRI-007, DEC-API-007, Sec-§19.11]`
- **Decisão escolhida:** **Opção A — Manter acesso direto pelo link (sem exigir login), mas com prazo de validade, validação no envio e uso único.**
- **Especificação normativa:**
  - Os links enviados por e-mail para registro de frequência e preenchimento de avaliação continuam permitindo resposta direta sem exigir login na SenhaÚnica, mas deixam de ser permanentes: passam a usar **links assinados temporários** (expirando ao final da janela de avaliação ou após o ciclo mensal de frequência).
  - A ação de salvar (`POST`/`PATCH`) valida obrigatoriamente a assinatura do link, se a janela de calendário ainda está aberta, se a monitoria está em estado elegível e aplica limite contra tentativas repetidas (`throttle`).
  - Após a avaliação ser enviada pelo link, o link de resposta única é invalidado para novas submissões públicas (eventual edição posterior dentro do prazo exige login do titular via SenhaÚnica).

#### DEC-15 — Geração de relatórios semestrais (cache de PDF) e contrato do Relatório Externo
- **Referências:** `[A-RPT-001, PERF-001, PERF-004, SRE-014, API-001, API-008, API-018, DEC-API-001, DEC-API-002, DEC-API-008, DEC-PERF-003, DEC-PERF-015, DEC-PERF-017, DEC-QA-008, Q18]`
- **Decisão escolhida:** **Opção A — Cache inteligente do PDF por semestre (com trava contra geração simultânea) + Padronização e transição segura do Relatório Externo.**
- **Especificação normativa:**
  - **Cache de PDF por semestre:** O download do relatório permanece direto na interface, mas o PDF gerado para um semestre fica salvo em cache no armazenamento local (com trava/lock para evitar que dois cliques simultâneos rodem Python/LaTeX em duplicidade). Enquanto não houver alteração nas monitorias ou cursos daquele semestre (especialmente em semestres *Encerrados*), o sistema entrega o PDF em cache instantaneamente.
  - **Contrato de `/reports/external`:** A documentação é alinhada ao retorno real (`status: true` no sucesso), os parâmetros `ano` e `periodo` passam a ter validação estrita (sem `LIKE` aberto) e estabelece-se a transição para autenticação exclusivamente via cabeçalho `Authorization: Bearer` (descontinuando o token na URL após alinhamento com o consumidor externo).

#### DEC-16 — Privacidade e minimização de dados nas telas, textos livres e coordenação no atestado
- **Referências:** `[PRI-007, PRI-008, PRI-012, PRI-013, PRI-019, DIV-UI-026, DEC-PRI-006, DEC-PRI-010, DEC-PRI-014, DEC-PRI-018, DEC-UX-011, Sec-§19.12]`
- **Decisão escolhida:** **Opção A — Minimização equilibrada (com visão global garantida ao Presidente/Vice da Comissão, Secretaria e Admin).**
- **Especificação normativa:**
  - **Escopo de visualização:** **Presidente de Comissão, Vice-Presidente de Comissão, Secretaria e Administrador** visualizam inscritos, observações e históricos escolares de **todos os departamentos**. O perfil **Membro de Comissão** visualiza inscritos, observações e históricos apenas das disciplinas do **seu próprio departamento**.
  - **Remoção de telefone e consulta de sexo:** Retira-se a exibição de telefone pessoal das listagens da Comissão (mantendo o e-mail institucional USP) e elimina-se a consulta de sexo (`sexpes`) ao Replicado, adotando redação neutra/padronizada nos e-mails e atestados.
  - **Textos livres e relatório interno:** Mantêm-se os campos de observação e comentário com aviso preventivo na interface (*"Evite inserir dados médicos ou informações pessoais sensíveis"*). No relatório interno em PDF, mantêm-se nomes e cursos, removendo a exposição desnecessária de e-mails na listagem impressa.
  - **Coordenação no atestado:** Remove-se o arquivo antigo de imagem de assinatura sem uso em `storage/app/images` e transforma-se o nome/cargo da coordenação no atestado em parâmetro configurável (sem nome fixo no código-fonte).

#### DEC-17 — Transparência (LGPD), atendimento a titulares e restrição a serviços da USP
- **Referências:** `[PRI-002, PRI-003, PRI-016, PRI-017, DEC-PRI-001, DEC-PRI-004, DEC-PRI-005, DEC-PRI-011, DEC-PRI-013, DEC-PRI-016, DEC-PRI-017, Sec-§19.8]`
- **Decisão escolhida:** **Opção A — Modelo enxuto e institucional (Aviso simples de privacidade + Canal via Secretaria/Júpiter + Dados restritos à infraestrutura USP).**
- **Especificação normativa:**
  - **Transparência na interface:** Adicionar página curta de **Aviso de Privacidade** no rodapé e nota resumida na tela de inscrição informando finalidade (gestão acadêmica oficial do Programa de Monitoria do IME-USP, abrangendo todos os alunos regularmente matriculados), quem acessa (Comissão e Secretaria), uso exclusivo de cookies essenciais de sessão/segurança e prazos de retenção (`DEC-05`).
  - **Atendimento a direitos do titular:** O aviso esclarece que dados cadastrais oficiais (nome, nome social, e-mail, vínculo) são originários do sistema central da USP (Júpiter/Replicado, devendo ser retificados junto à Secretaria de Graduação) e que solicitações relativas aos dados da monitoria são atendidas pelo canal oficial da **Seção de Monitoria (`monitoria@ime.usp.br`)**.
  - **Serviços de terceiros:** Dados pessoais e arquivos permanecem estritamente na infraestrutura institucional do IME/USP (removendo configurações de armazenamento externo como Amazon S3; e garantindo que o monitoramento de erros Sentry/GlitchTip opere com envio de dados pessoais desativado: `send_default_pii = false` e sem valores de consultas SQL).

#### DEC-18 — Desempenho das listagens (paginação com busca), importação de turmas e banco MariaDB
- **Referências:** `[P1-07, PERF-004, PERF-005, PERF-006, PERF-008, PERF-020, SRE-016, API-013, UX-030, DEC-PERF-001, DEC-PERF-002, DEC-PERF-004, DEC-PERF-005, DEC-PERF-007, DEC-PERF-009, DEC-PERF-014, DEC-API-010, DEC-UX-013, Sec-§19.10, relatorio-monitoria-priscila.md]`
- **Decisão escolhida:** **Opção A com ressalvas — Paginação no servidor sempre acompanhada de busca/filtro + Ajuste de processos PHP + Importação de turmas sempre em fila e aditiva + MariaDB 10.5 mantido até disponibilização de novo servidor pelo DevOps.**
- **Especificação normativa:**
  - **Paginação com busca obrigatória e ajuste do PHP:** As listagens grandes (inscritos, monitores, turmas, frequências, atestados, usuários e docentes) passam a ter **paginação no servidor obrigatoriamente combinada com busca e filtros no servidor** (permitindo localizar qualquer aluno, número USP, disciplina ou docente em todas as páginas). O pool do PHP-FPM no Docker passa a ser versionado e dimensionado para suportar os picos semestrais em servidor único.
  - **Importação de turmas do Replicado:** Passa a rodar **sempre em segundo plano (fila)** com timeout compatível, **exibição clara do erro na tela** caso falhe (eliminando o travamento silencioso em 0%) e **política aditiva para docentes**: adiciona os docentes vindos do Replicado sem apagar docentes que a Secretaria tenha vinculado manualmente à turma.
  - **MariaDB 10.5:** Permanece mantido na versão atual (com risco documentado e mitigado por isolamento de rede e privilégios mínimos do `TEC-06`) até que a equipe de DevOps do instituto disponibilize um novo servidor de banco de dados.

#### DEC-19 — Organização interna do código (serviços nos 5 fluxos críticos e estados padronizados)
- **Referências:** `[ARQ-001, ARQ-006, ARQ-007, ARQ-011, ARQ-015, ADR-PEND-001, ADR-PEND-005, ADR-PEND-007, ADR-PEND-011]`
- **Decisão escolhida:** **Opção A — Organização cirúrgica nos 5 fluxos críticos + Enums/listas fixas de estados, mantendo a estrutura padrão do Laravel.**
- **Especificação normativa:**
  - Mantém-se a arquitetura de monólito Laravel padrão, extraindo classes de serviço/casos de uso dedicados apenas para os **5 fluxos críticos**: (1) *Seleção e Ciclo da Monitoria*, (2) *Frequência*, (3) *Calendário e Transição de Semestres*, (4) *Comunicação e Caixa de Saída de E-mails* e (5) *Consultas de Relatório e Atestado* (retirando consultas SQL/Eloquent de dentro dos templates LaTeX).
  - Textos soltos de situação são substituídos por tipos padronizados (Enums/constantes centralizadas) para estados da monitoria, estados do período letivo e frequências de envio de e-mail.

#### DEC-20 — Alertas automáticos de falha, fila em segundo plano e monitoramento para 1 desenvolvedor
- **Referências:** `[SRE-007, SRE-008, SRE-009, SRE-015, SRE-018, SRE-019, SRE-020, PRI-005, PRI-015, DEC-SRE-003, DEC-SRE-006, DEC-SRE-007, DEC-SRE-009, DEC-SRE-010, DEC-SRE-011, DEC-SRE-018, DEC-PRI-008, DEC-PERF-018]`
- **Decisão escolhida:** **Opção A — Monitoramento leve e alertas automáticos + Fila com timeouts alinhados + Saúde real do banco + Rotação de logs.**
- **Especificação normativa:**
  - **Alertas automáticos ao desenvolvedor:** Ativar notificação automática (via Sentry/GlitchTip e/ou e-mail técnico de alerta) sempre que ocorrer erro 500, falha definitiva de job na fila (`failed_jobs`) ou ausência de execução do agendador diário.
  - **Contrato de fila e desligamento seguro:** Alinhar o timeout do worker no Docker com a duração real dos jobs (com espera progressiva `backoff` entre tentativas e comando/tela simples para reprocessar falhas) e ampliar o tempo de drenagem (`stop_grace_period`) no deploy para não matar relatórios ou importações no meio.
  - **Saúde e guia rápido:** Manter `/up` leve como probe de container e adicionar comando/verificação interna de saúde para banco, fila e armazenamento, acompanhado de um guia rápido de diagnóstico na documentação de deploy.
  - **Rotação e limpeza de logs:** Configurar logs com rotação temporal automática (30 a 90 dias), identificador de correlação por requisição e sem gravação de dados pessoais sensíveis.

#### DEC-21 — Estratégia de testes automáticos e travas de qualidade no CI
- **Referências:** `[QA-003, QA-005, QA-012, QA-013, QA-014, QA-015, QA-019, QA-020, QA-021, DEC-QA-003, DEC-QA-005, DEC-QA-007, DEC-QA-010, DEC-QA-011, DEC-QA-012, DEC-QA-013, DEC-QA-015, DEC-UX-010]`
- **Decisão escolhida:** **Opção A — Rede de proteção prática focada nos riscos reais + Fila/agendador reais nos testes P0 + Detector de Erro 500 (PHPStan/Larastan) com linha de base.**
- **Especificação normativa:**
  - Atualizar os testes atuais que validavam comportamentos defeituosos antigos e incluir testes cobrindo as ocorrências reais da Secretaria (troca de docente na turma, visibilidade de eleito sem inscrição na frequência, bloqueio entre departamentos, preservação de estado após erro 403 e falha do Replicado).
  - Executar um subconjunto enxuto de testes críticos (fechamento de semestre, avisos de frequência e importação de turmas) com **fila em segundo plano e agendador reais**, proibindo testes vazios ou pulados (`skip`) nos fluxos P0.
  - Adicionar análise estática (**Larastan/PHPStan**) no CI com *baseline* (para não travar por código legado, mas impedir novos erros 500 por acesso a variáveis/vínculos nulos), preencher as *factories* vazias e incluir verificação automática básica de acessibilidade nas telas principais.

#### DEC-22 — Idioma único (pt-BR), regras de formulários/avisos na tela e acessibilidade WCAG AA
- **Referências:** `[UX-001, UX-007, UX-008, UX-009, UX-012, UX-015, UX-018, UX-019, UX-027, UX-028, DIV-UI-001..010, DEC-UX-001, DEC-UX-002, DEC-UX-004, DEC-UX-009, DEC-UX-012, DEC-UX-014]`
- **Decisão escolhida:** **Opção A — Sistema oficialmente monolíngue em português (pt-BR) + Limites visíveis e unificados nos formulários + Avisos claros de sucesso/erro por campo + Acessibilidade WCAG AA no tema atual.**
- **Especificação normativa:**
  - **Idioma único:** O sistema é oficialmente monolíngue em **português do Brasil (`pt-BR`)**, sem infraestrutura de tradução multilíngue.
  - **Formulários alinhados ao servidor:** Exibir limites e formatos antes do envio (ex.: *"Arquivo PDF de até 1 MB"* nos uploads; restrição numérica em campos numéricos; formato `dd/mm/aaaa` explícito), unificar o tamanho máximo dos comentários de avaliação entre criação e edição, e exibir alerta do navegador ao tentar sair de formulário longo preenchido sem salvar.
  - **Feedback visual:** Toda operação de criação, edição ou exclusão deve exibir mensagem clara de confirmação (*"Salvo com sucesso"*), e erros de validação devem destacar também o campo específico com problema.
  - **Acessibilidade:** Adotar conformidade prática **WCAG 2.1/2.2 Nível AA** nos fluxos principais (navegação por teclado, rótulos para leitores de tela, contraste legível e suporte a zoom), mantendo o tema visual institucional atual da USP/Bootstrap.

---

### 2.3 Bloco P2 — Decisões de Média Prioridade

#### DEC-23 — Limpeza de funções "fantasmas" sem uso, link compartilhável do Edital e regra para integrações
- **Referências:** `[A-ORF-001, ARQ-017, DIV-020, DIV-025, API-009, API-023, API-025, API-028, QA-018, DEC-API-011, DEC-API-013, DEC-API-014]`
- **Decisão escolhida:** **Opção A — Faxina completa do código morto + Transformar o download do Edital em link direto compartilhável.**
- **Especificação normativa:**
  - Remover rotas, controladores e métodos vazios sem função (`Activity`, `Recommendation`, `Department`, métodos CRUD vazios de `Student`/`Instructor`/`User`/`SchoolTerm`), os 12 Form Requests permanentemente bloqueados, as 4 Policies desligadas, os testes que apenas validavam esses stubs, o endpoint sem uso `/api/user` e o canal de broadcast morto (preservando e implementando apenas a gestão de solicitações definida na `DEC-12B`).
  - Padronizar que respostas JSON internas retornem apenas os campos necessários para a tela (DTO mínimo), e migrar o download público do Edital de `POST` com caminho de pasta para um **link `GET` direto, estável e compartilhável pelo identificador do semestre**.

#### DEC-24 — Repositório institucional do tema visual da USP e isolamento dos simuladores de teste E2E
- **Referências:** `[P2-12, ARQ-009, ARQ-010, DIV-012, DIV-013, API-027, ADR-PEND-009, ADR-PEND-010]`
- **Decisão escolhida:** **Opção A — Espelhar o tema na conta institucional (`ime-usp-br`) com versão travada + Isolar os arquivos de simulação E2E fora do carregamento de produção.**
- **Especificação normativa:**
  - Espelhar/transferir o repositório adaptado `laravel-usp-theme` da conta pessoal para a organização oficial do instituto no GitHub (`ime-usp-br`, até que o `uspdev` oficial suporte Laravel 13), mantendo commit/tag travados no `composer.json`.
  - Mover os arquivos exclusivos de simulação de testes (`E2eSeed`, `FakeReplicadoDb`, `FreezeE2eClock` e `E2eServiceProvider`) para carregamento exclusivo em ambiente de desenvolvimento/teste, deixando o runtime de produção livre de código de simulação.

#### DEC-25 — Nomes internos legados no banco, limpeza de sobras de configuração e versionamento no Git
- **Referências:** `[ARQ-016, DAT-021, MIG-012, QA-023, QA-025, SRE-023, SRE-024, DIV-019, DIV-022, DEC-DAT-016]`
- **Decisão escolhida:** **Opção A — Não mexer em nomes de colunas/rotas que já funcionam + Limpar sobras inúteis + Manter testes visuais no Chromium + Versionar documentação e decisões no Git.**
- **Especificação normativa:**
  - Manter nomes legados funcionais de colunas e rotas (`schoolterm_id` e `/schoolRecords`), apenas documentando-os, sem correr risco de migração cosmética em produção.
  - Remover a tabela sem uso `password_resets` e limpar variáveis de serviços inexistentes (`AWS_*`, `PUSHER_*`, `MEMCACHED_*`) do `.env.example`.
  - Manter a suíte E2E rodando apenas em **Chromium**.
  - Versionar este **Consolidado Oficial de Decisões** e toda a documentação unificada no Git.

### 2.4 Licença interna e vedação de distribuição como MIT

- **Referências:** `[DOS-029, RGN-020, CTN-030, RRS-009, PND-014]`
- **Decisão registrada:** **Licença interna/proprietária — uso interno do IME-USP, com remoção da declaração `license: MIT`.**
- **Especificação normativa:**
  - O Sistema de Monitoria é de **uso interno e proprietário** do IME-USP. A declaração `license: MIT` foi removida de `composer.json`, que passa a declarar `license: proprietary`, e o texto de uso interno está em `LICENSE`.
  - O sistema **não pode ser distribuído como MIT** nem publicado como software de código aberto. Cópia, modificação, distribuição ou disponibilização a terceiros dependem de autorização formal e expressa do IME-USP.
  - O parecer jurídico sobre o modelo de distribuição, as obrigações de fonte e demais obrigações GPL das dependências e o texto definitivo da licença está registrado na pendência `PND-014`. Até a conclusão desse parecer, qualquer publicação ou distribuição permanece bloqueada.
  - A remoção da declaração MIT não substitui o parecer jurídico e não altera, por si só, as obrigações decorrentes das dependências de terceiros (`RRS-009`).

---

## 3. GRUPO 2 — Decisões Técnicas Inquestionáveis (Aprovadas na Triagem)

- **TEC-01 `[P0-01, PRI-001]` — Higiene de artefatos locais:** Não manter dumps SQL temporários dentro do diretório do projeto após auditorias locais e manter permissões restritas (`0600`/`0640`) nos arquivos `.env` e diretórios de runtime.
- **TEC-02 `[A-SEL-001, A-SEL-004, P0-02, P0-03, ARQ-002, DAT-010, SRE-002, API-014]` — Ordem de execução e transações:** Garantir em todos os fluxos a ordem invariável *autorizar → validar pré-condições → abrir transação (`DB::transaction`) → escrever*, comparar departamentos por `department_id` inteiro (nunca `==` entre models) e tornar `PATCH /frequencies` idempotente (recebendo o estado desejado em vez de inverter booleano às cegas).
- **TEC-03 `[A-REQ-001, P1-03, A-ENR-001, P2-10, QA-006, DIV-UI-024]` — Validação no envio (`store`):** Aplicar obrigatoriamente nos métodos `store()` todas as regras de negócio já exigidas nos métodos `create()` (vínculo do docente com a turma e janela aberta em `RequisitionController@store`; limite `max_enrollments` e histórico escolar em `EnrollmentController@store`).
- **TEC-04 `[P1-06]` — Escape e proteção LaTeX:** Escapar todas as variáveis interpoladas nos templates LaTeX com `LatexEscaper`, validar caracteres permitidos em códigos/nomes de disciplina e executar `pdflatex` com `-no-shell-escape` e restrições de leitura/escrita de arquivos externos.
- **TEC-05 `[P1-09, P2-01, API-012, DIV-UI-020]` — Fim de mutações via `GET` e proteção de redirect:** Converter rotas que alteram estado ou disparam e-mails (`mailtemplates/activate`, `deactivate` e `certificates/make`) de `GET` para `POST`/`PATCH` com `@csrf`, e restringir o parâmetro `redirect` no login SenhaÚnica apenas a caminhos internos relativos.
- **TEC-06 `[P1-01, P1-07, P3-03, P2-12]` — Endurecimento de proxy, banco e cabeçalhos HTTP:** Restringir `TRUSTED_PROXIES` ao proxy real sanitizando `X-Forwarded-*` na borda; aplicar credenciais fortes e privilégios mínimos ao usuário do banco; fixar digest da imagem Node no CI; e adicionar `Permissions-Policy` e `Cache-Control: no-store` em telas autenticadas com dados pessoais.
- **TEC-07 `[P1-08, PRI-009]` — Fim de desvio de e-mails para conta pessoal:** Remover redirecionamento para e-mails pessoais externos via `MAIL_DEV_TEST`, utilizando exclusivamente Mailpit local para testes.
- **TEC-08 `[P2-02, P2-03, P2-04, P3-01, P3-02, A-MON-001, A-CLS-003, API-010, API-011, API-019, PRI-014]` — Proteção de endpoints JSON e monitor de filas:** Exigir Gate Admin/Secretaria e resposta mínima (sem stack trace/dados brutos) em `/monitor/*`; colocar `/instructors` JSON atrás do Gate `visualizar docente`; validar vínculo/escopo em `electedTutors`; exigir `exists`/`email` nos Form Requests de disparo/relatório/teste e padronizar códigos HTTP de erro em chamadas JSON.
- **TEC-09 `[ARQ-012, DIV-015, SRE-013, ADR-PEND-012, DIV-CTR-007]` — Configuração compatível com cache:** Eliminar chamadas diretas a `env()` fora de `config/*.php` e validar configurações críticas no boot.
- **TEC-10 `[P3-01, A-MAL-002, A-IMP-003, A-CRT-001, P2-05, P2-13, PRI-015, UX-004, UX-011, DIV-UI-011, DIV-UI-012, API-015, API-016, API-022, API-026, API-029, DAT-004, DIV-023]` — Correção de 8 bugs técnicos pontuais:** (1) classe de e-mail trocada no teste de avaliação do docente; (2) leitura de atributos inexistentes em `MailTemplateContext`; (3) falta de `periodoId` no modal de busca de turmas; (4) falso sucesso quando `CERTIFICATE_SECRETARIA_EMAIL` está vazio; (5) colisão de nomes de arquivo de gráficos e crash com `courses` vazio em `create_graphs.py`; (6) implementação real de `ShouldBeUnique` e proteção contra divisão por zero em jobs; (7) remoção de `user:pass@` em URLs do `CspReportController`; (8) inclusão obrigatória de `school_term_id` nas buscas de turma em `store`/importação.
- **TEC-11 `[UX-002, UX-003, UX-006, UX-007, UX-008, UX-009, UX-013..016, UX-018, UX-022..026, UX-029, UX-031, UX-032, UX-034, UX-036, H-UX-19]` — Correções de HTML, locale `pt_BR` e acessibilidade Nível AA:** Ajustar `<html lang="pt-BR">`, `locale = 'pt_BR'` e arquivos de tradução do Laravel em português; eliminar IDs duplicados e tags mal fechadas; associar todos os `<label for>` aos respectivos `id`s; exibir a mensagem real de erro no cadastro de usuários; adicionar `<main>`, `<nav>`, `<thead>`/`scope`, `role="dialog"`, `role="alert"`/`aria-live` e nomes acessíveis em botões de ícone; corrigir contraste ilegível no menu/foco e erros ortográficos; adicionar trava contra duplo clique em formulários, tratamento de erro nos AJAX de progresso, escopo local no botão "Marcar Todos" e páginas 403/404/500 em português.
- **TEC-12 `[PERF-002, PERF-006, PERF-007, PERF-012, PERF-016, PERF-018, PERF-022, DAT-013, DAT-015, ARQ-007]` — Índices e fim de consultas N+1:** Adicionar índices ausentes nas tabelas de curso, avaliações, pivôs, `users.codpes`, `queue_monitor.name` e `frequencies(month, registered)`, eliminar consultas dentro de loops/ordenações com `with()`/`withCount()` e memoizar a leitura do semestre ativo por requisição.
- **TEC-13 `[QA-002, QA-013, QA-016, TST-FRG-003..005, TST-FRG-011, TST-FRG-012, DAT-020, MIG-009, ARQ-010, DIV-013]` — Higiene de testes e seeders:** Corrigir cálculo sazonal de dezembro em `TutorScenarioTest`, congelar relógio em testes temporais, fazer `KernelScenarioTest` exercitar o método real `ScheduledTasks::closeFinishedTerms()`, adicionar guarda de ambiente em `FictitiousMonitorSeeder` e usar o namespace direto do pacote `BelongsToThrough`.
- **TEC-14 `[A-DOC-001, C-01, C-19, DIV-CTR-001..005, DIV-CTR-016, QA-022, MIG-011, SRE-023]` — Correções factuais imediatas na documentação:** Remover rota inexistente `/students/test`, atualizar `GET/PATCH frequencies/{frequency}`, corrigir descrição das Policies existentes, atualizar referências de versão (Laravel 13, LaraTeX, contagem de migrations vigente, scripts de backup), documentar `/csp-report` e `Bearer` em `/reports/external`, e alinhar a documentação E2E ao `docker-compose.e2e.yml` real.

---

## 4. Roteiro de Impacto para a Fase 1 (Adequação da Documentação Oficial)

Com este consolidado aprovado, os documentos do repositório devem ser atualizados na seguinte ordem:
1. **`README.md`:** Ajustar propósito oficial (`DEC-01`), arquitetura da stack com serviço `scheduler` (`DEC-07`), regras de sincronização aditiva de turmas (`DEC-18`), política de backup completo (`DEC-10`) e remoção da importação legada web (`DEC-09`).
2. **`docs/TECHNICAL_DOCUMENTATION.md`:** Atualizar ciclo de períodos com 3 estados (`DEC-07B`), máquina de 5 estados da seleção com confirmação (`DEC-03`), regras de unicidade e exceção sem inscrição (`DEC-04`), matriz normativa de permissões e autonomia da Secretaria (`DEC-11`, `DEC-12B`), fluxo de Atestado de Monitoria (`DEC-02`), caixa de saída de e-mails (`DEC-13`), adaptador do Replicado com vínculo recente e nome social (`DEC-12`), remoção de rotas fantasmas/`/api/user`/importação legada (`DEC-09`, `DEC-23`) e correções factuais (`TEC-14`).
3. **`docs/SCENARIO_TESTS_DOCUMENTATION.md` e `docs/E2E_TESTS_DOCUMENTATION.md`:** Atualizar expectativas dos cenários que codificavam bugs antigos (re-seleção destrutiva, sobrescrita de período, atestado sem e-mail, fechamento de semestre) e alinhar com a estratégia de verificação (`DEC-21`, `DEC-25`, `TEC-13`, `TEC-14`).
4. **`docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md` e `docs/SEGREDOS_ROTACAO.md`:** Documentar o serviço `scheduler`, a política de execução explícita de migrations com backup prévio (`DEC-08`), o backup diário de banco + `storage/app` com ensaio semestral e RTO/RPO (`DEC-10`), os alertas automáticos e guia rápido de incidentes (`DEC-20`), a transição do token em `/reports/external` (`DEC-15`) e a manutenção do MariaDB 10.5 até migração pelo DevOps (`DEC-18`).