# Sistema de Monitoria — Documentação de Testes de Cenário (Completa)

**Projeto:** Sistema de Monitoria do IME (Instituto de Matemática e Estatística, USP)
**Fonte:** `docs/TECHNICAL_DOCUMENTATION.md` (derivada da análise do código-fonte)
**Data de geração:** 2026-08-21

Esta documentação define a suíte completa de testes baseados em cenários, derivada diretamente da documentação técnica. Cada cenário segue o formato **Dado / Quando / Então** (Given/When/Then) e está associado às regras de negócio, guardas e comportamentos documentados no código-fonte.

---

## Sumário

1. [Convenções, Pré-condições e Dados de Base](#1-convenções-pré-condições-e-dados-de-base)
2. [Cenários — Período Letivo (`SchoolTerm`)](#2-cenários--período-letivo-schoolterm)
3. [Cenários — Turmas (`SchoolClass`)](#3-cenários--turmas-schoolclass)
4. [Cenários — Docentes (`Instructor`)](#4-cenários--docentes-instructor)
5. [Cenários — Solicitações de Monitor (`Requisition`)](#5-cenários--solicitações-de-monitor-requisition)
6. [Cenários — Alunos e Histórico Escolar (`Student` / `SchoolRecord`)](#6-cenários--alunos-e-histórico-escolar-student--schoolrecord)
7. [Cenários — Inscrições (`Enrollment`)](#7-cenários--inscrições-enrollment)
8. [Cenários — Seleção de Monitores (`Selection`)](#8-cenários--seleção-de-monitores-selection)
9. [Cenários — Frequência (`Frequency`)](#9-cenários--frequência-frequency)
10. [Cenários — Monitores (`Tutor`)](#10-cenários--monitores-tutor)
11. [Cenários — Atestados (`Certificate`)](#11-cenários--atestados-certificate)
12. [Cenários — Autoavaliação (`SelfEvaluation`)](#12-cenários--autoavaliação-selfevaluation)
13. [Cenários — Avaliação do Docente (`InstructorEvaluation`)](#13-cenários--avaliação-do-docente-instructorevaluation)
14. [Cenários — Modelos de E-mail (`MailTemplate`)](#14-cenários--modelos-de-e-mail-mailtemplate)
15. [Cenários — Disparo de E-mails (`EmailController`)](#15-cenários--disparo-de-e-mails-emailcontroller)
16. [Cenários — Usuários (`User`)](#16-cenários--usuários-user)
17. [Cenários — Relatórios (`Report`)](#17-cenários--relatórios-report)
18. [Cenários — Importação do Banco Antigo removida](#18-cenários--importação-do-banco-antigo-removida-dec-09)
19. [Cenários — Jobs e Filas em Segundo Plano](#19-cenários--jobs-e-filas-em-segundo-plano)
20. [Cenários — Tarefas Agendadas (Kernel)](#20-cenários--tarefas-agendadas-kernel)
21. [Cenários — Comandos do Console](#21-cenários--comandos-do-console)
22. [Cenários — Integração com o Replicado](#22-cenários--integração-com-o-replicado)
23. [Matriz de Rastreabilidade Cenário → Regra](#23-matriz-de-rastreabilidade-cenário--regra)

---

## 1. Convenções, Pré-condições e Dados de Base

### 1.1 Convenções de escrita

- **Formato:** cada cenário é escrito como `CEN-<Módulo>-<NNN>` com `Dado`/`Quando`/`Então`.
- **Níveis de teste:** os cenários podem ser executados como testes funcionais (Feature) no **Laravel 13 com PHP 8.5**, PHPUnit 12 + RefreshDatabase, testes de integração com o Replicado (stub dos models `Student`/`Instructor`/`SchoolClass` que consultam o banco acadêmico) ou testes de contrato ligados ao comportamento do controller.
- **Sinal `[N/D]`:** indica cenário que depende de dados externos do Replicado (stub necessário).
- **Sinal `[INTEGRAÇÃO]`:** cenário que depende de bibliotecas externas (LaraTeX/pdflatex, Python, fila).
- **Sinal `[AGENDADO]`:** cenário que depende do agendador do Kernel.

### 1.2 Dados de base (factories / seeders)

Para todos os cenários, assumir disponíveis:

1. **Papéis (RolesAndPermissionsSeeder):** `Administrador`, `Secretaria`, `Docente`, `Aluno`, `Presidente de Comissão`, `Vice Presidente de Comissão`, `Membro Comissão` com as permissões da [Seção 15 da documentação técnica](#matriz-de-autorização). O papel legado `Monitor` **não existe** no desenho normativo (`DEC-11`); o seeder e as Policies foram limpos (`P1-C01`/`P2-C01`).
2. **Atividades padrão:** `Atendimento a alunos`, `Correção de listas de exercícios`, `Fiscalização de provas`.
3. **Departamentos (Replicado):** ao menos MAC, MAP, MAE, MAT com `codset`, `nomabvset`, `nomset`, `sglund`, `nomund`.
4. **Período letivo padrão:** `year=2026`, `period="1° Semestre"`, `status="Em Andamento"` (`DEC-07B`), `max_enrollments=5`, janelas de datas coerentes:
   - `start_date_requisitions` ≤ hoje ≤ `end_date_requisitions`
   - `start_date_enrollments` ≤ hoje ≤ `end_date_enrollments`
   - `start_date_evaluations` ≤ hoje ≤ `end_date_evaluations` (quando o cenário exigir)
5. **Usuários:** um `Admin`, uma `Secretaria`, um `Docente` instrutor da turma, um aluno `Aluno`, um `Membro Comissão` do mesmo departamento da turma e um `Membro Comissão` de departamento diferente.
6. **Turma:** `SchoolClass` com `codtur`, `coddis`, `nomdis`, `department_id`, no período padrão, com o docente como instrutor, com `ClassSchedule`.
7. **Solicitação de monitor:** `Requisition` do docente para a turma com `requested_number=1`, `priority=1`, com as 3 atividades padrão.
8. **Aluno cadastrado:** `Student` com codpes/nompes/codema; `SchoolRecord` do período enviado.
9. **Inscrição:** `Enrollment` do aluno na turma.
10. **Status canônicos (`P0-C03`):**
    - Período letivo (`SchoolTermStatus`): `Em Preparação`, `Em Andamento`, `Encerrado`.
    - Monitoria (`SelectionStatus`): `Aguardando Confirmação`, `Recusado`, `Ativo`, `Concluído`, `Desligado`.
    - `ScenarioTestCase::createOpenTerm()` cria `Em Andamento` e
      `createClosedTerm()` cria `Encerrado`; `createSelection()` usa `Ativo`.
    - `fromLegacy()` mantém a leitura de `Aberto`/`Fechado`/`Selecionado`/`Concluido`
      durante a transição, e a migration `normalize_legacy_statuses` normaliza os
      dados existentes (`EnumsTest`, `StatusMigrationTest`).

> **Nota (`DEC-07B`):** o Período Letivo opera em **3 estados**: **Em Preparação** (máx. 1), **Em Andamento** (máx. 1) e **Encerrado**. Pode existir 1 Em Preparação e 1 Em Andamento ao mesmo tempo. Os cenários usam **"período vigente"** para o estado correspondente à etapa (Em Preparação/Em Andamento); o vocabulário legado `Aberto`/`Fechado` é aceito apenas como compatibilidade de leitura e é normalizado pela migration.

### 1.3 Estratégia de verificação aprovada (`DEC-21`)

- O subconjunto crítico roda com **fila `database` e agendador reais** (`QueueSchedulerIntegrationTest`), sem `skip` em fluxos P0.
- Análise estática com **Larastan/PHPStan nível 5** no CI com *baseline*: não trava pelo legado, mas impede novos erros 500 por nulos (`phpstan.neon`, `phpstan-baseline.neon`).
- *Factories* preenchidas (`FactoryFulfillmentTest`) e verificação automática de **acessibilidade** (`AccessibilityStaticTest`, `e2e/tests/test_accessibility.py`).
- Testes de regressão obrigatórios: troca de docente na turma, eleito sem inscrição visível na frequência, bloqueio entre departamentos, preservação de estado após 403 e falha do Replicado.
- Listagens grandes (inscritos, monitores, turmas, frequências, atestados, usuários e docentes) devem ser verificadas com **paginação no servidor sempre combinada com busca/filtros no servidor**, localizando registros de todas as páginas (`DEC-18`).
- Os fluxos principais devem observar idioma único `pt-BR`, limites de formulário visíveis/unificados, feedback de sucesso/erro por campo e **WCAG 2.1/2.2 AA** no tema atual (`DEC-22`, `TEC-11`).

### 1.4 Idioma e acessibilidade (`P1-C10`, `DEC-22`/`TEC-11`)

- **Idioma:** locale, fallback e faker em `pt_BR`; `<html lang="pt-BR">`; traduções em `resources/lang/pt_BR`; páginas de erro 403/404/419/429/500/503 em português.
- **Estrutura:** skip-link, `<main>`, `<nav aria-label>`, um `<h1>` por tela, tabelas com `<thead>` e `<th scope>`, modais com `role="dialog"`, `aria-modal` e `aria-labelledby`, botões de ícone com nome acessível.
- **Formulários:** `label for` correspondente, erro real por campo, limite visível (`comments` 1000; PDF 1 MB; datas `dd/mm/aaaa`), mensagem “salvo com sucesso”, trava de duplo envio, `beforeunload` e erro/timeout no polling AJAX.
- **CEN-A11Y-001** — a home autenticada declara `lang="pt-BR"`, expõe skip-link, `<main id="main-content">` e `<nav aria-label="Menu principal">`; as telas principais têm tabelas/modais acessíveis e a validação exibe mensagens reais em português. Verificado por `e2e/tests/test_accessibility.py`.

---

## 2. Cenários — Período Letivo (`SchoolTerm`)

**Fundação implementada (`P0-C03`):** `SchoolTermStatus` é a fonte única dos estados e `SchoolTerm::status_enum` lê tanto o vocabulário canônico quanto o legado. A migration `normalize_legacy_statuses` converteu `Aberto`→`Em Andamento` e `Fechado`→`Encerrado`, com `down()` reversível; `StatusMigrationTest` cobre os dois sentidos.

**Regra de slots implementada (`P0-C07`):** `SchoolTermService` centraliza criação/edição/transição, a migration `school_terms_three_states` cria `status_slot` gerado com `UNIQUE` (1 preparação, 2 andamento, NULL encerrado) e o `store` rejeita `(ano, semestre)` duplicado sem sobrescrever. `ScenarioTestCase` mapeia o vocabulário legado na leitura (`Aberto`→`Em Andamento`, `Fechado`→`Encerrado`) e as fixtures usam apenas os estados canônicos.

### CEN-SCHOOLTERM-001 — Criar segundo período Em Andamento (ou segundo Em Preparação) é bloqueado (`DEC-07B`)
- **Dado** que existe um `SchoolTerm` com `status="Em Andamento"` e outro com `status="Em Preparação"`
- **Quando** o Admin tenta criar um novo período `Em Andamento` (ou um segundo `Em Preparação`)
- **Então** a operação é abortada com aviso
- **E** nenhum novo período é persistido
- **E** o usuário é redirecionado de volta (`back()`)

### CEN-SCHOOLTERM-002 — Criar período Em Preparação (ou Encerrado) com outro Em Andamento é permitido (`DEC-07B`)
- **Dado** um período `Em Andamento`
- **Quando** o Admin cria um novo período com `status="Em Preparação"` (ou `"Encerrado"`)
- **Então** o período é criado com sucesso
- **E** o período Em Andamento é preservado
- **E** existem no máximo 1 Em Preparação e 1 Em Andamento simultâneos

### CEN-SCHOOLTERM-003 — Criar período com início depois do fim é rejeitado pela validação
- **Dado** que não existe outro período `Em Andamento` ou `Em Preparação`
- **Quando** o Admin envia `start_date_requisitions` posterior a `end_date_requisitions` (formato `d/m/Y`)
- **Então** a validação falha com erros de `before` nas datas emparelhadas
- **E** o período não é persistido

### CEN-SCHOOLTERM-004 — Criar período com ano/periodo duplicado é rejeitado (`DEC-07B`)
- **Dado** que existe um período com `year=2026` e `period="1° Semestre"`
- **Quando** o Admin envia novamente `year=2026`, `period="1° Semestre"` no formulário de **criação**
- **Então** a operação é **rejeitada** com mensagem clara (sem sobrescrita silenciosa)
- **E** o período existente permanece inalterado
- **E** qualquer alteração só ocorre pela função **Editar**, com confirmação e registro em auditoria

### CEN-SCHOOLTERM-005 — Validações de formulário de criação
- **Dado** o endpoint `schoolterms.store` como Admin
- **Quando** enviados payloads inválidos:
  - `year` não numérico,
  - `period` fora de `1° Semestre/2° Semestre`,
  - `status` fora de `Em Preparação/Em Andamento/Encerrado`,
  - `max_enrollments` não numérico ou ≤ 0,
  - datas fora do formato `d/m/Y`
- **Então** cada caso retorna erros de validação correspondentes

### CEN-SCHOOLTERM-006 — Enviar edital em PDF válido é armazenado sob a pasta do período
- **Dado** um upload de `public_notice` PDF (≤ 1000KB)
- **Quando** o Admin cria o período 2026/1° Semestre
- **Então** o arquivo é armazenado sob o diretório derivado de `{year}{period[0]}` (ex.: `20261`)
- **E** `public_notice_file_path` é preenchido com o caminho do storage

### CEN-SCHOOLTERM-007 — Edital não-PDF é rejeitado
- **Dado** o upload de `public_notice` com extensão `.txt`
- **Quando** o Admin envia o formulário de criação
- **Então** a validação falha (mime não-PDF)
- **E** o período não é criado

### CEN-SCHOOLTERM-008 — Edital acima de 1000KB é rejeitado
- **Dado** o upload de `public_notice` PDF com mais de 1000KB
- **Quando** o Admin envia o formulário de criação
- **Então** a validação falha
- **E** o período não é criado

### CEN-SCHOOLTERM-009 — Atualizar período para Em Andamento quando outro Em Andamento existe (id diferente) é bloqueado
- **Dado** que existe o período A com `status="Em Andamento"` e o período B com `status="Encerrado"`
- **Quando** o Admin atualiza o período B para `status="Em Andamento"`
- **Então** a operação é abortada com aviso
- **E** o período B permanece `Encerrado`
- **E** o período A permanece o único Em Andamento

### CEN-SCHOOLTERM-010 — Atualizar o próprio período Em Andamento mantendo Em Andamento é permitido
- **Dado** que o período A é `Em Andamento`
- **Quando** o Admin atualiza o próprio período A mantendo `status="Em Andamento"` (o bloqueio exclui a si mesmo do limite de 1 por estado)
- **Então** a atualização é aplicada com sucesso

### CEN-SCHOOLTERM-011 — Atualizar período de Encerrado para Em Andamento quando nenhum outro Em Andamento existe é permitido
- **Dado** que não existe nenhum período `Em Andamento`
- **Quando** o Admin atualiza um período `Encerrado` para `Em Andamento` informando justificativa
- **Então** a atualização é aplicada com sucesso e registrada em `school_term.updated` na auditoria
- **Dado** que a mudança é feita sem justificativa ou por usuário não Admin
- **Então** a transição é bloqueada (`SchoolTermService::assertTransitionAllowed`)

### CEN-SCHOOLTERM-012 — Substituir edital na atualização
- **Dado** um período existente com `public_notice_file_path` antigo
- **Quando** o Admin atualiza o período enviando uma nova `public_notice` (PDF)
- **Então** `public_notice_file_path` passa a apontar para o novo arquivo
- **E** o arquivo antigo é substituído

### CEN-SCHOOLTERM-013 — Atualização sem novo edital mantém o caminho existente
- **Dado** um período existente com edital armazenado
- **Quando** o Admin atualiza o período sem enviar nova `public_notice` (`sometimes`)
- **Então** `public_notice_file_path` permanece inalterado

### CEN-SCHOOLTERM-014 — Baixar edital por link GET público e compartilhável
- **Dado** um período com `public_notice_file_path` existente no storage
- **Quando** um usuário acessa o **link `GET` público e estável pelo identificador do semestre**
- **Então** o arquivo é baixado nomeado como `edital_monitoria_<ano>_<semestre>.pdf`
- **E** o link não aceita `path` e funciona sem sessão autenticada (`DEC-23`)

### CEN-SCHOOLTERM-015 — Baixar edital com id ou arquivo inexistente falha
- **Dado** um período com `public_notice_file_path` que não existe no storage (ou um `id` inexistente)
- **Quando** um usuário acessa o link `GET` do edital
- **Então** a resposta é `404`, sem expor caminho interno de storage

### CEN-SCHOOLTERM-016 — Exclusão bloqueada por histórico e cadastro vazio auditado
- **Dado** um período com turmas/seleções/históricos/cursos vinculados
- **Quando** um usuário com `deletar periodo letivo` acessa `schoolterms.destroy`
- **Então** a exclusão é bloqueada pelo `DeletionGuard` com mensagem de motivo
- **E** nenhum registro é removido
- **Dado** um período vazio
- **Quando** a exclusão é confirmada
- **Então** o período é removido e `record.deleted_empty` é gravado na auditoria

### CEN-SCHOOLTERM-017 — Index lista períodos em ordem decrescente (ano, período)
- **Dado** períodos de anos/períodos variados
- **Quando** um usuário com `visualizar periodo letivo` acessa `schoolterms.index`
- **Então** os períodos são exibidos ordenados por `year` e `period` decrescentes

### CEN-SCHOOLTERM-018 — Acessos sem permissão nas telas de gerenciamento
- **Dado** um usuário sem a permissão respectiva
- **Quando** ele acessa `index` (`visualizar periodo letivo`), `create/store` (`criar periodo letivo`), `edit/update` (`editar periodo letivo`), `destroy` (`deletar periodo letivo`)
- **Então** o acesso é negado (403/redirect) para cada ação sem permissão

### CEN-SCHOOLTERM-019 — Persistência de datas normalizada (mutators)
- **Dado** o envio de datas no formato `d/m/Y`
- **Quando** um período é criado com `start_date_requisitions=01/02/2026` e `end_date_requisitions=28/02/2026`
- **Então** internamente a data de início é armazenada como `startOfDay` (2026-02-01 00:00:00) e a de fim como `endOfDay` (2026-02-28 23:59:59)
- **E** os accessors retornam os valores no formato `d/m/Y`

### CEN-SCHOOLTERM-020 — Auxiliar de período de solicitação (último dia inclusivo)
- **Dado** um período com `start_date_requisitions=01/02/2026` e `end_date_requisitions=28/02/2026`
- **Quando** a hora atual é 15/02/2026
- **Então** `isRequisitionPeriod()` retorna `true`
- **Quando** a hora atual é 28/02/2026 23:59:59 (`America/Sao_Paulo`)
- **Então** `isRequisitionPeriod()` e `getSchoolTermInRequisitionPeriod()` ainda retornam o período
- **Quando** a hora atual é 01/03/2026 00:00:00
- **Então** retornam `false`/`null`

### CEN-SCHOOLTERM-021 — Auxiliar de período de inscrição (último dia inclusivo)
- **Dado** um período com `start_date_enrollments=01/03/2026` e `end_date_enrollments=31/03/2026`
- **Quando** a hora atual é 10/03/2026
- **Então** `isEnrollmentPeriod()` retorna `true`
- **Quando** a hora atual é 31/03/2026 23:59:59
- **Então** `isEnrollmentPeriod()` e `getSchoolTermInEnrollmentPeriod()` ainda retornam o período
- **Quando** a hora atual é 01/04/2026 00:00:00
- **Então** retornam `false`/`null`

### CEN-SCHOOLTERM-022 — Auxiliar de período de avaliação (último dia inclusivo)
- **Dado** um período com `start_date_evaluations=01/07/2026` e `end_date_evaluations=31/07/2026`
- **Quando** a hora atual é 15/07/2026
- **Então** `isInEvaluationPeriod()` (instância) retorna `true`
- **Quando** a hora atual é 31/07/2026 23:59:59
- **Então** instância e `isEvaluationPeriod()` estático retornam `true`
- **Quando** a hora atual é 01/08/2026 00:00:00
- **Então** retornam `false`

---

## 3. Cenários — Turmas (`SchoolClass`)

### CEN-SCHOOLCLASS-001 — Store de nova turma cria a turma, instrutores e horários
- **Dado** um período de solicitação ativo e dados do Replicado para `codtur` e `coddis` ainda não existentes localmente
- **Quando** um usuário com `criar turma` envia `schoolclasses.store` com `codtur`, `coddis`, `nomdis`, `department_id`, `instrutores.*.codpes` e `horarios.*`
- **Então** uma `SchoolClass` é criada com a chave única `(codtur, coddis)`
- **E** os instrutores são criados via `Instructor::firstOrCreate(getFromReplicadoByCodpes)` e anexados ao pivô `instructor_school_class`
- **E** os horários são criados e anexados ao pivô `class_schedule_school_class`

### CEN-SCHOOLCLASS-002 — Store de turma duplicada sem instrutores anexa instrutores e horários
- **Dado** uma `SchoolClass` existente com `(codtur, coddis)` que ainda não possui instrutores
- **Quando** o usuário envia `schoolclasses.store` para a mesma chave com instrutores e horários
- **Então** a turma não é duplicada
- **E** os instrutores são anexados
- **E** os horários são anexados
- **E** a turma é atualizada

### CEN-SCHOOLCLASS-003 — Store de turma duplicada com instrutores exibe aviso
- **Dado** uma `SchoolClass` existente com `(codtur, coddis)` com instrutores já anexados
- **Quando** o usuário envia `schoolclasses.store` para a mesma chave
- **Então** a operação é abortada com o aviso "já cadastrada"
- **E** nenhuma alteração é feita

### CEN-SCHOOLCLASS-004 — Validações do formulário de criação de turma
- **Dado** o endpoint `schoolclasses.store` como usuário com `criar turma`
- **Quando** enviados payloads inválidos (campos obrigatórios ausentes: `coddis`, `nomdis`, `tiptur`; `codtur` não numérico; `dtainitur`/`dtafimtur` fora de `d/m/Y` ou com início após fim; `horarios.*.diasmnocp` fora de `seg,ter,qua,qui,sex,sab,dom`; `horent`/`horsai` fora de `H:i` ou invertidos; `instrutores.*.codpes` não numérico)
- **Então** cada caso retorna erros de validação correspondentes
- **Dado** um `Docente` tentando criar turma com `department_id` de outro departamento
- **Quando** ele envia `schoolclasses.store`
- **Então** a operação é negada (Docente só cria turma no próprio departamento — `DEC-11`)

### CEN-SCHOOLCLASS-005 — Update desanexa e reanexa instrutores e horários (Secretaria/Admin)
- **Dado** uma turma com instrutores e horários existentes
- **Quando** um usuário `Secretaria`/`Admin` com `editar turma` atualiza a turma com um novo conjunto de instrutores (resolvidos via `Pessoa::obterNome`) e horários
- **Então** os pivôs anteriores são desanexados
- **E** os novos instrutores e horários são anexados
- **E** os campos da turma são atualizados
- **Dado** um `Docente`
- **Quando** ele tenta alterar a lista de professores da turma
- **Então** a operação é negada; a alteração é exclusiva da Secretaria/Admin ou da sincronização do Replicado (`DEC-11`)
- **Implementado (`P1-C02`):** o `update` só desanexa/reanexa instrutores para Secretaria/Admin; Docente que tenta alterar a lista recebe 403.

### CEN-SCHOOLCLASS-006 — Update omite campos imutáveis na validação
- **Dado** a atualização de uma turma existente
- **Quando** o formulário `Update` é enviado
- **Então** campos como `codtur`, `coddis`, `nomdis`, `periodoId` e `department_id` não são exigidos pela validação (omissão deliberada)

### CEN-SCHOOLCLASS-007 — Destroy bloqueia histórico e exclui turma vazia
- **Dado** uma turma com inscrições, solicitações, seleções ou frequências
- **Quando** o usuário com `deletar turma` acessa `schoolclasses.destroy`
- **Então** a exclusão é bloqueada pelo `DeletionGuard` (sem cascata destrutiva)
- **Dado** uma turma sem histórico
- **Quando** a exclusão é confirmada
- **Então** os pivôs `instructor_school_class` e `class_schedule_school_class` são removidos
- **E** a `SchoolClass` é excluída com `record.deleted_empty` na auditoria

### CEN-SCHOOLCLASS-008 — Importação de turmas sempre em fila (`DEC-18`)
- **Dado** um usuário com `importar turmas do replicado`
- **Quando** ele acessa `schoolclasses.import`
- **Então** o job `ProcessGetSchoolClassesFromReplicado` é despachado para a fila, independentemente de `IS_SUPERVISOR_CONFIG`
- **E** a página responde imediatamente sem aguardar a importação
- **E** falhas de enfileiramento/processamento exibem erro explícito, sem travamento silencioso

### CEN-SCHOOLCLASS-009 — Importação em fila é aditiva e única para docentes
- **Dado** uma turma com docentes vinculados manualmente pela Secretaria
- **Quando** o job `ProcessGetSchoolClassesFromReplicado` executa
- **Então** docentes vindos do Replicado são adicionados com `syncWithoutDetaching`
- **E** nenhum docente vinculado manualmente é removido
- **E** horários e demais dados da turma são sincronizados
- **E** o job é `ShouldBeUnique` por `school_term_id` (`$tries=1`, `timeout=3600`)
- **E** lista vazia conclui em 100% sem divisão por zero; falhas reais são registradas em `failed()`

### CEN-SCHOOLCLASS-010 — Index com escopo de papel: Docente vê apenas as próprias turmas
- **Dado** turmas T1 (do docente) e T2 (de outro docente) no período selecionado
- **Quando** o `Docente` acessa `schoolclasses.index`
- **Então** apenas T1 aparece na listagem

### CEN-SCHOOLCLASS-011 — Index com escopo de papel: Membro de Comissão vê apenas turmas do departamento
- **Dado** turmas no departamento MAC (do membro) e no departamento MAT
- **Quando** o `Membro Comissão` (que não é Secretaria) acessa `schoolclasses.index`
- **Então** apenas as turmas do departamento MAC aparecem

### CEN-SCHOOLCLASS-012 — Index sem escopo: Secretaria e Admin veem todas as turmas
- **Dado** turmas em múltiplos departamentos
- **Quando** `Secretaria` ou `Admin` acessa `schoolclasses.index`
- **Então** todas as turmas do período são listadas

### CEN-SCHOOLCLASS-013 — Index seleciona período da etapa via SchoolTermLocator
- **Dado** um período Em Andamento (ou Em Preparação) existente
- **Quando** `schoolclasses.index` é acessado sem `periodoId`
- **Então** `SchoolTermLocator::forStage('turmas')` seleciona Em Preparação e, na ausência, Em Andamento
- **Dado** que não há período Em Preparação/Em Andamento, mas há períodos antigos
- **Quando** `schoolclasses.index` é acessado sem `periodoId`
- **Então** o período mais recente é selecionado

### CEN-SCHOOLCLASS-014 — Busca de turmas por coddis
- **Dado** turmas com códigos distintos no período
- **Quando** o usuário com `visualizar turma` busca por um `coddis`
- **Então** apenas as turmas cujo código corresponde ao filtro são exibidas

### CEN-SCHOOLCLASS-015 — View de inscrições e de monitores eleitos
- **Dado** uma turma com inscrições e com seleções
- **Quando** um usuário com `visualizar inscrição` acessa `schoolclasses.enrollments`
- **Então** a view de inscrições da turma é renderizada
- **Quando** um Docente com `registrar frequencia` e vínculo atual com a turma acessa `schoolclasses.electedTutors`
- **Então** a view de monitores eleitos da turma é renderizada
- **Quando** um Docente de outra turma (ou Aluno) tenta acessar
- **Então** recebe `403`; turma inexistente retorna `404` (`P1-C01`, `InternalEndpointsSecurityTest`)

### CEN-SCHOOLCLASS-016 — Formulário de criação popula departamentos do Replicado
- **Dado** departamentos disponíveis no Replicado para a unidade `env('UNIDADE')`
- **Quando** o usuário com `criar turma` acessa `schoolclasses.create`
- **Então** `Department::getFromReplicadoByInstitute(env('UNIDADE'))` popula a seleção de departamentos

---

## 4. Cenários — Docentes (`Instructor`)

### CEN-INSTRUCTOR-001 — Busca JSON por codpes retorna DTO mínimo de docente
- **Dado** um usuário com `visualizar docente`
- **Quando** o endpoint `/instructors?codpes=` consulta um `codpes` com vínculo Docente
- **Então** a resposta JSON é exatamente `{codpes, nompes}`
- **E** o vínculo verificado é `tipfnc='Docente'`
- **Dado** um usuário **sem** `visualizar docente` (ex.: Aluno/Docente)
- **Quando** ele chama o mesmo endpoint
- **Então** recebe `403` **antes** de qualquer consulta ao Replicado (`P1-C01`, `TEC-08`)

### CEN-INSTRUCTOR-002 — Busca JSON por codpes sem vínculo docente retorna DTO nulo
- **Dado** um `codpes` sem vínculo Docente no Replicado
- **Quando** o endpoint é consultado por usuário autorizado
- **Então** a resposta JSON é `{codpes, nompes: null}` (sem dados brutos)

### CEN-INSTRUCTOR-003 — Index lista docentes ordenados pela quantidade de solicitações
- **Dado** docentes com diferentes `SUM(requisitions.requested_number)` e docentes sem solicitações
- **Quando** um usuário com `visualizar docente` acessa `instructors.index`
- **Então** os docentes com solicitações são listados primeiro, em ordem decrescente de quantidade solicitada
- **E** os docentes sem solicitações aparecem mesclados na listagem

### CEN-INSTRUCTOR-004 — View de solicitações do docente
- **Dado** um docente com solicitações
- **Quando** um usuário com `visualizar docente` acessa `instructors.requisitions`
- **Então** a view `instructors.requisitions` é renderizada com as solicitações do docente

### CEN-INSTRUCTOR-005 — Busca por codpes
- **Dado** docentes com códigos distintos
- **Quando** o usuário com `visualizar docente` busca por um `codpes`
- **Então** apenas o docente correspondente é exibido

### CEN-INSTRUCTOR-006 — Métodos CRUD sem uso removidos e destroy protegido
- **Dado** o controller `InstructorController`
- **Quando** são verificadas as rotas `create/store/show/edit/update`
- **Então** elas não existem (foram removidas no `P2-C01`/`DEC-23`)
- **Quando** um usuário sem `deletar docente` tenta `destroy`
- **Então** o acesso é negado (403)
- **Quando** um Admin exclui docente com solicitações/monitorias, o `DeletionGuard` bloqueia; docente vazio é excluído com auditoria

---

## 5. Cenários — Solicitações de Monitor (`Requisition`)

### CEN-REQUISITION-001 — Acesso ao index por papel (Docente/Membro/Secretaria/Admin)
- **Dado** um usuário autenticado sem `Docente`, `Membro Comissão`, `Secretaria`/`Admin`
- **Quando** ele acessa `requisitions.index`
- **Então** o acesso é negado
- **Dado** `Secretaria`/`Admin` com `gerenciar solicitação de monitor`
- **Quando** acessa o index
- **Então** vê as turmas/solicitações de **todos** os departamentos no período selecionado (`P1-C02`)
- **E** o `Membro Comissão` vê apenas o próprio departamento e o `Docente` apenas as turmas que ministra

### CEN-REQUISITION-002 — Index com período de solicitação inativo redireciona com aviso
- **Dado** um período vigente cuja janela de solicitação já encerrou (`isRequisitionPeriod() == false`)
- **Quando** um `Docente` acessa `requisitions.index`
- **Então** ele é redirecionado com aviso informando que o período de solicitação não está ativo

### CEN-REQUISITION-003 — Index sem período vigente na etapa de solicitação redireciona com aviso
- **Dado** que não existe período vigente (`Em Preparação` ou `Em Andamento`) na etapa de solicitação (`DEC-07B`)
- **Quando** um `Docente` acessa `requisitions.index`
- **Então** ele é redirecionado com aviso

### CEN-REQUISITION-004 — Index com período vigente divergente do período de solicitação avisa a secretaria
- **Dado** que o período vigente é 2026/1° e o período em janela de solicitação é 2026/2°
- **Quando** um `Docente` acessa `requisitions.index`
- **Então** é exibido o aviso "favor informar a secretaria de monitoria"
- **E** o acesso é bloqueado

### CEN-REQUISITION-005 — Index lista as turmas do docente no período de solicitação
- **Dado** um `Docente` instrutor das turmas T1 e T2, e um segundo docente instrutor de T3
- **Quando** o primeiro docente acessa `requisitions.index` com a janela de solicitação ativa e o período vigente idêntico ao de solicitação
- **Então** apenas T1 e T2 são listadas para solicitação

### CEN-REQUISITION-006 — Create exige ser instrutor da turma
- **Dado** uma turma T2 cujo instrutor é outro docente
- **Quando** o `Docente` autenticado tenta criar solicitação para T2
- **Então** a guarda `isInstructor(codpes do usuário)` falha
- **E** o acesso é negado

### CEN-REQUISITION-007 — Create exige que a turma esteja no período de solicitação
- **Dado** uma turma fora do período de solicitação (período antigo ou janela encerrada)
- **Quando** o `Docente` instrutor da turma tenta criar solicitação
- **Então** o acesso é negado

### CEN-REQUISITION-008 — Store cria solicitação com instrutor do usuário autenticado
- **Dado** um `Docente` autenticado e uma turma própria no período de solicitação
- **Quando** ele envia `requisitions.store` com `school_class_id`, `requested_number`, `priority`, `activities`, `recommendations` e `scholarships`
- **Então** uma `Requisition` é criada com `instructor_id` correspondente ao instrutor do usuário autenticado
- **E** `requested_number` e `priority` são persistidos conforme enviado
- **E** `comments` é persistido se informado
- **E** o `store` revalida o vínculo docente com a turma e a janela de solicitação aberta (`TEC-03`), não apenas o `create`
- **E** a escrita ocorre em `DB::transaction` somente após as guardas (`P0-C09`) — 403 não cria solicitação (`WriteOrderTest`)
- **Dado** um `Docente` que não é instrutor da turma (ou fora da janela)
- **Quando** ele envia `requisitions.store`
- **Então** a operação é negada

### CEN-REQUISITION-009 — Store anexa atividades padrão
- **Dado** o envio de `activities` com as atividades `Atendimento a alunos` e `Correção de listas de exercícios`
- **Quando** `requisitions.store` é executado com sucesso
- **Então** as atividades são criadas via `Activity::firstOrCreate` (sem duplicação)
- **E** os registros estão ligados à solicitação pelo pivô `activity_requisition`

### CEN-REQUISITION-010 — Store cria recomendações atualizando/criando alunos do Replicado
- **Dado** recomendações com `codpes` de alunos no Replicado
- **Quando** `requisitions.store` é executado com sucesso
- **Então** alunos são criados/atualizados a partir do Replicado (`Student::getFromReplicadoByCodpes`)
- **E** registros de `Recommendation` são criados ligando aluno + solicitação

### CEN-REQUISITION-011 — Store anexa bolsas externas
- **Dado** o envio de `scholarships` com IDs existentes na tabela `scholarships`
- **Quando** `requisitions.store` é executado com sucesso
- **Então** as bolsas são anexadas via morfismo `model_has_scholarships`

### CEN-REQUISITION-012 — Validação do formulário de criação/edição
- **Dado** o endpoint `requisitions.store`/`update` como `Docente`
- **Quando** enviados payloads inválidos: `school_class_id` não numérico, `requested_number` não numérico ou ≤ 0, `priority` fora de `1,2,3`, `recommendations.*.codpes` não numérico, `activities.*` fora das 3 atividades padrão, `scholarships.*` inexistente
- **Então** cada caso retorna erros de validação correspondentes

### CEN-REQUISITION-013 — Update substitui atividades
- **Dado** uma solicitação existente com atividades A1 e A2
- **Quando** o docente envia `requisitions.update` com apenas A3
- **Então** A1 e A2 são desanexadas
- **E** A3 é anexada (firstOrCreate)
- **E** a solicitação é atualizada

### CEN-REQUISITION-014 — Update exclui e recria recomendações
- **Dado** uma solicitação com recomendações R1 e R2
- **Quando** o docente envia `requisitions.update` com apenas a recomendação R3 (`codpes` novo)
- **Então** R1 e R2 são excluídas
- **E** R3 é criada
- **E** alunos do Replicado são sincronizados para cada novo `codpes`

### CEN-REQUISITION-015 — Update ressincroniza bolsas
- **Dado** uma solicitação com as bolsas B1 e B2 anexadas
- **Quando** o docente envia `requisitions.update` com apenas B1
- **Então** B2 é desanexada e B1 permanece anexada

### CEN-REQUISITION-016 — Edit exige turma própria (Docente) e permite autonomia da Secretaria
- **Dado** uma solicitação cuja turma não pertence ao docente autenticado (ou fora da janela de solicitação)
- **Quando** o docente tenta acessar `requisitions.edit`
- **Então** o acesso é negado
- **Dado** um usuário `Secretaria`/`Admin`
- **Quando** ele edita (`RequisitionManagementService@update`) ou transfere o docente responsável (`PATCH .../transfer`)
- **Então** a operação é permitida inclusive fora da janela de solicitação, em transação, com `requisition.changed` na auditoria (`DEC-12B`, `P1-C02`)
- **Dado** um novo docente de outro departamento (e que não ministra a turma)
- **Quando** a transferência é tentada
- **Então** é rejeitada com aviso; a turma permanece vinculada e o histórico preservado
- **Verificação:** `SecretaryRequisitionManagementTest`.

### CEN-REQUISITION-017 — Exclusão de solicitação com DeletionGuard (`DEC-12B`)
- **Dado** uma solicitação sem seleções ou recomendações vinculadas
- **Quando** um usuário com `deletar solicitação de monitor` confirma a exclusão
- **Então** a solicitação é excluída e `record.deleted_empty` é registrado na auditoria
- **Dado** uma solicitação com monitorias ou recomendações
- **Quando** a exclusão é tentada
- **Então** a operação é bloqueada com o motivo exibido (`DEC-05`; `RequisitionManagementService@delete` + `DeletionGuard`)
- **Dado** que existe monitoria vinculada
- **Então** a interface orienta usar `Preterir`/`Desligar` no menu Monitores (`P1-C02`)

### CEN-REQUISITION-018 — Assinatura de instrutor correta na criação
- **Dado** um usuário `Docente` cujo registro de `Instructor` existe
- **Quando** `requisitions.store` é executado
- **Então** `instructor_id` é definido a partir do instrutor do usuário autenticado (nunca do valor enviado)

---

## 6. Cenários — Alunos e Histórico Escolar (`Student` / `SchoolRecord`)

### CEN-STUDENT-001 — Busca JSON por codpes retorna dados do aluno do Replicado [N/D]
- **Dado** um `codpes` de aluno válido no Replicado
- **Quando** o endpoint consulta `Student::getFromReplicadoByCodpes`
- **Então** a resposta JSON contém os dados do aluno
- **E** não expõe telefone pessoal nem a consulta de sexo (`sexpes`), mantendo apenas o e-mail institucional quando necessário (`DEC-16`)

### CEN-STUDENT-002 — Busca JSON por codpes inexistente retorna vazio [N/D]
- **Dado** um `codpes` não encontrado no Replicado
- **Quando** o endpoint é consultado
- **Então** a resposta JSON é `""`

### CEN-STUDENT-003 — Busca JSON por nompes retorna somente pessoas com vínculo Aluno [N/D]
- **Dado** uma busca por `nompes`
- **Quando** o endpoint consulta `Student::getFromReplicadoByNompes`
- **Então** apenas pessoas com vínculo `Aluno` (ALUNOGR/ALUNOPOS/ALUNOPOSESP) são retornadas
- **Quando** a busca não encontra nenhum aluno
- **Então** a resposta JSON é `""`

### CEN-STUDENT-004 — Métodos CRUD sem uso removidos e destroy protegido
- **Dado** o controller `StudentController`
- **Quando** são verificadas as rotas `create/store/show/edit/update`
- **Então** elas não existem (foram removidas no `P2-C01`/`DEC-23`)
- **E** a busca JSON retorna DTO mínimo `{codpes, nompes}`
- **Quando** o Aluno tenta `destroy`
- **Então** o acesso é negado (403)
- **Quando** Admin/Secretaria exclui aluno vazio, o `DeletionGuard` permite com auditoria; aluno com histórico é bloqueado

### CEN-SCHOOLRECORD-001 — Create exige Aluno no período de inscrições
- **Dado** um usuário sem papel `Aluno` (ou fora do período de inscrições)
- **Quando** ele acessa `schoolRecords.create`
- **Então** o acesso é negado

### CEN-SCHOOLRECORD-002 — Store persiste o histórico e redireciona para inscrições
- **Dado** um `Aluno` autenticado no período de inscrições
- **Quando** ele envia um PDF válido em `schoolRecords.store`
- **Então** o arquivo é armazenado sob `{year}{period[0]}` (ex.: `20261`)
- **E** um `SchoolRecord` é criado para o período de inscrições + aluno autenticado
- **E** o usuário é redirecionado para as inscrições

### CEN-SCHOOLRECORD-003 — Validação: arquivo obrigatório, PDF, ≤ 1000KB
- **Dado** o endpoint `schoolRecords.store` como `Aluno` no período de inscrições
- **Quando** enviado sem arquivo, com arquivo não-PDF, ou com mais de 1000KB
- **Então** a validação falha nos três casos

### CEN-SCHOOLRECORD-004 — Update substitui o arquivo no lugar
- **Dado** um `SchoolRecord` existente do aluno no período
- **Quando** o aluno envia um novo PDF em `schoolRecords.update`
- **Então** `file_path` é substituído pelo novo caminho
- **E** nenhum registro duplicado é criado

### CEN-SCHOOLRECORD-005 — Download valida existência do arquivo no storage
- **Dado** um `SchoolRecord` com `file_path` que existe no storage
- **Quando** um usuário com `baixar histórico escolar` acessa `schoolRecords.download`
- **Então** o arquivo é baixado com o nome `{primeirosegmentodocaminho}.pdf`
- **E** Membro Comissão só baixa histórico de aluno inscrito em turma do próprio departamento; Presidente, Vice, Secretaria e Admin têm acesso global (`DEC-16`)
- **Dado** um `SchoolRecord` cujo `file_path` não existe no storage
- **Quando** o download é solicitado
- **Então** a regra `StorageFileExists` falha com a mensagem "O arquivo não foi encontrado no servidor. Entrar em contato com o administrador da pagina."

### CEN-SCHOOLRECORD-006 — Métodos CRUD sem uso foram removidos
- **Dado** o controller `SchoolRecordController`
- **Quando** são acessados `index/show/edit/destroy`
- **Então** as rotas são rejeitadas (404/405), não há 200 sem efeito e o histórico é preservado

### CEN-SCHOOLRECORD-007 — Versionamento do histórico por aluno e período
- **Dado** um aluno com versão vigente de `SchoolRecord` para o período
- **Quando** um novo upload é feito na mesma combinação (aluno, período de inscrições)
- **Então** uma nova versão vigente é criada, exatamente uma fica `is_current` e as anteriores são preservadas sem reescrita

---

## 7. Cenários — Inscrições (`Enrollment`)

### CEN-ENROLLMENT-001 — Index exige papel Aluno
- **Dado** um usuário autenticado sem o papel `Aluno`
- **Quando** ele acessa `enrollments.index`
- **Então** o acesso é negado

### CEN-ENROLLMENT-002 — Index fora do período de inscrições redireciona com aviso
- **Dado** um `Aluno` autenticado e um período vigente cuja janela de inscrições encerrou
- **Quando** ele acessa `enrollments.index`
- **Então** ele é redirecionado com aviso

### CEN-ENROLLMENT-003 — Index sem período vigente ou com período vigente divergente do de inscrições
- **Dado** que não existe período vigente, ou o período vigente difere do período em janela de inscrições
- **Quando** um `Aluno` acessa `enrollments.index`
- **Então** o acesso é bloqueado com aviso ("favor informar a secretaria de monitoria" no caso de divergência)

### CEN-ENROLLMENT-004 — Index redireciona para envio do histórico quando não enviado
- **Dado** um `Aluno` autenticado no período de inscrições com período vigente coerente
- **E** que o aluno ainda não possui `SchoolRecord` para o período vigente
- **Quando** ele acessa `enrollments.index`
- **Então** ele é redirecionado para `schoolRecords.create`

### CEN-ENROLLMENT-005 — Index lista turmas inscritas primeiro e depois as demais
- **Dado** um `Aluno` já inscrito na turma T1 (coddis A) e não inscrito nas turmas T2/T3 de outras disciplinas no período de inscrições
- **Quando** ele acessa `enrollments.index` com histórico enviado
- **Então** T1 (já inscrita) aparece primeiro
- **E** T2/T3 (não inscritas) aparecem depois, ordenadas por `coddis`

### CEN-ENROLLMENT-006 — Guarda de máximo de inscrições
- **Dado** um período com `max_enrollments=2`
- **E** um `Aluno` já inscrito em 2 `coddis` distintas nas turmas do período
- **Quando** ele tenta acessar `enrollments.create`
- **Então** é exibido o aviso "excedeu o número máximo de inscrições"
- **E** a criação é bloqueada
- **E** a mesma guarda por `coddis` é revalidada em `enrollments.store` (`TEC-03`), não apenas na tela

### CEN-ENROLLMENT-007 — Guarda de máximo respeitada no limite
- **Dado** um período com `max_enrollments=2`
- **E** um `Aluno` inscrito em apenas 1 `coddis`
- **Quando** ele acessa `enrollments.create`
- **Então** o acesso é permitido (contagem < máximo)

### CEN-ENROLLMENT-008 — Store inscreve em todas as turmas da mesma coddis
- **Dado** um período de inscrições com três turmas T1, T2, T3 da mesma `coddis` "MAC0110"
- **Quando** o `Aluno` envia `enrollments.store` para T1
- **Então** uma `Enrollment` é criada para T1, T2 e T3
- **E** `student_id` é o aluno do usuário autenticado
- **E** as bolsas são anexadas a cada inscrição criada
- **E** o `store` revalida o limite por `coddis` e a existência do histórico escolar, não apenas o `create` (`TEC-03`)
- **Dado** um aluno sem `SchoolRecord` no período
- **Quando** ele envia `enrollments.store`
- **Então** a operação é negada

### CEN-ENROLLMENT-009 — Store persiste preferências e observações
- **Dado** um `Aluno` autenticado no período de inscrições
- **Quando** ele envia `enrollments.store` com `voluntario`, `disponibilidade_diurno`, `disponibilidade_noturno`, `preferencia_horario` e `observacoes`
- **Então** todos os campos são persistidos nas inscrições criadas

### CEN-ENROLLMENT-010 — Validação do formulário de criação
- **Dado** o endpoint `enrollments.store` como `Aluno` no período de inscrições
- **Quando** enviado payload inválido: `school_class_id` não numérico, `preferencia_horario` ausente, `observacoes` > 65500 caracteres, `scholarships.*` inexistente
- **Então** a validação falha nos casos correspondentes

### CEN-ENROLLMENT-011 — Update propaga para todas as inscrições da mesma coddis
- **Dado** um `Aluno` inscrito nas turmas T1, T2, T3 da mesma `coddis` no período
- **Quando** ele envia `enrollments.update` para a inscrição de T1 alterando `voluntario=false` e disponibilidades
- **Então** todas as inscrições do mesmo aluno + coddis no período são atualizadas
- **E** as bolsas de cada inscrição são ressincronizadas conforme o payload

### CEN-ENROLLMENT-012 — Update normaliza booleanos
- **Dado** o envio de `voluntario`/`disponibilidade_*` como strings `"0"`/`"1"` ou valores ausentes
- **Quando** `enrollments.update` é executado
- **Então** os valores são normalizados para booleanos antes da persistência

### CEN-ENROLLMENT-013 — Delete bloqueado quando há seleção na disciplina
- **Dado** um `Aluno` selecionado (possui `Selection`) em uma das turmas da sua `coddis` no período
- **Quando** ele tenta excluir sua inscrição
- **Então** a exclusão é bloqueada com a mensagem para contatar a comissão ("você foi selecionado... comunique a comissão")
- **E** nenhuma inscrição é removida

### CEN-ENROLLMENT-014 — Delete exclui todas as inscrições da mesma coddis
- **Dado** um `Aluno` inscrito nas turmas T1, T2 da mesma `coddis`, sem nenhuma `Selection` associada
- **Quando** ele exclui a inscrição de T1
- **Então** as inscrições de T1 e T2 são excluídas (conjunto como unidade)

### CEN-ENROLLMENT-015 — showAll lista inscritos conforme o escopo de papel
- **Dado** um período com inscrições de alunos em MAC e MAT
- **Quando** um usuário com `visualizar todos inscritos` acessa `enrollments.showAll`
- **Então** os alunos são listados em ordem alfabética de nome
- **E** Membro Comissão vê apenas alunos com inscrição no próprio departamento
- **E** Presidente, Vice, Secretaria e Administrador mantêm a visão global (`DEC-16`)
- **E** a listagem não exibe telefone pessoal

### CEN-ENROLLMENT-016 — ShowAll sem permissão é negado
- **Dado** um usuário sem a permissão `visualizar todos inscritos`
- **Quando** ele acessa `enrollments.showAll`
- **Então** o acesso é negado

### CEN-PRIVACY-001 — Minimização de dados nos modelos e listagens (`DEC-16`)
- **Dado** o código e as telas do sistema
- **Quando** são inspecionados `Student`, `Instructor`, listagens e mensagens
- **Então** não há `getSexo`/`sexpes`, nem telefone pessoal exibido
- **E** `getPronounTreatment()` retorna tratamento neutro sem consultar o Replicado
- **E** o relatório interno em PDF não expõe e-mails (`P1-C07`)

### CEN-PRIVACY-002 — Aviso nos cinco campos livres
- **Dado** os campos `enrollments.observacoes`, `requisitions.comments`, `self_evaluations.secondary_activity`, `self_evaluations.comments` e `instructor_evaluations.comments`
- **Quando** os formulários são exibidos
- **Então** cada campo mostra "Evite inserir dados médicos ou informações pessoais sensíveis"

### CEN-PRIVACY-003 — Página de privacidade e cabeçalhos
- **Dado** um visitante ou usuário autenticado
- **Quando** `/privacidade` é acessado
- **Então** a página informa finalidade, acesso, minimização, retenção e canal do titular
- **E** respostas autenticadas com dados pessoais enviam `Permissions-Policy` e `Cache-Control: no-store`
- **E** o relatório CSP remove `userinfo` das URLs

### CEN-PERF-001 — Paginação com busca no servidor em todas as listagens (`DEC-18`)
- **Dado** inscritos, monitores, turmas, atestados, usuários e inscrições por turma
- **Quando** a listagem é acessada com `search` e `page`
- **Então** o controller devolve `LengthAwarePaginator` e o filtro roda no banco
- **E** a busca encontra registros fora da página 1 e os links preservam o filtro

### CEN-PERF-002 — Índices aditivos sem duplicar uniques
- **Dado** o banco MariaDB migrado
- **Então** existem índices para ordenação/filtros (`students.nompes`, pivôs, `queue_monitor`, frequências etc.)
- **E** `self_evaluations.selection_id`, `instructor_evaluations.selection_id`, `courses(student_id, schoolterm_id)` e `users.codpes` permanecem únicos e sem duplicação

### CEN-PERF-003 — N+1 removido nas listagens
- **Dado** uma listagem com vários alunos/monitores
- **Quando** a página é renderizada
- **Então** o número de consultas não cresce linearmente por linha (`QueryBudgetTest`)
- **E** `sort()`/`sortBy()` de coleção foram substituídos por ordenação SQL e `with`/`withCount`

---

## 8. Cenários — Seleção de Monitores (`Selection`)

### CEN-SELECTION-001 — Index exige período da etapa e permissão Selecionar monitor
- **Dado** que não existe período Em Preparação nem Em Andamento
- **Quando** um usuário com `Selecionar monitor` acessa `selections.index`
- **Então** o acesso é bloqueado (período da etapa exigido)
- **Dado** um período apenas Em Preparação
- **Quando** o usuário acessa `selections.index`
- **Então** a tela abre normalmente (a etapa de seleção aceita Em Preparação, sem singleton global)
- **Dado** um usuário sem a permissão `Selecionar monitor`
- **Quando** ele acessa `selections.index` com período válido
- **Então** o acesso é negado

### CEN-SELECTION-002 — Index da Secretaria/Admin/Presidente lista solicitações de todas as turmas do período vigente
- **Dado** solicitações de turmas em múltiplos departamentos no período vigente
- **Quando** `Secretaria`, `Administrador` ou `Presidente` acessa `selections.index`
- **Então** todas as solicitações das turmas do período vigente são listadas
- **E** a listagem é ordenada por departamento
- **E** o `Vice-Presidente` **não** acessa `selections.index` (não possui `Selecionar monitor`), embora visualize inscritos/históricos de todos os departamentos pelas telas próprias (`DEC-11`, `DEC-16`); apenas o Presidente seleciona em todos os departamentos
- **Verificação (`P1-C01`)**: `tests/Feature/Security/PermissionMatrixTest.php` prova os escopos `global`/`departamento`; `SelectionScenarioTest::test_cen_selection_002/003/008/013` e `test_selections.py` cobrem a listagem e a eleição por papel.

### CEN-SELECTION-003 — Index do Membro Comissão lista apenas o próprio departamento
- **Dado** solicitações nos departamentos MAC (do membro) e MAT
- **Quando** o `Membro Comissão` acessa `selections.index`
- **Então** apenas as solicitações do departamento MAC são listadas

### CEN-SELECTION-004 — Eleição cria Aguardando Confirmação e proíbe re-seleção destrutiva (`DEC-03`)
- **Dado** uma inscrição sem monitoria vigente
- **Quando** `selections.store` é chamado com `enrollment_id`
- **Então** a seleção é criada com `sitatl="Selecionado"` (Aguardando Confirmação), `codpescad` = usuário atuante
- **E** **nenhuma frequência** é criada nesse momento
- **Dado** uma monitoria já `Ativo` com frequências/avaliações
- **Quando** alguém tenta "eleger novamente" por cima
- **Então** a operação é **bloqueada**, preservando o histórico
- **E** a única saída de uma monitoria ativa é **Desligar** (com motivo e data)
- **Dado** um monitor `Desligado` que assume outra turma no mesmo semestre
- **Quando** a comissão o elege na nova turma
- **Então** é criado um **novo registro** de monitoria, mantendo o desligamento anterior intacto no histórico
- **Dado** um `Membro Comissão` de outro departamento tentando eleger, ou uma falha de pré-condição (aluno já eleito em outra turma)
- **Quando** `selections.store` é chamado
- **Então** nada é escrito nem apagado: a seleção/frequências anteriores permanecem e nenhum `Course` é criado (`WriteOrderTest`, `P0-C09`)
- **[P0-C12 — DEC-03]:** re-selecionar monitoria vigente (mesma turma ou outra do período) é **bloqueado** sem apagar seleção/frequências/avaliações; reeleição só ocorre após `Desligado`/`Recusado`, como **novo registro** (`SelectionLifecycleScenarioTest`).

### CEN-SELECTION-005 — Store preenche student, school_class, school_term e requisition corretamente
- **Dado** uma inscrição válida de um aluno na turma com solicitação
- **Quando** `selections.store` é executado com sucesso
- **Então** a seleção criada liga `student_id`, `school_class_id`, `school_term_id` (da turma) e `requisition_id`
- **E** em turma multi-docente a `requisition_id` é resolvida explicitamente (`RequisitionResolver`), respeitando `requisition_id` explícito, a solicitação do próprio docente ator ou a de maior prioridade (`SelectionConfirmationScenarioTest`)

### CEN-SELECTION-006 — Store repopula o curso do aluno no período [N/D]
- **Dado** um aluno com inscrição e período de seleção
- **Quando** `selections.store` é executado
- **Então** `Course` do aluno para o período é repopulado/sincronizado a partir do Replicado (`Course::getCourseFromReplicado`)

### CEN-SELECTION-007 — Bloqueio: aluno já eleito em outra turma do período vigente
- **Dado** que o aluno A já é selecionado (eleito) na turma T2 do período vigente
- **Quando** `selections.store` tenta elegê-lo na turma T1 (turma diferente)
- **Então** a operação é bloqueada com aviso
- **E** nenhuma nova seleção é criada

### CEN-SELECTION-008 — Membro Comissão só seleciona no próprio departamento
- **Dado** uma inscrição em uma turma do departamento MAT e um `Membro Comissão` do departamento MAC
- **Quando** o membro tenta `selections.store` para essa inscrição
- **Então** o acesso é negado (guarda de departamento)
- **E** quando a turma é do próprio departamento, a seleção é criada normalmente

### CEN-SELECTION-009 — Frequências são criadas na confirmação, não na eleição (`DEC-03`)
- **Dado** a eleição de um aluno no período 2026/1° Semestre
- **Quando** `selections.store` é executado
- **Então** a seleção fica `Selecionado` e **não** existem frequências
- **Quando** o aluno dono autenticado confirma a vaga (`POST selections.confirmStore`, ou link assinado válido)
- **Então** `sitatl="Ativo"`, `confirmed_at` é gravado e `Frequency::createFromSelection` cria as frequências 3, 4, 5, 6 (`registered=false`)
- **E** o mesmo vale para o 2º semestre (meses 8, 9, 10, 11)
- **E** a Secretaria também pode confirmar em nome do aluno, com registro na trilha de auditoria
- **Quando** o aluno dono recusa a vaga (`POST selections.decline`)
- **Então** `sitatl="Recusado"`, `declined_at` é gravado, a vaga da turma e o aluno ficam livres para nova eleição
- **E** confirmação/recusa por aluno diferente do dono ou por link assinado inválido é bloqueada

### CEN-SELECTION-010 — Store usa firstOrCreate
- **Dado** a chamada a `selections.store` para uma inscrição sem seleção prévia
- **Quando** a operação é executada
- **Então** `Selection::firstOrCreate` cria exatamente uma seleção (sem duplicidade)

### CEN-SELECTION-011 — Preterir bloqueado para monitoria Ativa (`DEC-03`)
- **Dado** uma seleção `Ativo` com frequências e/ou avaliações
- **Quando** um usuário com `Preterir monitor` acessa `selections.destroy`
- **Então** a operação é bloqueada
- **E** a mensagem orienta usar **Desligar** no menu Monitores (motivo obrigatório + data de fim de vínculo)
- **E** a seleção, as frequências passadas e as avaliações permanecem preservadas

### CEN-SELECTION-012 — Preterir exclui apenas seleção em Aguardando Confirmação (`DEC-03`)
- **Dado** uma seleção `Selecionado` (Aguardando Confirmação), sem frequências e sem avaliações
- **Quando** um usuário com `Preterir monitor` confirma a ação no modal
- **Então** a seleção é removida sem histórico acadêmico a preservar
- **E** o aluno e a vaga ficam livres para nova eleição
- **E** a ação é registrada na trilha de auditoria
- **Dado** uma seleção `Ativo`, a exclusão é proibida (ver CEN-SELECTION-011)

### CEN-SELECTION-013 — Destroy do Membro Comissão restrito ao departamento
- **Dado** uma seleção em turma de departamento diferente do membro da comissão
- **Quando** o `Membro Comissão` tenta destruir essa seleção
- **Então** o acesso é negado (guarda de departamento)

### CEN-SELECTION-014 — enrollments lista inscrições com ordenação especial
- **Dado** uma turma com inscrições: aluno já selecionado no período vigente, aluno recomendado, demais alunos
- **Quando** um usuário com `Selecionar monitor` acessa `selections.enrollments` da turma
- **Então** a listagem é paginada no servidor com busca por nome/N.º USP/e-mail
- **E** a ordem é calculada em SQL: não selecionados primeiro, alunos com seleção no período vigente primeiro e recomendados primeiro
- **E** não há `sort()`/carregamento lazy por linha (`DEC-18`)

### CEN-SELECTION-015 — selectUnenrolled cria seleção sem inscrição prévia, marcada como exceção (`DEC-04`)
- **Dado** um aluno válido com histórico escolar no período, sem inscrição na turma e sem outra monitoria vigente
- **Quando** `selections.selectunenrolled` é chamado com `school_class_id` e `codpes`
- **Então** uma `Enrollment` é criada com valores padrão e observação informando a eleição sem inscrição
- **E** uma `Selection` com `sitatl="Aguardando Confirmação"` é criada, com `selecionado_sem_inscricao=1` e `school_term_id`
- **E** nenhuma frequência é criada até a confirmação (e, após confirmar, as frequências e avisos passam a considerar o monitor normalmente)
- **E** `selecionado_sem_inscricao=1`, `codpescad` (autor) e `motivo_sem_inscricao` estruturado (`eleicao_sem_inscricao`) são gravados (`P0-C12`)

### CEN-SELECTION-016 — selectUnenrolled bloqueia aluno já inscrito na turma
- **Dado** um aluno já inscrito na turma alvo
- **Quando** `selections.selectunenrolled` é chamado para esse aluno/turma
- **Então** a validação falha

### CEN-SELECTION-017 — selectUnenrolled bloqueia aluno já selecionado em outra turma do período vigente
- **Dado** um aluno já selecionado em outra turma do período vigente
- **Quando** `selections.selectunenrolled` é chamado
- **Então** a validação falha

### CEN-SELECTION-018 — selectUnenrolled bloqueia aluno sem histórico escolar no período
- **Dado** um aluno sem `SchoolRecord` no período vigente
- **Quando** `selections.selectunenrolled` é chamado
- **Então** a validação falha com mensagem sobre o histórico escolar
- **Dado** a própria Secretaria informando `dispensar_historico=1` e `motivo_dispensa`
- **Quando** `selections.selectunenrolled` é chamado
- **Então** a exceção é aceita e registrada em `audit_logs` (`enrollment.history_waived`)
- **E** sem justificativa, ou por um `Membro Comissão` (sem a permissão `dispensar histórico escolar`), a operação continua bloqueada

---

## 9. Cenários — Frequência (`Frequency`)

### CEN-FREQUENCY-001 — Index lista seleções Ativo das turmas do docente, ou todas para Secretaria/Admin
- **Dado** seleções `Ativo` de turmas em que o docente autenticado é docente atual e seleções de turmas de outros docentes no período Em Andamento/mais recente
- **Quando** o `Docente` acessa `frequencies.index`
- **Então** apenas as seleções `Ativo` das turmas em que ele é **docente atual** são listadas
- **E** a listagem é ordenada por nome do aluno
- **E** após troca de instrutor na turma, o docente **novo** passa a ver a frequência e o antigo deixa de ver, sem erro "Você não ministra esta disciplina" (`P1-C02`: `schoolclass.instructors`, não `requisition.instructor`)
- **Quando** a `Secretaria` ou o `Admin` acessa `frequencies.index`
- **Então** todas as seleções `Ativo` do período são listadas, com auditoria no acesso/retificação (`DEC-11`)

### CEN-FREQUENCY-002 — Index exige papel Docente, Secretaria ou Admin
- **Dado** um usuário sem nenhum dos papéis `Docente`, `Secretaria` ou `Admin`
- **Quando** ele acessa `frequencies.index`
- **Então** o acesso é negado
- **Implementado (`P0-C13`/`P1-C01`):** o `index` exige Docente **ou** Secretaria/Admin com `registrar frequencia`; a matriz única mantém a permissão da Secretaria com escopo `global` (`PermissionMatrixTest`). No `P1-C02` a listagem do Docente passa a usar `schoolclass.instructors` (docentes atuais), não `requisition.instructor`.

### CEN-FREQUENCY-003 — Show via URL assinada temporária válida
- **Dado** uma frequência de um tutor numa turma e uma URL assinada temporária válida para `frequencies.show`
- **Quando** qualquer usuário (inclusive não autenticado) acessa a URL assinada
- **Então** os registros de frequência mensal do tutor na turma são exibidos

### CEN-FREQUENCY-004 — Show via docente atual da turma
- **Dado** um `Docente` autenticado que é docente atual da turma e o tutor pertence à turma
- **Quando** ele acessa `frequencies.show`
- **Então** a página é exibida
- **Dado** um `Docente` autenticado que não é docente atual da turma
- **Quando** ele acessa `frequencies.show` sem URL assinada
- **Então** o acesso é negado
- **Verificação (`P1-C02`):** `FrequencyScenarioTest` e `SecretaryRequisitionManagementTest::test_frequencia_acompanha_docentes_atuais_da_turma_apos_troca`.

### CEN-FREQUENCY-005 — Show negado para tutor que não pertence à turma
- **Dado** uma URL assinada temporária válida, porém o tutor da rota não pertence à turma da rota
- **Quando** o acesso é feito
- **Então** o acesso é negado

### CEN-FREQUENCY-006 — Update grava o estado desejado e exige seleção Ativo (idempotente — `TEC-02`)
- **Dado** uma frequência cuja seleção possui `sitatl="Ativo"` no mês liberado
- **Quando** um usuário autorizado (URL assinada temporária, docente atual da turma ou Secretaria) envia `PATCH frequencies/{frequency}` com `registered=true` (ou `false`)
- **Então** `registered` assume exatamente o valor desejado
- **E** envios repetidos com o mesmo valor não invertem o estado
- **E** a frequência valida o **ano/semestre** da monitoria via `school_term_id` (março–junho no 1º; agosto–novembro no 2º), rejeitando período divergente
- **E** o `PATCH` sem `registered` explícito é rejeitado com erro de validação
- **E** a retificação retroativa de mês passado é permitida enquanto o semestre estiver **Em Andamento** e a monitoria `Ativo`, com registro `frequency.changed` contendo `before`/`after` (`DEC-07`)
- **E** no período `Encerrado` qualquer `PATCH` é bloqueado com aviso explícito (`FrequencyRetroactiveTest`)
- **E** `Secretaria`/`Admin` com `registrar frequencia` acessam o `index` e retificam em nome dos docentes, com o ator registrado na auditoria

### CEN-FREQUENCY-007 — Update bloqueado quando seleção não é Ativo
- **Dado** uma frequência cuja seleção possui `sitatl != "Ativo"` (ex.: `Desligado` ou `Concluido`)
- **Quando** `frequencies.update` é chamado com `registered` explícito
- **Então** a operação é bloqueada e o estado não muda

### CEN-FREQUENCY-008 — Update bloqueado para mês futuro
- **Dado** a data atual com mês M e uma frequência de mês M+1
- **Quando** `frequencies.update` é chamado para a frequência do mês futuro
- **Então** a operação é bloqueada (mês futuro não permitido)

### CEN-FREQUENCY-009 — Update bloqueado antes do dia 20 do mês
- **Dado** a data atual = dia 15 do mês M e uma frequência do mês M
- **Quando** `frequencies.update` é chamado
- **Então** a operação é bloqueada (janela só libera a partir do dia 20)

### CEN-FREQUENCY-010 — Update liberado a partir do dia 20
- **Dado** a data atual = dia 20 do mês M e uma frequência do mês M
- **Quando** `frequencies.update` é chamado
- **Então** a operação é executada e `registered` assume o estado desejado (idempotente)

### CEN-FREQUENCY-011 — Update requer autorização (URL assinada temporária, docente atual da turma ou Secretaria)
- **Dado** um requester sem URL assinada e sem vínculo de docente com a turma
- **Quando** `frequencies.update` é chamado
- **Então** o acesso é negado
- **Dado** qualquer docente atualmente vinculado à turma ou a Secretaria
- **Então** o registro/retificação é permitido, com auditoria

---

## 10. Cenários — Monitores (`Tutor`)

### CEN-TUTOR-001 — Index por papel: Admin/Secretaria/Presidente/Vice veem todas as seleções
- **Dado** seleções em múltiplos departamentos e períodos
- **Quando** `Admin`, `Secretaria`, `Presidente` ou `Vice-Presidente` acessa `tutors.index`
- **Então** todas as seleções do período são listadas

### CEN-TUTOR-002 — Index por papel: Membro Comissão vê apenas o departamento
- **Dado** seleções nos departamentos MAC (do membro) e MAT
- **Quando** o `Membro Comissão` acessa `tutors.index`
- **Então** apenas as seleções do próprio departamento são listadas

### CEN-TUTOR-003 — Index por papel: Docente vê seleções das turmas em que leciona
- **Dado** seleções de turmas em que o docente autenticado é docente atual e turmas de outros docentes
- **Quando** o `Docente` acessa `tutors.index`
- **Então** apenas as seleções das turmas em que ele é **docente atual** são listadas

### CEN-TUTOR-004 — Index com papel sem acesso retorna 403
- **Dado** um usuário logado com papel não coberto (ex.: `Aluno`)
- **Quando** ele acessa `tutors.index`
- **Então** a resposta é 403

### CEN-TUTOR-005 — Revoke exige Secretaria/Admin
- **Dado** um usuário sem os papéis `Secretaria`/`Admin`
- **Quando** ele acessa `tutors.revoke`
- **Então** o acesso é negado

### CEN-TUTOR-006 — Revoke bloqueia seleção não Ativo
- **Dado** uma seleção com `sitatl != "Ativo"` (ex.: `Concluido`)
- **Quando** `Secretaria`/`Admin` chama `tutors.revoke`
- **Então** a operação é bloqueada

### CEN-TUTOR-007 — Revoke exclui frequências futuras não registradas
- **Dado** uma seleção `Ativo` com frequências: mês atual não registrado, meses futuros não registrados, e um mês passado registrado
- **Quando** `tutors.revoke` é executado
- **Então** as frequências não registradas de **meses posteriores ao mês atual** são excluídas
- **E** as frequências do mês atual e dos meses passados são preservadas
- **Implementado (`P0-C12`, `DEC-03`):** o revoke preserva o mês corrente e os meses passados, apagando apenas frequências futuras não registradas.

### CEN-TUTOR-008 — Revoke define Desligado com motivo e data de fim
- **Dado** uma seleção `Ativo` válida e um `motdes` informado no request validado
- **Quando** `tutors.revoke` é executado
- **Então** `sitatl` passa a `Desligado`
- **E** `motdes` é preenchido com o motivo do request
- **E** `dtafimvin` é definido como a data de hoje

### CEN-TUTOR-009 — TurnIntoVolunteer exige Secretaria/Admin e seleção Ativo
- **Dado** uma seleção com `sitatl="Ativo"` e inscrição `voluntario=false`
- **Quando** `Secretaria`/`Admin` chama `tutors.turnintovolunteer`
- **Então** o flag `voluntario` da inscrição vinculada passa a `true`
- **Dado** uma seleção com `sitatl != "Ativo"`
- **Quando** `tutors.turnintovolunteer` é chamado
- **Então** a operação é bloqueada

### CEN-TUTOR-010 — TurnIntoNonVolunteer reverte o flag
- **Dado** uma seleção `Ativo` com inscrição `voluntario=true`
- **Quando** `Secretaria`/`Admin` chama `tutors.turnintononvolunteer`
- **Então** o flag `voluntario` da inscrição vinculada passa a `false`

### CEN-TUTOR-011 — Alternância não altera outras inscrições
- **Dado** um aluno com inscrição I1 (na turma selecionada) e I2 (em outra turma) 
- **Quando** `tutors.turnintovolunteer` altera a inscrição vinculada à seleção
- **Então** apenas a inscrição vinculada é alterada; I2 permanece inalterada

---

## 11. Cenários — Atestados (`Certificate`)

### CEN-CERTIFICATE-001 — Index da Secretaria/Admin lista seleções Ativo/Concluído
- **Dado** seleções com `sitatl` em `Ativo`, `Concluido`, `Desligado`, `Recusado` e `Selecionado` no período
- **Quando** `Secretaria` ou `Admin` acessa `certificates.index`
- **Então** apenas as seleções `Ativo`/`Concluido` do período são listadas
- **E** situações sem atestado (`Desligado`, `Recusado`, `Aguardando Confirmação`) não entram na listagem e, se acessadas diretamente, retornam motivo claro

### CEN-CERTIFICATE-002 — Index do Aluno lista apenas as próprias seleções
- **Dado** um `Aluno`/monitor com seleções próprias `Ativo`/`Concluido` e seleções de outros alunos
- **Quando** ele acessa `certificates.index`
- **Então** apenas as suas seleções `Ativo`/`Concluido` são listadas
- **E** a ordenação é da mais recente para a mais antiga

### CEN-CERTIFICATE-003 — Index exige papel Aluno ou histórico de seleção
- **Dado** um usuário logado sem papel `Aluno`, `Secretaria` ou `Admin`, e sem nunca ter tido seleção
- **Quando** ele acessa `certificates.index`
- **Então** o acesso é negado

### CEN-CERTIFICATE-004 — Index vazio exibe aviso de nenhuma monitoria
- **Dado** um `Aluno` sem nenhuma seleção `Ativo`/`Concluido`
- **Quando** ele acessa `certificates.index`
- **Então** é exibido o aviso "você não realizou nenhuma monitoria"

### CEN-CERTIFICATE-005 — Solicitação/geração verificam propriedade e papel
- **Dado** uma seleção de outro aluno e um `Aluno` não relacionado
- **Quando** ele envia `POST certificates/{selection}/request` ou `POST certificates/{selection}/generate`
- **Então** o acesso é negado
- **Dado** `Secretaria`/`Admin`
- **Quando** envia `POST certificates/{selection}/generate`
- **Então** o PDF é gerado

### CEN-CERTIFICATE-006 — Atestado de Conclusão exige Concluído e frequência mínima (`DEC-02`)
- **Dado** uma seleção com `sitatl="Concluído"` legítima e **ao menos uma frequência `registered=true`**
- **Quando** `Secretaria`/`Admin` envia `POST certificates/{selection}/generate`
- **Então** o template LaTeX de conclusão é renderizado
- **E** o arquivo `atestado_<codpes>.pdf` é baixado
- **Dado** o aluno dono
- **Quando** envia `POST certificates/{selection}/request`
- **Então** um `certificate_requests` é criado com protocolo único, autor, data/hora e `school_term_id`
- **E** o e-mail é enfileirado para `CERTIFICATE_SECRETARIA_EMAIL` com o PDF anexado
- **Dado** uma seleção `Concluído` com **zero presenças registradas**
- **Então** a emissão/solicitação é bloqueada com mensagem clara
- **E** a falha é explícita se `CERTIFICATE_SECRETARIA_EMAIL` estiver vazio ou não houver modelo Manual ativo (nunca falso sucesso)

### CEN-CERTIFICATE-007 — Atestado de Vínculo em Andamento para Ativo (`DEC-02`)
- **Dado** uma seleção com `sitatl="Ativo"` legítima
- **Quando** `Secretaria`/`Admin` gera o Atestado de Monitoria
- **Então** o template LaTeX de vínculo em andamento é renderizado, declarando que a monitoria está em curso
- **E** o arquivo `atestado_<codpes>.pdf` é baixado
- **Dado** seleção `Desligado`, `Recusado` ou `Aguardando Confirmação`
- **Então** não há emissão, com mensagem de motivo

> **Nota:** a antiga numeração `CEN-CERTIFICATE-009` foi consolidada nestes
> cenários; o documento mantém 7 cenários de atestado para preservar a matriz de
> rastreabilidade.

---

## 12. Cenários — Autoavaliação (`SelfEvaluation`)

### CEN-SELFEVAL-001 — Index exige permissão Visualizar auto avaliações
- **Dado** um usuário sem a permissão `Visualizar auto avaliações`
- **Quando** ele acessa `selfevaluations.index`
- **Então** o acesso é negado

### CEN-SELFEVAL-002 — Index lista autoavaliações do período
- **Dado** autoavaliações registradas referentes a seleções de um ano+período
- **Quando** um usuário com a permissão acessa `selfevaluations.index`
- **Então** as autoavaliações do período são listadas

### CEN-SELFEVAL-003 — studentIndex lista seleções do próprio aluno
- **Dado** um `Aluno` com seleções próprias `Ativo`/`Concluido` e seleções de outros
- **Quando** ele acessa `selfevaluations.studentIndex`
- **Então** apenas as suas seleções `Ativo`/`Concluido` são listadas
- **E** a ordenação é da mais recente para a mais antiga

### CEN-SELFEVAL-004 — studentIndex exige papel Aluno
- **Dado** um usuário autenticado sem papel `Aluno`
- **Quando** ele acessa `selfevaluations.studentIndex`
- **Então** o acesso é negado

### CEN-SELFEVAL-005 — Create fora da janela de avaliação bloqueia
- **Dado** uma seleção cujo período possui `isInEvaluationPeriod() == false` (fora da janela de avaliação)
- **Quando** `selfevaluations.create` é acessado (via URL assinada ou aluno autenticado)
- **Então** o acesso é bloqueado

### CEN-SELFEVAL-006 — Create na janela de avaliação por aluno dono
- **Dado** uma seleção pertencente ao aluno autenticado e o período na janela de avaliação
- **Quando** ele acessa `selfevaluations.create`
- **Então** a página de criação é exibida

### CEN-SELFEVAL-007 — Create via URL assinada temporária para dono ou com seleção existente
- **Dado** uma seleção existente e uma URL assinada temporária válida
- **Quando** `selfevaluations.create` é acessado por um usuário não autenticado
- **Então** a página é exibida (fluxo do link assinado)
- **Dado** uma seleção inexistente, URL inválida/expirada ou seleção já submetida
- **Quando** `selfevaluations.create` é acessado
- **Então** o acesso é bloqueado ou há aviso de que a edição exige login

### CEN-SELFEVAL-008 — Create por aluno cuja seleção não é sua (autenticado) é negado
- **Dado** um aluno autenticado tentando avaliar uma seleção de outro aluno
- **Quando** ele acessa `selfevaluations.create`
- **Então** o acesso é negado

### CEN-SELFEVAL-009 — Store por aluno dono cria/atualiza a autoavaliação
- **Dado** um aluno autenticado dono da seleção na janela de avaliação
- **Quando** ele envia `selfevaluations.store` com `student_amount`, `homework_amount`, `workload` e campos opcionais
- **Então** `updateOrCreate(['selection_id'])` persiste a autoavaliação
- **E** um segundo envio atualiza o mesmo registro (uma avaliação por seleção)

### CEN-SELFEVAL-010 — Store via link assinado temporário e uso único
- **Dado** um payload com `selection_id` e a URL temporária de `selfevaluations.store` assinada para a mesma seleção
- **Quando** o fluxo do link assinado executa `selfevaluations.store` sem autenticação
- **Então** `hasValidSignature()` é verificado e o `selection_id` do corpo deve coincidir com o `selectionID` assinado
- **E** a janela de avaliação e o estado `Ativo` são revalidados
- **E** com assinatura válida a avaliação é persistida em transação com auditoria
- **E** o link público de resposta única é invalidado para novas submissões (`DEC-14`)
- **E** sem assinatura, com assinatura inválida/expirada ou em segunda submissão pública a operação é negada

### CEN-SELFEVAL-011 — Store exige seleção pertencer ao usuário autenticado
- **Dado** um aluno autenticado tentando avaliar a seleção de outro aluno
- **Quando** ele envia `selfevaluations.store`
- **Então** a operação é negada

### CEN-SELFEVAL-012 — Validação do store
- **Dado** o endpoint `selfevaluations.store`
- **Quando** enviados payloads inválidos: ausência de `selection_id`, `student_amount`/`homework_amount`/`workload` não inteiros
- **Então** a validação falha
- **Quando** `secondary_activity`, `workload_reason` e `comments` são enviados como texto
- **Então** são aceitos como opcionais

### CEN-SELFEVAL-013 — Show permite aluno dono ou quem tem a permissão
- **Dado** uma autoavaliação de um aluno
- **Quando** o próprio aluno ou um usuário com `Visualizar auto avaliações` acessa `selfevaluations.show`
- **Então** a avaliação é exibida
- **Quando** um terceiro sem permissão acessa
- **Então** o acesso é negado

### CEN-SELFEVAL-014 — Edit/Update restrito ao aluno dono
- **Dado** uma autoavaliação própria dentro da janela de avaliação
- **Quando** o aluno dono acessa `selfevaluations.edit` e envia `update`
- **Então** a avaliação é atualizada
- **Dado** um usuário que não é o dono
- **Quando** ele tenta editar/atualizar
- **Então** o acesso é negado

### CEN-SELFEVAL-015 — Destroy não é exposto
- **Dado** `selfevaluations.destroy`
- **Quando** um usuário tenta invocar a rota
- **Então** a rota é rejeitada (404/405) e a autoavaliação permanece preservada

---

## 13. Cenários — Avaliação do Docente (`InstructorEvaluation`)

### CEN-INSEVAL-001 — Index exige permissão Visualizar avaliações dos docentes
- **Dado** um usuário sem a permissão `Visualizar avaliações dos docentes`
- **Quando** ele acessa `instructorevaluations.index`
- **Então** o acesso é negado

### CEN-INSEVAL-002 — instructorIndex lista seleções das turmas do docente autenticado
- **Dado** um `Docente` que é docente atual de turmas com seleções `Ativo`/`Concluido` e turmas de outros docentes
- **Quando** ele acessa `instructorevaluations.instructorIndex`
- **Então** apenas as seleções `Ativo`/`Concluido` das turmas em que ele é **docente atual** são listadas

### CEN-INSEVAL-003 — Create por URL assinada ou docente atual da turma
- **Dado** uma seleção cuja turma tem o docente autenticado como **docente atual**, na janela de avaliação
- **Quando** ele acessa `instructorevaluations.create`
- **Então** a página de criação é exibida
- **Dado** uma URL assinada válida para a mesma seleção
- **Quando** um usuário não autenticado acessa
- **Então** a página é exibida

### CEN-INSEVAL-004 — Create fora da janela de avaliação bloqueia
- **Dado** uma seleção cujo período está fora da janela de avaliação
- **Quando** `instructorevaluations.create` é acessado
- **Então** o acesso é bloqueado

### CEN-INSEVAL-005 — Create por docente que não leciona a turma é negado
- **Dado** um docente que não é docente atual da turma da seleção
- **Quando** ele acessa `instructorevaluations.create`
- **Então** o acesso é negado

### CEN-INSEVAL-006 — Store persiste avaliação via updateOrCreate
- **Dado** um docente atual da turma na janela de avaliação
- **Quando** ele envia `instructorevaluations.store` com `ease_of_contact`, `efficiency`, `reliability`, `overall` e `comments`
- **Então** a avaliação é criada (ou atualizada em novo envio) por `updateOrCreate(['selection_id'])`

### CEN-INSEVAL-007 — Store por link assinado temporário e uso único
- **Dado** o fluxo de link assinado temporário sem autenticação
- **Quando** `instructorevaluations.store` é executado
- **Então** `hasValidSignature()` é verificado e o `selection_id` do corpo deve coincidir com o `selectionID` assinado
- **E** janela de avaliação e estado `Ativo` são revalidados
- **E** com assinatura válida a avaliação é persistida em transação com auditoria; inválida/expirada ou segunda submissão pública nega
- **E** o link público de resposta única é invalidado após a submissão (`DEC-14`)

### CEN-INSEVAL-008 — Validação do store
- **Dado** o endpoint `instructorevaluations.store`
- **Quando** `ease_of_contact`/`efficiency`/`reliability`/`overall` estão fora de `0,1,2`
- **Então** a validação falha
- **Quando** `comments` excede 65536 caracteres (store)
- **Então** a validação falha
- **Quando** na atualização `comments` excede 512 caracteres
- **Então** a validação falha

### CEN-INSEVAL-009 — Show restringe ao docente atual da turma ou à permissão
- **Dado** uma avaliação de docente
- **Quando** um docente atual da turma ou um usuário com a permissão acessa `instructorevaluations.show`
- **Então** a avaliação é exibida
- **Quando** outro usuário sem permissão acessa
- **Então** o acesso é negado

### CEN-INSEVAL-010 — Edit/Update restrito ao docente atual da turma
- **Dado** uma avaliação própria (docente atual da turma)
- **Quando** ele acessa `edit` e envia `update`
- **Então** a avaliação é atualizada
- **Dado** um docente que não é docente atual da turma
- **Quando** ele tenta editar/atualizar
- **Então** o acesso é negado

---

## 14. Cenários — Modelos de E-mail (`MailTemplate`)

### CEN-MAILTEMPLATE-001 — CRUD exige permissão Editar E-mails (exclusiva do Administrador)
- **Dado** um usuário sem a permissão `Editar E-mails`
- **Quando** ele acessa `index`, `create`, `store`, `edit`, `update` ou `destroy` de `mailtemplates`
- **Então** o acesso é negado
- **E** a permissão `Editar E-mails` é exclusiva do `Administrador` (`DEC-11`)

### CEN-MAILTEMPLATE-002 — Store decodifica o campo combinado description_and_mail_class
- **Dado** um payload com `description_and_mail_class` contendo JSON válido `{"description": "...", "mail_class": "..."}`
- **Quando** `mailtemplates.store` é executado
- **Então** `description` e `mail_class` são derivados do JSON e persistidos

### CEN-MAILTEMPLATE-003 — Store rejeita nome duplicado
- **Dado** um `MailTemplate` existente com `name="Template A"`
- **Quando** `mailtemplates.store` é chamado com `name="Template A"`
- **Então** a validação falha (nome duplicado rejeitado)

### CEN-MAILTEMPLATE-004 — Validação de campos e placeholders do template
- **Dado** o endpoint `mailtemplates.store` com permissão
- **Quando** enviados payloads com `name` ausente, `subject` > 256, `body` > 8192, ou `sending_date`/`sending_hour` ausentes para frequência diferente de `Manual`
- **Então** a validação falha nos casos correspondentes
- **E** um `body` contendo variável/`placeholder` fora do catálogo oficial daquela `mail_class` é rejeitado no salvamento (`DEC-13`)
- **Implementado (`P1-C04`):** `App\Support\MailTemplatePlaceholders` + `AllowedMailTemplatePlaceholders`; `MailOutboxScenarioTest::test_valida_placeholders_do_catalogo_por_finalidade` cobre aceitação/rejeição.

### CEN-MAILTEMPLATE-005 — Update rejeita nome duplicado excluindo a si mesmo
- **Dado** o template A com `name="Template A"` e o template B com `name="Template B"`
- **Quando** o template A é atualizado para `name="Template B"`
- **Então** a validação falha (duplicado)
- **Quando** o template A é atualizado mantendo seu próprio `name="Template A"`
- **Então** a validação passa

### CEN-MAILTEMPLATE-006 — Update rejeita ativar outro modelo Manual ativo da mesma mail_class
- **Dado** um template T1 ativo com `sending_frequency="Manual"` e `mail_class X`
- **Quando** o usuário tenta ativar (via update) o template T2 com `sending_frequency="Manual"` e `mail_class X`
- **Então** a operação é rejeitada

### CEN-MAILTEMPLATE-007 — Frequência Manual limpa sending_date e sending_hour
- **Dado** um template com `sending_date`/`sending_hour` preenchidos
- **Quando** `mailtemplates.update` é chamado com `sending_frequency="Manual"`
- **Então** `sending_date` e `sending_hour` são limpos (null)

### CEN-MAILTEMPLATE-008 — Activate bloqueia dois modelos Manual ativos da mesma mail_class
- **Dado** um modelo T1 ativo com `sending_frequency="Manual"` e `mail_class X`
- **Quando** `PATCH mailtemplates.activate` é chamado para T2 (também `Manual`, `mail_class X`)
- **Então** a operação é bloqueada com CSRF
- **E** T2 permanece `active=false`

### CEN-MAILTEMPLATE-009 — Activate define active=true em condições válidas
- **Dado** um template T2 inativo com `sending_frequency="Manual"` e `mail_class Y` (sem outro Manual ativo em Y)
- **Quando** `PATCH mailtemplates.activate` é chamado
- **Então** `active=true`

### CEN-MAILTEMPLATE-010 — Deactivate define active=false
- **Dado** um template ativo
- **Quando** `PATCH mailtemplates.deactivate` é chamado
- **Então** `active=false`
- **E** as rotas `GET` antigas não alteram estado (404/405; `TEC-05`)

### CEN-MAILTEMPLATE-011 — Test envia e-mail de exemplo com registro real
- **Dado** um modelo ativo e a permissão `Disparar emails`
- **Quando** `mailtemplates.test` é chamado com um endereço e a `mail_class` possui registro real (ex.: uma frequência com seleção `Ativo`, ou uma seleção recente)
- **Então** um e-mail de exemplo é enfileirado para o endereço informado e registrado em `mail_outbox`
- **E** para `NotifyInstructorAboutEvaluation` o mailable correto é usado (não `NotifyStudentAboutSelfEvaluation`) (`P1-C04`)

### CEN-MAILTEMPLATE-012 — Test sem registros reais falha graciosamente
- **Dado** uma `mail_class` sem nenhum registro real aplicável
- **Quando** `mailtemplates.test` é chamado
- **Então** a operação falha graciosamente (sem exceção para o usuário)

### CEN-MAILTEMPLATE-013 — Destroy exclui o modelo
- **Dado** um template existente
- **Quando** `mailtemplates.destroy` é executado
- **Então** o modelo é excluído do banco

---

## 15. Cenários — Disparo de E-mails (`EmailController`)

> **Implementado (`P1-C04`):** todos os mailables implementam `ShouldQueue`;
> todo envio passa por `MailOutboxService` (`mail_outbox`), com status,
> tentativas e erro; `/mailoutbox` permite à Secretaria/Admin reenviar apenas
> falhas; avisos de seleção/frequência/avaliação vão a todos os docentes atuais
> (`school_class.instructors`) e somente para monitorias `Ativo`.

### CEN-EMAIL-001 — Áreas do email controller exigem permissão Disparar emails
- **Dado** um usuário sem a permissão `Disparar emails`
- **Quando** ele acessa `index`, `indexSelections`, `indexAttendanceRecords`, `indexSelfEvaluations`, `indexInstructorEvaluations` e os `trigger*`
- **Então** o acesso é negado

### CEN-EMAIL-002 — indexSelections lista turmas com seleções do período
- **Dado** turmas com seleções e turmas sem seleções no período
- **Quando** um usuário com `Disparar emails` acessa `emails.indexSelections`
- **Então** apenas as turmas com seleções são listadas para escolha de notificação

### CEN-EMAIL-003 — indexAttendanceRecords calcula meses válidos por período
- **Dado** um período 1° Semestre
- **Quando** `emails.indexAttendanceRecords` é acessado
- **Então** os meses válidos são `3,4,5,6`
- **Dado** um período 2° Semestre
- **Quando** o acesso é feito
- **Então** os meses válidos são `8,9,10,11`

### CEN-EMAIL-004 — indexAttendanceRecords valida o mês informado
- **Dado** o parâmetro `month` fora dos meses válidos do período
- **Quando** `emails.indexAttendanceRecords` é acessado
- **Então** o mês é rejeitado com erro

### CEN-EMAIL-005 — indexAttendanceRecords deriva o mês do atual quando não informado
- **Dado** a data atual e nenhum parâmetro `month`
- **Quando** `emails.indexAttendanceRecords` é acessado
- **Então** o mês é derivado do mês atual (apenas se dia >= 20), com clamp dentro dos limites do período

### CEN-EMAIL-006 — indexAttendanceRecords lista frequências não registradas do mês de monitores Ativo
- **Dado** frequências do mês M com `registered=false` de seleções `Ativo`
- **Quando** `emails.indexAttendanceRecords` lista o mês M
- **Então** essas frequências são exibidas (apenas de monitores `Ativo`)

### CEN-EMAIL-007 — indexSelfEvaluations lista seleções Ativas sem autoavaliação
- **Dado** seleções `Ativo` e `Concluido`, umas com autoavaliação e outras sem
- **Quando** `emails.indexSelfEvaluations` é acessado
- **Então** apenas as seleções **Ativas** sem autoavaliação são listadas
- **E** `Desligado`, `Recusado` e `Aguardando Confirmação` nunca aparecem

### CEN-EMAIL-008 — indexInstructorEvaluations lista seleções Ativas sem avaliação de docente
- **Dado** seleções `Ativo` e `Concluido`, umas avaliadas pelo docente e outras não
- **Quando** `emails.indexInstructorEvaluations` é acessado
- **Então** apenas as seleções **Ativas** sem avaliação de docente são listadas
- **E** `Desligado`, `Recusado` e `Aguardando Confirmação` nunca aparecem

### CEN-EMAIL-009 — triggerSelections exige modelo ativo Manual por classe
- **Dado** que não existe modelo ativo Manual para `NotifyInstructorAboutSelectAssistant` ou `NotifySelectStudent`
- **Quando** `emails.triggerSelections` é chamado
- **Então** a operação é bloqueada com aviso

### CEN-EMAIL-010 — triggerSelections envia para instrutor e alunos selecionados por turma
- **Dado** modelos ativos Manual para `NotifyInstructorAboutSelectAssistant` e `NotifySelectStudent`
- **Quando** `emails.triggerSelections` é chamado com turmas selecionadas
- **Então** para cada turma: um e-mail é enfileirado para **cada docente atual** da turma
- **E** um e-mail é enviado para cada aluno `Ativo` da turma
- **E** cada envio é registrado na **caixa de saída** com destinatário, tipo, data/hora e status (`Enviado`/`Erro`) (`DEC-13`)
- **E** a falha de um destinatário não interrompe o lote, e a Secretaria consegue reenviar **apenas os que falharam**, sem duplicar envios bem-sucedidos

### CEN-EMAIL-011 — triggerAttendanceRecords exige modelo ativo Manual
- **Dado** que não existe modelo ativo Manual para `NotifyInstructorAboutAttendanceRecord`
- **Quando** `emails.triggerAttendanceRecords` é chamado
- **Então** a operação é bloqueada com aviso

### CEN-EMAIL-012 — triggerAttendanceRecords envia a todos os docentes da turma com URL assinada
- **Dado** um modelo ativo Manual para `NotifyInstructorAboutAttendanceRecord`
- **Quando** `emails.triggerAttendanceRecords` é chamado para frequências do mês
- **Então** para cada frequência é enviado e-mail a **todos os docentes atuais da turma**
- **E** o e-mail contém URL assinada para a página de frequência

### CEN-EMAIL-013 — Mailable de frequência cancela envio se seleção não Ativo
- **Dado** uma frequência cuja seleção não é `Ativo`
- **Quando** `NotifyInstructorAboutAttendanceRecord` é construído/enviado
- **Então** o mailable retorna `null` (envio cancelado)
- **E** um log é registrado

### CEN-EMAIL-014 — triggerSelfEvaluations envia com URL assinada apenas para seleções sem avaliação
- **Dado** um modelo ativo Manual para `NotifyStudentAboutSelfEvaluation`
- **Quando** `emails.triggerSelfEvaluations` é chamado
- **Então** um e-mail é enviado a cada aluno de **monitoria Ativa** sem autoavaliação
- **E** o e-mail contém URL assinada para o formulário de autoavaliação

### CEN-EMAIL-015 — triggerInstructorEvaluations envia a todos os docentes da turma com URL assinada
- **Dado** um modelo ativo Manual para `NotifyInstructorAboutEvaluation`
- **Quando** `emails.triggerInstructorEvaluations` é chamado
- **Então** um e-mail é enviado a **todos os docentes atuais da turma** de monitorias **Ativas** e o e-mail contém URL assinada

### CEN-EMAIL-016 — Payload de triggers valida arrays de IDs
- **Dado** o endpoint de trigger
- **Quando** IDs ausentes ou de formato inválido são enviados
- **Então** a validação falha (arrays de IDs exigidos)

---

## 16. Cenários — Usuários (`User`)

### CEN-USER-001 — Index exige permissão editar usuario
- **Dado** um usuário sem a permissão `editar usuario`
- **Quando** ele acessa `users.index`
- **Então** o acesso é negado

### CEN-USER-002 — Index ordena papéis especiais primeiro
- **Dado** usuários com os papéis `Administrador`, `Secretaria`, `Membro Comissão`, `Presidente de Comissão`, `Vice Presidente de Comissão` e demais usuários
- **Quando** um usuário com `editar usuario` acessa `users.index`
- **Então** os usuários com papéis especiais aparecem primeiro e os demais depois

### CEN-USER-003 — Update desanexa todos os papéis e atribui os selecionados
- **Dado** um usuário com os papéis `Docente` e `Aluno`
- **Quando** `users.update` é executado atribuindo apenas `Secretaria` (e o payload de roles validado)
- **Então** todos os papéis anteriores são desanexados
- **E** apenas `Secretaria` passa a ser atribuído
- **E** os dados do usuário são atualizados
- **E** a mudança é registrada em `audit_logs` (`user.roles_changed`, antes/depois), dentro de transação (`P1-C01`)

### CEN-USER-004 — Validação do UserRequest
- **Dado** o endpoint `users.update`
- **Quando** um `email` duplicado de outro usuário é enviado sem respeitar o `id` atual
- **Então** a validação falha (regra de unicidade considera o `id` atual na edição)
- **Quando** `roles` está vazio (array sem nenhum papel)
- **Então** a validação falha (`roles` array com min 1)

### CEN-USER-005 — Search filtra por nome, codpes e papéis
- **Dado** usuários com nomes, codpes e papéis variados
- **Quando** um usuário com `editar usuario` busca por nome (like), por `codpes` ou por papel
- **Então** os resultados correspondem ao filtro aplicado

### CEN-USER-006 — Loginas renderiza a view auxiliar
- **Dado** um usuário com `editar usuario`
- **Quando** ele acessa `users.loginas`
- **Então** a view "logar como" é renderizada (UI auxiliar de impersonação)

### CEN-USER-007 — Métodos remanescentes foram removidos
- **Dado** o controller `UserController`
- **Quando** são verificadas as rotas `create/store/show/destroy`
- **Então** elas não existem (foram removidas no `P2-C01`/`DEC-23`)
- **E** o recurso expõe apenas `index`, `edit` e `update`

### CEN-USER-008 — Save sincroniza papéis Aluno/Docente pelos vínculos [N/D]
- **Dado** um usuário com `codpes` que possui vínculos `ALUNOGR`/`ALUNOPOS`/`ALUNOPOSESP` no Replicado
- **Quando** o usuário é salvo
- **Então** o papel `Aluno` é atribuído via `syncVinculoRoles()`
- **Dado** um usuário com vínculo `SERVIDOR` e `tipfnc='Docente'`
- **Quando** o usuário é salvo
- **Então** o papel `Docente` é atribuído
- **Dado** um usuário cujo vínculo de aluno foi removido
- **Quando** ele é salvo
- **Então** o papel `Aluno` é removido (sincronização idempotente)
- **Dado** o Replicado indisponível ou com erro de conexão
- **Quando** o usuário é salvo
- **Então** os papéis existentes são **mantidos** (erro/indisponibilidade não revoga `Aluno`/`Docente`) e a ação que exige consulta inédita exibe aviso amigável (`DEC-12`)
- **Dado** uma pessoa com **nome social** no Replicado, ou cujo nome mudou
- **Quando** os dados são sincronizados
- **Então** o nome social tem prioridade de exibição e o registro existente é atualizado pelo `codpes` único, sem duplicar a pessoa (`DEC-12`)

### CEN-USER-009 — LOG_AS_ADMINISTRATOR concede e revoga Administrador automaticamente
- **Dado** a variável de ambiente `LOG_AS_ADMINISTRATOR` contendo o `codpes` do usuário
- **Quando** o usuário é salvo/criado
- **Então** ele recebe o papel `Administrador`
- **Dado** um usuário não listado em `LOG_AS_ADMINISTRATOR`
- **Quando** ele é salvo
- **Então** o papel `Administrador` não é atribuído automaticamente
- **Dado** um usuário que recebeu `Administrador` via `LOG_AS_ADMINISTRATOR` e cujo `codpes` é removido da lista
- **Quando** ele é salvo
- **Então** o papel `Administrador` é **revogado** (`DEC-11`), com `user.roles_changed` em `audit_logs`
- **Implementado (`P1-C01`):** `User::syncAdministratorRole()` concede/revoga conforme a lista; `test_cen_user_009c_log_as_administrator_revoga_quando_codpes_sai_da_lista` cobre a revogação. A edição explícita de papéis pela tela usa `withoutAutomaticRoleSync()` para não desfazer a decisão do operador.

### CEN-USER-010 — Login cria Student/Instructor correspondente [N/D]
- **Dado** um usuário com papel `Aluno` que não possui registro em `Student`
- **Quando** ele faz login (fluxo `MainController@index`)
- **Então** um `Student` é criado automaticamente a partir do Replicado por `codpes`
- **Dado** um usuário com papel `Docente` sem registro em `Instructor`
- **Quando** ele faz login
- **Então** um `Instructor` é criado automaticamente

---

## 17. Cenários — Relatórios (`Report`)

### CEN-REPORT-001 — Index exige permissão gerar relatorio
- **Dado** um usuário sem a permissão `gerar relatorio`
- **Quando** ele acessa `reports.index`
- **Então** o acesso é negado

### CEN-REPORT-002 — Index lista períodos
- **Dado** períodos existentes
- **Quando** um usuário com `gerar relatorio` acessa `reports.index`
- **Então** os períodos são listados

### CEN-REPORT-003 — Make usa serviço, executa gráficos isolados e gera o PDF [INTEGRAÇÃO]
- **Dado** um período com dados e o script Python `create_graphs.py` disponível
- **Quando** `reports.make` é chamado com `periodoId`
- **Então** `ReportService` monta o `ReportData` sem consultas no template
- **E** `ReportGraphService` executa o script com `--output-dir` isolado
- **E** `reports.latex` é renderizado via LaraTeX
- **E** o arquivo `relatorio.pdf` é baixado
- **E** o PDF fica em cache por semestre com lock; sem alterações, nova geração entrega o cache (`DEC-15`)
- **E** nomes de gráficos não colidem entre semestres e `create_graphs.py` não quebra com `courses` vazio (`TEC-10`)
- **E** o relatório interno em PDF mantém nomes e cursos, mas **não** expõe e-mails na listagem impressa (`DEC-16`)

### CEN-REPORT-004 — Make sem permissão é negado
- **Dado** um usuário sem `gerar relatorio`
- **Quando** `reports.make` é chamado
- **Então** o acesso é negado

### CEN-REPORT-005 — External exige token, ano e período corretos
- **Dado** o token diferente de `config('services.external_report.token')` (ou ausente), enviado via `Authorization: Bearer`
- **Quando** `reports.external` é acessado
- **Então** a resposta retorna `status: false` e `message` explicativa, sem PDF (401)
- **Dado** `ano`/`periodo` ausentes ou inválidos
- **Então** a resposta retorna 422 com `status: false`
- **Dado** o token correto, `ano` e `periodo` que encontram um período
- **Quando** o endpoint é acessado
- **Então** o script de gráficos é executado com `--output-dir` isolado
- **E** `reports.latex-external` é renderizado a partir de `ReportData`
- **E** a resposta é JSON `{status: true, message, report: <pdf em base64>}`
- **E** `ano` é inteiro 1900–2100 e `periodo` é estritamente `1`/`2`, sem `LIKE`
- **E** com `REPORT_EXTERNAL_BEARER_ONLY=true` o token na URL é recusado

### CEN-REPORT-006 — External não usa autenticação de sessão
- **Dado** que `reports.external` não possui middleware de sessão
- **Quando** um cliente sem sessão acessa o endpoint com o `Authorization: Bearer` válido
- **Então** a resposta é gerada normalmente

### CEN-REPORT-007 — External com período inexistente retorna erro
- **Dado** `ano`/`periodo` que não correspondem a nenhum período
- **Quando** `reports.external` é acessado com token válido
- **Então** a resposta indica falha (`status: false`)

---

## 18. Cenários — Importação do Banco Antigo removida (`DEC-09`)

A importação web do banco antigo foi **removida** junto com `OldDBController`,
`ProcessImportOldDB`, `ImportOldDBRequest`, rotas, view e item de menu. Não há
mais `CEN-OLDDB-*` na suíte ativa; `/olddb`, `/olddb/import` e
`/monitor/getImportOldDBJob` retornam 404 e são cobertos por
`LegacyImportRemovedTest` (PHPUnit, segurança).

---

## 19. Cenários — Jobs e Filas em Segundo Plano

### CEN-JOB-001 — ProcessGetSchoolClassesFromReplicado sincroniza turmas de forma aditiva [N/D]
- **Dado** um período com turmas no Replicado
- **Quando** o job `ProcessGetSchoolClassesFromReplicado` executa
- **Então** para cada turma de `getFromReplicadoBySchoolTerm(periodo)`:
  - a turma é find-or-create pela chave `(codtur, coddis)`
  - os docentes do Replicado ausentes são **adicionados** (`updateOrCreate` por `nompes+codpes`), sem remover vínculos manuais (`DEC-18`)
  - os horários são sincronizados
  - a turma é salva
- **E** o progresso é registrado de 0→100 no queue-monitor

### CEN-JOB-002 — Configuração do job de turmas
- **Dado** o job `ProcessGetSchoolClassesFromReplicado`
- **Então** `timeout=3600`, `$tries=1` e está monitorado pelo `romanzipp`
- **E** `implements ShouldBeUnique` com `uniqueId` por `school_term_id`
- **E** ele é sempre despachado pela fila, independentemente de `IS_SUPERVISOR_CONFIG`

### CEN-JOB-003 — Importação vazia não divide por zero
- **Dado** que o Replicado não retorna turmas
- **Quando** o job executa
- **Então** conclui em 100% sem exceção de divisão por zero
- **E** `failed()` registra erro explícito quando a falha é real do Replicado

---

## 20. Cenários — Tarefas Agendadas (Kernel)

### CEN-KERNEL-001 — Disparo agendado de e-mails por frequência Única [AGENDADO]
- **Dado** um `MailTemplate` ativo com `sending_frequency="Única"`, `sending_date` e `sending_hour`
- **Quando** `now == sending_date` e `now == sending_hour`
- **Então** o e-mail é disparado pela mail_class correspondente com os filtros de consulta padrão

### CEN-KERNEL-002 — Disparo agendado Mensal [AGENDADO]
- **Dado** um `MailTemplate` ativo com `sending_frequency="Mensal"`
- **Quando** o agendamento `monthlyOn(sending_date, sending_hour)` atingir a data
- **Então** o e-mail é disparado mensalmente e registrado em `mail_outbox`
- **E** quando `sending_date=31` em um mês de 30 dias (ou fevereiro), o disparo ocorre no último dia válido do mês (`DEC-13`; implementado no `P1-C04` com `min(sending_date, daysInMonth)`, coberto por `MailOutboxScenarioTest::test_dia_31_dispara_no_ultimo_dia_do_mes`)

### CEN-KERNEL-003 — Início do período de avaliação [AGENDADO]
- **Dado** um `MailTemplate` ativo com `sending_frequency="Inicio do período de avaliação"` e um período com `start_date_evaluations >= now - sending_date`
- **Quando** `now == start_date_evaluations + sending_date`
- **Então** o e-mail é disparado

### CEN-KERNEL-004 — Final do período de avaliação [AGENDADO]
- **Dado** um `MailTemplate` ativo com `sending_frequency="Final do período de avaliação"` e um período com `end_date_evaluations >= now + sending_date`
- **Quando** `now == end_date_evaluations - sending_date`
- **Então** o e-mail é disparado

### CEN-KERNEL-005 — Fechamento automático do período com catch-up [AGENDADO] (`DEC-07`)
- **Dado** um período Em Andamento com data final atingida
- **Quando** `ScheduledTasks::closeFinishedTerms()` executa às 23:59
- **Então** todas as seleções `Ativo` do período passam a `Concluido`, com data de encerramento
- **Dado** que o servidor estava reiniciando no horário final
- **Quando** o serviço `scheduler` volta a executar
- **Então** ele detecta o período vencido e conclui as monitorias ativas pendentes (recuperação de atrasos)
- **E** o teste deve exercitar o método real `closeFinishedTerms()`, não um mock do fechamento

### CEN-KERNEL-006 — Fechamento não afeta seleções Desligado
- **Dado** um período em fechamento com seleções `Ativo` e `Desligado`
- **Quando** o agendador executa o fechamento
- **Então** apenas as seleções `Ativo` são transformadas em `Concluido`
- **E** as seleções `Desligado` permanecem `Desligado`

### CEN-KERNEL-007 — E-mails de frequência agendados usam URLs assinadas
- **Dado** um disparo agendado de uma mail_class de frequência
- **Quando** o e-mail é montado
- **Então** o contexto inclui URLs assinadas para as rotas de exibição

### CEN-KERNEL-008 — Modelos ativos não-Manual programados
- **Dado** um `MailTemplate` com `active=true` e `sending_frequency="Manual"`
- **Quando** o agendador processa os templates
- **Então** o template Manual não é agendado pelo Kernel (disparo manual apenas)

---

## 21. Cenários — Comandos do Console

### CEN-CMD-001 — report:compare-classes valida ambiente
- **Dado** um ambiente sem a classe do Replicado, sem `env('UNIDADE')` ou sem conexão com o banco
- **Quando** `report:compare-classes` é executado
- **Então** o comando falha (código de saída 1)

### CEN-CMD-002 — report:compare-classes resolve o período
- **Dado** a opção `--schoolterm` informada
- **Quando** o comando é executado
- **Então** o período informado é usado
- **Dado** nenhuma opção `--schoolterm`
- **Quando** o comando é executado
- **Então** o período vigente (ou mais recente) é resolvido

### CEN-CMD-003 — report:compare-classes classifica diferenças
- **Dado** turmas locais e do Replicado para um período [N/D]
- **Quando** o comando compara pela chave `codtur_coddis`
- **Então** as turmas são separadas em apenas-local, apenas-replicado, diferenças-de-professores, idênticos e outras-diferenças
- **E** `instructor_sync_rate` é calculado

### CEN-CMD-004 — report:compare-classes gera os formatos de saída
- **Dado** dados válidos
- **Quando** `report:compare-classes --format=table` executa
- **Então** a tabela é impressa no console
- **Quando** `--format=json` executa
- **Então** o JSON é emitido
- **Quando** `--format=csv --output=caminho` executa
- **Então** o CSV é escrito no caminho

### CEN-CMD-005 — report:compare-classes retorna código de saída
- **Dado** uma execução bem-sucedida
- **Então** o status de saída é 0
- **Dado** uma falha de validação/ambiente
- **Então** o status de saída é 1

### CEN-CMD-006 — sync:class-instructors com dry-run retorna preview
- **Dado** professores presentes no Replicado e ausentes localmente [N/D]
- **Quando** `sync:class-instructors --dry-run` é executado
- **Então** nenhuma alteração é feita no banco
- **E** a saída é JSON `{status:"preview", summary, changes}`

### CEN-CMD-007 — sync:class-instructors aplica mudanças em transação
- **Dado** professores ausentes localmente
- **Quando** `sync:class-instructors` (sem dry-run) é executado
- **Então** cada professor é get-or-create
- **E** a relação com a turma é anexada apenas quando ausente
- **E** a saída é `{status:"completed", summary, results}`
- **E** a operação é commitada em transação

### CEN-CMD-008 — sync:class-instructors é apenas aditivo
- **Dado** professores locais que não existem (ou não estão mais) no Replicado
- **Quando** `sync:class-instructors` é executado
- **Então** nenhum professor é removido

### CEN-CMD-009 — sync:class-instructors com falha faz rollback
- **Dado** uma falha durante a aplicação das mudanças
- **Quando** `sync:class-instructors` é executado
- **Então** a transação é revertida (rollback)

### CEN-CMD-010 — sync:class-instructors com --class limita o escopo
- **Dado** a opção `--class=ID`
- **Quando** o comando é executado
- **Então** apenas a turma informada é sincronizada

---

## 22. Cenários — Integração com o Replicado

### CEN-REPLICADO-001 — Student::getFromReplicadoByCodpes [N/D]
- **Dado** um `codpes` com registros em PESSOA e EMAILPESSOA
- **Quando** a consulta é executada
- **Então** os dados da pessoa (nome, email) são retornados

### CEN-REPLICADO-002 — Student::getFromReplicadoByNompes filtra não-alunos [N/D]
- **Dado** uma busca por nomes incluindo pessoas sem vínculo de aluno
- **Quando** a consulta é executada
- **Então** apenas pessoas com vínculo de aluno aparecem

### CEN-REPLICADO-003 — Instrutor obtido com tipfnc='Docente' [N/D]
- **Dado** um `codpes` com vínculo diferente de docente (ex.: `SERVIDOR` não-docente)
- **Quando** `Instructor::getFromReplicadoByCodpes` é chamado
- **Então** nenhum docente é retornado
- **Dado** um `codpes` com `tipfnc='Docente'`
- **Então** o docente é retornado

### CEN-REPLICADO-004 — Turmas do Replicado por escola/termo [N/D]
- **Dado** um período e a unidade `env('UNIDADE')`
- **Quando** `SchoolClass::getFromReplicadoBySchoolTerm(periodo)` é chamado
- **Então** as turmas com disciplinas, horários e ministrantes do período são retornadas

### CEN-REPLICADO-005 — Determinação de vínculo de aluno no período (graduação/pós) [N/D]
- **Dado** um aluno com vínculos no período
- **Quando** `Student::getVinculoFromReplicadoAtSchoolTerm` é chamado
- **Então** o vínculo (graduação ou pós-graduação) é determinado e usado para repopular `Course`

### CEN-REPLICADO-006 — Estimativa de matrículas por turma [N/D]
- **Dado** uma turma com dados de matrícula no Replicado
- **Quando** `SchoolClass::calcEstimadedEnrollment` é chamado
- **Então** a estimativa de matrícula é calculada

### CEN-REPLICADO-007 — Departments obtidos pelo instituto [N/D]
- **Dado** a unidade `env('UNIDADE')`
- **Quando** `Department::getFromReplicadoByInstitute` é chamado
- **Então** os departamentos da unidade são retornados (também com variantes por `nomabvset`/`codset`)

### CEN-REPLICADO-008 — Course::getCourseFromReplicado [N/D]
- **Dado** um aluno em um período
- **Quando** `Course::getCourseFromReplicado` é chamado
- **Então** o curso (graduação/pós), unidade e sigla são retornados para persistência em `courses`

### CEN-REPLICADO-009 — Vínculos de usuário [N/D]
- **Dado** um `codpes`
- **Quando** `User::getVinculosFromReplicadoByCodpes` é chamado
- **Então** o vínculo **ativo mais recente** é escolhido e usado em `syncVinculoRoles()`
- **Dado** vínculo de aluno encerrado + vínculo de docente ativo (ex-aluno docente)
- **Então** o papel `Docente` prevalece e `Aluno` não é mantido
- **Dado** matrícula restabelecida (vínculo ativo mais antigo) e vínculo encerrado mais novo
- **Então** o vínculo ativo vence
- **Dado** o Replicado indisponível
- **Então** `syncVinculoRoles()` **preserva** os papéis existentes e registra warning
- **Verificação (`P1-C03`):** `ReplicadoResilienceTest`, `UniqueCodpesTest` e `ReplicadoScenarioTest`; o adaptador central é `App\Services\Replicado\ReplicadoService` (timeout/cache/`ReplicadoResult`).

---

## 23. Matriz de Rastreabilidade Cenário → Regra

Esta matriz mapeia cada grupo de cenários às seções da [documentação técnica](TECHNICAL_DOCUMENTATION.md).

| Grupo de cenários | Regras-fonte (documentação técnica) |
|---|---|
| `CEN-SCHOOLTERM-*` (001–022) | §3 (3 estados, datas inclusivas, sem sobrescrita, mutators), §6.1, §14 (validação) |
| `CEN-SCHOOLCLASS-*` (001–016) | §6.2, §4.4 (chave única), §14 |
| `CEN-INSTRUCTOR-*` (001–006) | §6.3, §13 (consulta Replicado com `tipfnc='Docente'`) |
| `CEN-REQUISITION-*` (001–018) | §6.4, §7.7 (guarda de período vigente == solicitação), §14 |
| `CEN-STUDENT-*` / `CEN-SCHOOLRECORD-*` | §6.5, §6.7, §13 (Student), §14 |
| `CEN-ENROLLMENT-*` (001–016) | §6.6, §7.6 (multi-turmas), §7.7 (guarda de desinscrição), §14 |
| `CEN-PRIVACY-*` (001–003) | §5.2 (minimização), §9, §10.4, §11.5, §13 |
| `CEN-PERF-*` (001–003) | §5.2 (paginação/desempenho), §7.1 (importação), §9.1, §10.4, §13 |
| `CEN-SELECTION-*` (001–018) | §6.8.1 (5 estados, preterir vs. desligar, unicidade), §7.2–7.3, §8 (frequência na confirmação), §4.14 |
| `CEN-FREQUENCY-*` (001–011) | §6.9, §7.5 (janela mensal), §11.3 (URLs assinadas temporárias) |
| `CEN-TUTOR-*` (001–011) | §6.10, §7.3 (desligamento), §7.4 (voluntário) |
| `CEN-CERTIFICATE-*` (001–007) | §6.11 (Atestado de Monitoria, modalidades, protocolo), §12 (LaTeX) |
| `CEN-SELFEVAL-*` (001–015) | §6.13, §11.3 (link assinado temporário e uso único), §14 |
| `CEN-INSEVAL-*` (001–010) | §6.14, §11.3, §14 |
| `CEN-MAILTEMPLATE-*` (001–013) | §6.12, §11.1, §14 |
| `CEN-EMAIL-*` (001–016) | §6.15, §11.1–11.3 |
| `CEN-USER-*` (001–010) | §2.3, §6.16, §14 |
| `CEN-REPORT-*` (001–007) | §6.18, §12 |
| `CEN-JOB-*` (001–002) | §9.1, §6.19 |
| `CEN-KERNEL-*` (001–008) | §8 (scheduler dedicado, catch-up, `closeFinishedTerms`) |
| `CEN-CMD-*` (001–010) | §10.1–10.2 |
| `CEN-REPLICADO-*` (001–009) | §13 |
| Auditoria (`AuditLogScenarioTest`, `AuditLogTest`) | §4.23 (schema imutável, `AuditLogger`), §5.1 (serviço transversal), §15 (Gate `visualizar auditoria`) |
| Integridade referencial (`ReferentialIntegrityTest`) | §4.4–§4.22 (FKs `restrict`, unique de avaliações/cursos, exceção de bolsas), `database/diagnostics/orphans.sql` |
| Exclusão de cadastros (`DeletionGuardScenarioTest`) | §5.1 (`DeletionGuard`), §6.1–§6.8 (`destroy` reais), §7.1/§7.3 (bloqueio por histórico), modal `partials.deleteConfirm` |
| Ordem de escrita e departamento (`WriteOrderTest`) | §5.1 (ordem canônica autorizar→validar→transação→escrever), §6.4/§6.6/§6.8/§6.10, §15 (`DepartmentScope`/`department_id`) |
| Elegibilidade de inscrição (`EnrollmentEligibilityTest`) | §6.6 (limite por `coddis`, histórico obrigatório), §6.8 (`selectUnenrolled`), §15 (`dispensar histórico escolar`), §14 |
| Paridade `create()`→`store()` (`StoreValidationParityTest`) | §6.4 (solicitação), §6.6 (inscrição), §14 (`TEC-03`) |
| Ciclo de confirmação da seleção (`SelectionConfirmationScenarioTest`) | §4.14 (colunas/`vigente`/`UNIQUE`), §6.8 (`store`/`confirm`/`decline`), §6.11 (atestado), §11 (`NotifyStudentAboutSelectionConfirmation`) |
| Ciclo de vida da seleção (`SelectionLifecycleScenarioTest`) | §4.14 (unicidade), §6.8 (Preterir/Desligar), §6.10 (`revoke`), §7.2/§7.3 (reeleição) |
| Fronteiras de calendário (`CalendarBoundaryTest`) | §3.1 (23:59:59 em `America/Sao_Paulo`), §7, §8 (`CalendarWindow`) |
| Escopo de turma por período (`SchoolClassTermScopeTest`) | §4.4 (unique com `school_term_id`), §6.2 (`store`/`import`/`search` escopados), §7 (`SchoolTermLocator`) |

**Totais:** 26 grupos de cenários, **243 cenários** (distribuídos por: 22 Período Letivo, 16 Turma, 6 Docente, 18 Solicitação, 4 Aluno, 7 Histórico, 16 Inscrição, 18 Seleção, 11 Frequência, 11 Monitor, 7 Atestado, 15 Autoavaliação, 10 Aval. Docente, 13 Modelo de E-mail, 16 Disparo de E-mails, 10 Usuário, 7 Relatório, 2 Jobs, 8 Kernel, 10 Comandos, 9 Replicado, 1 Acessibilidade e 6 Privacidade/Desempenho).

---

*Fim do documento. Atualizado em 2026-11-28 conforme o Consolidado Oficial de Decisões. A geração original a partir de `docs/TECHNICAL_DOCUMENTATION.md` é de 2026-08-21.*