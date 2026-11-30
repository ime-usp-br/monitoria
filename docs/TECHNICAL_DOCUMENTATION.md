# Sistema de Monitoria — Documentação Técnica

**Projeto:** Sistema de Monitoria do IME (Instituto de Matemática e Estatística, USP)
**URL:** https://monitoria.ime.usp.br
**Stack:** Laravel 13 (PHP ^8.5), MariaDB 10.5 (legado, mantido por decisão), Spatie Permission, `uspdev/senhaunica-socialite`, `uspdev/replicado`, `ismaielw/laratex`, `romanzipp/laravel-queue-monitor`, Vite.

Este documento é uma referência técnica exaustiva, derivada diretamente da análise do código-fonte. Ele detalha todas as funcionalidades e mapeia todos os fluxos de trabalho, servindo como base primária para a geração de testes baseados em cenários.

---

## Sumário

1. [Visão Geral do Domínio](#1-visão-geral-do-domínio)
2. [Atores, Papéis e Permissões](#2-atores-papéis-e-permissões)
3. [Períodos do Sistema e Regras de Negócio](#3-períodos-do-sistema-e-regras-de-negócio)
4. [Modelo de Dados (Dicionário de Dados)](#4-modelo-de-dados-dicionário-de-dados)
5. [Arquitetura e Fluxo de Requisições](#5-arquitetura-e-fluxo-de-requisições)
6. [Referência Funcional por Módulo](#6-referência-funcional-por-módulo)
7. [Fluxos de Trabalho Detalhados](#7-fluxos-de-trabalho-detalhados)
8. [Tarefas Automatizadas / Agendadas (Kernel)](#8-tarefas-automatizadas--agendadas-kernel)
9. [Jobs e Filas em Segundo Plano](#9-jobs-e-filas-em-segundo-plano)
10. [Comandos do Console](#10-comandos-do-console)
11. [Sistema de E-mails (Modelos e Disparos)](#11-sistema-de-e-mails-modelos-e-disparos)
12. [Relatórios e Geração em LaTeX](#12-relatórios-e-geração-em-latex)
13. [Integração com o Replicado (Banco Acadêmico da USP)](#13-integração-com-o-replicado-banco-acadêmico-da-usp)
14. [Referência de Validação (Form Requests)](#14-referência-de-validação-form-requests)
15. [Matriz de Autorização](#15-matriz-de-autorização)
16. [Fundação para Testes / Checklist de Cenários](#16-fundação-para-testes--checklist-de-cenários)

---

## 1. Visão Geral do Domínio

O sistema faz a **gestão acadêmica e administrativa do Programa de Monitoria do IME-USP**. Ele cobre oferta de turmas, solicitação docente, inscrição discente, seleção pela Comissão, confirmação/recusa do aluno, frequência, avaliações, relatórios e emissão do **Atestado de Monitoria**.

**Bolsas (`DEC-01`):** o sistema **não** gerencia a distribuição financeira das bolsas. Registra apenas (a) se a monitoria é **bolsista (remunerada)** ou **voluntária** e (b) a **declaração informativa de outras bolsas externas** (PAE, PEEG, PAPI, Pós do IME, Outras). Valores, cotas orçamentárias, folha de pagamento e fonte pagadora ficam fora do sistema, nos processos próprios da USP.

O ciclo é organizado em **Períodos Letivos** (1° e 2° semestres). A partir da `DEC-07B`, o Período Letivo opera em **3 estados** (ver Seção 3):

1. **Em Preparação** — organização do próximo semestre: importação/cadastro de turmas, solicitações docentes, envio de histórico escolar, inscrições, seleção e confirmação dos futuros monitores.
2. **Em Andamento** — aulas em curso: registro de frequências, desligamentos, avaliações, atestados de vínculo em andamento e seleções de reposição.
3. **Encerrado** — consulta histórica, relatórios, atestados de conclusão e eventual janela residual de avaliação regida pela própria data final.

O sistema integra-se com o **Replicado** (banco acadêmico central da USP) para obter pessoas (alunos, docentes), turmas, departamentos, cursos, horários e estimativas de matrículas, por meio de uma camada de acesso centralizada (Seção 13).

---

## 2. Atores, Papéis e Permissões

A autorização é implementada com **Spatie Permission** e verificada nos controllers via `Gate::allows('<permissão>')` ou diretamente com `Auth::user()->hasRole(...)`. Existem **6 Policies reais** registradas em `AuthServiceProvider`: `EnrollmentPolicy`, `InstructorEvaluationPolicy`, `RequisitionPolicy`, `SchoolClassPolicy`, `SchoolRecordPolicy` e `SelfEvaluationPolicy`. A autorização principal continua inline nos controllers, e as Policies cobrem regras complementares de propriedade e permissão (Seção 15).

> **Implementado no `P2-C01` (`DEC-23`):** as 4 Policies sem uso efetivo
> (`FrequencyPolicy`, `RecommendationPolicy`, `SelectionPolicy`, `StudentPolicy`)
> foram removidas junto com os stubs correspondentes. A documentação da
> Seção 15 é a matriz normativa única (`DEC-11`).

### 2.1 Papéis

| Papel | Descrição |
|-------|-----------|
| `Administrador` | Acesso total; possui **todas** as permissões. Único autorizado a atribuir/remover o papel de Administrador e a editar o código/variáveis dos modelos de e-mail. Também é atribuído automaticamente para codpes listados em `LOG_AS_ADMINISTRATOR`. |
| `Secretaria` | Equipe da Seção de Estágio e Monitoria; amplo acesso operacional, incluindo frequências (com auditoria), seleção/desligamento, relatórios, atestados e usuários (exceto Admin, com auditoria). Tem exclusividade para alterar bolsista/voluntário após a seleção e autonomia para editar, transferir o docente responsável ou excluir solicitações (`DEC-11`, `DEC-12B`). |
| `Docente` | Professor; cria/edita solicitações, registra frequência e avalia monitores **apenas das turmas que ministra**. Não pode alterar a lista de professores da turma nem criar turma fora do departamento. |
| `Aluno` | Estudante; envia histórico escolar, gerencia inscrições dentro da janela, confirma/recusa seleção, preenche autoavaliação e solicita **Atestado de Monitoria**. |
| ~~`Monitor`~~ | Papel legado sem uso, **removido pela `DEC-11`**: saiu do seeder e a migration `2026_11_29_000009_remove_legacy_monitor_role` limpa `roles`/`model_has_roles`/`role_has_permissions`. Monitores são alunos com `Selection` ativa, não um papel. |
| `Presidente de Comissão` | Visualiza inscritos, históricos, monitores, relatórios e avaliações de **todos os departamentos**; tem permissão efetiva para selecionar e preterir monitores em qualquer departamento (`DEC-11`, `DEC-16`). |
| `Vice Presidente de Comissão` | Visualiza inscritos, históricos, monitores, relatórios e avaliações de **todos os departamentos**. |
| `Membro Comissão` | Membro da comissão de monitoria; seleciona e pretere monitores **estritamente dentro do próprio departamento**. Pode acumular docência, com registro em auditoria. |

**Implementado no `P1-C01` (`DEC-11` / `DEC-16`):** o papel `Monitor` foi
removido; o `Presidente de Comissão` recebeu `Selecionar monitor`/`Preterir
monitor` com escopo `global`; `Vice` mantém a visão global sem selecionar;
`Membro Comissão` seleciona/pretere apenas no próprio departamento. A permissão
de frequência continua com Docente (escopo `proprio`) e Secretaria (escopo
`global`), e a lista de docentes elegíveis é a **atual** da turma.

### 2.2 Permissões (matriz única em `config/permissions.php`)

O seeder deixou de manter listas paralelas: `config/permissions.php` declara a
lista canônica de permissões, os papéis e o escopo (`global`, `departamento`,
`proprio`). `App\Support\PermissionMatrix` é a fachada usada pelo seeder e pelos
testes; `RolesAndPermissionsSeeder` apenas materializa a matriz.

Lista canônica: `visualizar menu de configuração`, `editar usuario`, `visualizar periodo letivo`, `criar periodo letivo`, `editar periodo letivo`, `deletar periodo letivo`, `visualizar turma`, `criar turma`, `editar turma`, `deletar turma`, `importar turmas do replicado`, `buscar turmas`, `visualizar solicitação de monitor`, `criar solicitação de monitor`, `editar solicitação de monitor`, `deletar solicitação de monitor`, `visualizar docente`, `criar docente`, `editar docente`, `deletar docente`, `visualizar inscrição`, `fazer inscrição`, `editar inscrição`, `deletar inscrição`, `baixar histórico escolar`, `dispensar histórico escolar`, `Selecionar monitor`, `Preterir monitor`, `Disparar emails`, `registrar frequencia`, `gerar relatorio`, `visualizar monitores`, `visualizar todos inscritos`, `Emitir Atestado`, `Editar E-mails`, `Visualizar auto avaliações`, `Visualizar avaliações dos docentes`, `visualizar monitor de fila`.

Veja a [Seção 15 — Matriz de Autorização](#15-matriz-de-autorização) para saber quais papéis possuem cada permissão.

### 2.3 Atribuição Automática de Papéis (Model `User`)

- Em todo `User->save()`, o hook estático `booted()` executa:
  1. `syncAdministratorRole()`: concede **e revoga** o papel `Administrador`
     conforme o `codpes` esteja ou não em `LOG_AS_ADMINISTRATOR`, registrando a
     mudança em `audit_logs` (`user.roles_changed`). A edição explícita de
     papéis pela tela de usuários usa `User::withoutAutomaticRoleSync()` para
     não desfazer a decisão do operador.
  2. `syncVinculoRoles()` é chamada: com base nos **vínculos** obtidos do
     Replicado (`getVinculosFromReplicadoByCodpes`), os papéis `Aluno` (vínculos
     ALUNOGR/ALUNOPOS/ALUNOPOSESP) e `Docente` (SERVIDOR com `tipfnc=Docente`)
     são atribuídos/removidos para corresponder ao vínculo atual (idempotente).
- No login, se um usuário com papel `Aluno` não possui registro correspondente em `Student` (por `codpes`), um é criado automaticamente a partir do Replicado (`MainController@index`). O mesmo vale para usuários `Docente` sem registro em `Instructor`.
- A revogação de `Administrador` quando o `codpes` sai de
  `LOG_AS_ADMINISTRATOR` está implementada (`P1-C01`), sempre com auditoria.

> **Implementado (`P1-C03`, `DEC-12`):** a sincronização de vínculos tolera
> queda do Replicado (erro/indisponibilidade **não remove** papéis; registra
> warning), escolhe o vínculo **ativo mais recente** (matrícula restabelecida,
> pós-graduação e transição aluno→docente), prioriza o **nome social** via
> `nome_exibicao` e mantém `codpes` único em `users`/`students`/`instructors`.

---

## 3. Períodos do Sistema e Regras de Negócio

### 3.1 Modelo normativo: 3 estados do Período Letivo (`DEC-07`, `DEC-07B`)

O sistema **deixa de assumir um único semestre "Aberto" global** e passa a operar cada `SchoolTerm` em um dos 3 estados abaixo:

| Estado | Máximo | Funcionalidades permitidas |
|---|---|---|
| **Em Preparação** | 1 por vez | Importação/cadastro de turmas, solicitações docentes, envio de histórico escolar, inscrições e seleção/confirmação dos monitores do próximo semestre. |
| **Em Andamento** | 1 por vez | Aulas em curso: registro de frequências, desligamentos, avaliações, atestados de vínculo em andamento e seleções de reposição. |
| **Encerrado** | sem limite | Consulta, relatórios, atestados de conclusão e eventual janela residual de avaliação regida pela própria data final. |

- A preparação do próximo semestre pode ocorrer **simultaneamente** ao semestre atual em andamento (`DEC-07B`).
- Cada tela e funcionalidade opera explicitamente sobre o semestre correspondente à sua etapa. Telas administrativas exibem o seletor do semestre na URL e no cabeçalho.
- A conclusão automática de um semestre **Em Andamento** transforma `Ativo` → `Concluído` quando sua data final é atingida, com **recuperação de atrasos** pelo agendador dedicado (`DEC-07`).
- **Implementação (`P0-C07`):** `SchoolTermService` centraliza `create`, `update`, `transition` e `assertSingleState`; toda escrita de período passa pelo serviço dentro de transação com `AuditLogger`.
- A coluna gerada `school_terms.status_slot` (1 = Em Preparação, 2 = Em Andamento, NULL = Encerrado) tem índice `UNIQUE`, garantindo no banco no máximo 1 período por slot. A migration faz reconciliação manual e falha se o banco legado já tiver duplicidade.
- `store` **não sobrescreve** `(year, period)`: criação duplicada é rejeitada com aviso; alterações só ocorrem via `Editar` (`update`), com auditoria. Transições normais são `Em Preparação → Em Andamento → Encerrado`; reabertura/ajuste fora da ordem exige Administrador e justificativa.

As janelas de datas continuam controlando o acesso:

| Método de período | Regra |
|-------------------|-------|
| `isRequisitionPeriod()` | `start_date_requisitions <= now() <= end_date_requisitions` |
| `isEnrollmentPeriod()` | `start_date_enrollments <= now() <= end_date_enrollments` |
| `isEvaluationPeriod()` (estático) / `isInEvaluationPeriod()` (instância) | `start_date_evaluations <= now() <= end_date_evaluations` |

- **Fundação implementada (`P0-C03`):** `app/Enums/SchoolTermStatus.php` define
  `EmPreparacao`, `EmAndamento` e `Encerrado`, com `label()`, `values()`,
  `fromLegacy()` e o mapeamento `Aberto`→`Em Andamento` / `Fechado`→`Encerrado`.
  A migration `normalize_legacy_statuses` normaliza os dados existentes e tem
  `down()` reversível. `SchoolTerm::status_enum` expõe o Enum sem quebrar a
  coluna legada `status`.
- **Datas civis inclusivas (`P0-C08`):** todas as janelas valem **até 23:59:59 do último dia**, no fuso `America/Sao_Paulo`; `CalendarWindow` centraliza `endOfDayInclusive`, `isOpen` e `timezone`, usado por `SchoolTerm` e pelos helpers de turma.
- **Sem singleton de período (`P0-C08`):** `SchoolTermLocator` resolve o período por etapa (`turmas`/`solicitacao`/`inscricao`/`selecao` = Em Preparação com fallback Em Andamento; `frequencia`/`desligamento`/`avaliacao` = Em Andamento; `encerrado`/`atestado`/`relatorio` = Encerrado/`periodoId`), com memoização por instância, e substitui os usos de `getOpenSchoolTerm()`.
- **Proibição de sobrescrita silenciosa:** o formulário de cadastro **rejeita** um `(ano, semestre)` que já exista (`P0-C07`). Alterações em período existente só pela função **Editar**, com confirmação e registro em auditoria.
- **Edital com link público e compartilhável:** o download do Edital passa a ser um **link `GET` direto, estável e compartilhável pelo identificador do semestre** (`DEC-23`, planejado para `P1-C01`).
- **Mutators:** os campos de data de `SchoolTerm` são armazenados/recuperados no formato `d/m/Y`; datas de início usam `startOfDay` e datas de fim `endOfDay`, e os accessors retornam `d/m/Y`.

> **Implementado (`P0-C07`/`P0-C08`):** duplicidade rejeitada sem `updateOrCreate`, janelas inclusivas até 23:59:59 em `America/Sao_Paulo` e resolução explícita de período por etapa. O link `GET` estável do edital permanece no `P1-C01`.

---

## 4. Modelo de Dados (Dicionário de Dados)

Abaixo, cada tabela com colunas e restrições. Todas as tabelas possuem `created_at`/`updated_at`, salvo indicação.

> **Nota (`DEC-05`, implementada no `P0-C05`):** todas as FKs de histórico acadêmico usam `ON DELETE RESTRICT`; excluir período, turma, aluno, docente ou solicitação com vínculos é bloqueado no banco. As únicas cascatas remanescentes pertencem a tabelas de apoio/framework e ao catálogo de bolsas (`model_has_scholarships`). Diagnóstico prévio em `database/diagnostics/orphans.sql` e rollback de desenvolvimento documentado em `docs/deploy/README.md`.

### 4.1 `users`
`id` PK; `name`; `nome_social` (nullable, `P1-C03`); `email` (única); `email_verified_at` nullable; `password` (nullable após migração senhaunica); `remember_token`; `codpes` (inteiro, adicionado depois; **único**, `P1-C03`); timestamps.

> **Implementado (`P1-C03`, `DEC-12`):** `codpes` é **único** em `users`, `students` e `instructors`; a migration de deduplicação reatribui todas as FKs antes de excluir duplicatas (mantendo o registro de maior id) e o diagnóstico prévio está em `database/diagnostics/duplicate_codpes.sql`. Mudança de nome no Replicado atualiza o registro existente (sem duplicar pessoa). O nome social (`nome_social`) tem prioridade via accessor `nome_exibicao`.

### 4.2 `school_terms`
`id` PK; `year` (uint); `period`; `status`; `max_enrollments` (int); `public_notice_file_path` (nullable); `started_at`; `finished_at`; `start_date_requisitions`; `end_date_requisitions`; `start_date_enrollments`; `end_date_enrollments`; `start_date_evaluations` (adicionado depois); `end_date_evaluations` (adicionado depois). **Única: `(year, period)`.** (Coluna `evaluation_period` removida.)

`status` armazena os valores canônicos **Em Preparação**, **Em Andamento** e **Encerrado** (`SchoolTermStatus`). A migration `normalize_legacy_statuses` converteu `Aberto`→`Em Andamento` e `Fechado`→`Encerrado`; o accessor `status_enum` aceita os dois vocabulários durante a transição. A migration `school_terms_three_states` adiciona a coluna gerada `status_slot` (`Em Preparação`→1, `Em Andamento`→2, `Encerrado`→NULL) com índice único, garantindo no máximo 1 período por estado operacional (`P0-C07`). As datas finais são inclusivas até 23:59:59 em `America/Sao_Paulo` (correção comportamental no `P0-C08`).

### 4.3 `departments`
`id` PK; `codset` (única); `nomabvset`; `nomset`; `sglund`; `nomund`.

### 4.4 `school_classes`
`id` PK; `school_term_id` FK→school_terms (`restrict`); `department_id` FK→departments (`restrict`); `codtur`; `tiptur` nullable; `nomdis` nullable; `coddis`; `dtainitur` nullable; `dtafimtur` nullable. **Única: `(codtur, coddis, school_term_id)`** desde o `P0-C08`, permitindo a mesma turma em semestres distintos.

### 4.5 `instructors`
`id` PK; `department_id` FK→departments (`restrict`); `codpes` (**único**, `P1-C03`); `nompes`; `nome_social` (nullable); `codema`. A antiga única `(codpes, nompes)`, redundante com `codpes`, foi **removida** pela migration `2026_11_29_000030_drop_redundant_indexes_and_tables` (`ETP-049`).

### 4.6 `class_schedules`
`id` PK; `diasmnocp`; `horent`; `horsai`. **Única: `(diasmnocp, horent, horsai)`.**

### 4.7 Tabelas pivô (declaradas sem restrição de FK)
- `instructor_school_class` — `instructor_id`, `school_class_id`
- `class_schedule_school_class` — `class_schedule_id`, `school_class_id`
- `activity_requisition` — `activity_id`, `requisition_id`

### 4.8 `requisitions`
`id` PK; `instructor_id` FK→instructors (`restrict`); `school_class_id` FK→school_classes (`restrict`); `requested_number` (int); `priority` (string); `comments` (texto, adicionado depois). **Única: `(instructor_id, school_class_id)`.**

> **Turmas multi-docente (`P0-C11`, `DEC-04`):** `SchoolClass::requisition` é um `hasOne` e **não** representa turmas com 2+ solicitações. Ao criar/preterir/desligar/reeleger, a `requisition_id` é resolvida explicitamente por `RequisitionResolver`: respeita `requisition_id` informado (validando que pertence à turma), prefere a solicitação do próprio docente ator e, caso contrário, a de maior `priority` (desempate pelo `id` mais recente).

### 4.9 `activities`
`id` PK; `description` (única). Atividades padrão semeadas: `Atendimento a alunos`, `Correção de listas de exercícios`, `Fiscalização de provas`.

### 4.10 `students`
`id` PK; `codpes` (**único**, `P1-C03`); `nompes`; `nome_social` (nullable); `codema`. A antiga única `(codpes, nompes)`, redundante com `codpes`, foi **removida** pela migration `2026_11_29_000030_drop_redundant_indexes_and_tables` (`ETP-049`).

### 4.11 `enrollments`
`id` PK; `school_class_id` FK→school_classes (`restrict`); `student_id` FK→students (`restrict`); `voluntario` (bool, default 0); `disponibilidade_diurno` (bool, default 0); `disponibilidade_noturno` (bool, default 0); `preferencia_horario`; `observacoes` (texto nullable, era string, alterada). **Única: `(school_class_id, student_id)`.**

### 4.12 `school_records`
`id` PK; `student_id` FK→students (`restrict`); `schoolterm_id` FK→school_terms (`restrict`); `file_path`. **Única: `(student_id, schoolterm_id)`.**

### 4.13 `recommendations`
`id` PK; `student_id` FK→students (cascade); `requisition_id` FK→requisitions (cascade). **Única: `(student_id, requisition_id)`.**

### 4.14 `selections`
`id` PK; `student_id` FK→students (`restrict`); `school_class_id` FK→school_classes (`restrict`); `school_term_id` FK→school_terms (`restrict`, denormalizado da turma); `enrollment_id` FK→enrollments (`restrict`); `requisition_id` FK→requisitions (`restrict`); `selecionado_sem_inscricao` (bool default 0); `codpescad` (int — codpes de quem cadastrou); `dtafimvin` (string nullable); `sitatl` (string nullable); `motdes` (string(512) nullable — motivo do desligamento); `confirm_sent_at`, `confirmed_at` e `declined_at` (timestamps nullable); `vigente` (coluna gerada: `1` para `Aguardando Confirmação`/`Selecionado`/`Ativo`, `NULL` nos demais estados).

**Unicidade (`P0-C11`, `DEC-04`):** índices únicos `(student_id, school_term_id, vigente)` e `(student_id, school_class_id, vigente)`. MariaDB 10.5 não tem índice único parcial; como vários `NULL` são permitidos, a coluna gerada `vigente` garante **no máximo 1 monitoria vigente por aluno/semestre** e **1 por aluno/turma**. `Selection::booted()` preenche `school_term_id` a partir da turma quando ausente.

Estados oficiais (`SelectionStatus`): `Aguardando Confirmação`, `Recusado`, `Ativo`, `Concluído` e `Desligado`. `Selection::status_enum` e `SelectionStatus::fromLegacy()` aceitam `Selecionado`→`Aguardando Confirmação` e `Concluido`→`Concluído`; a migration `normalize_legacy_statuses` já converteu `Concluido` para `Concluído`. `SelectionStatusMachine` define as transições e as regras de Preterir/Desligar/Reeleger. `Selection::isOverdueConfirmation()` usa `confirm_sent_at + 3 dias` como prazo **informativo**.

> **Implementado no `P0-C11`/`P0-C12` (`DEC-03`/`DEC-04`):** colunas de confirmação, `school_term_id`, coluna gerada `vigente` e índices únicos; eleição nasce `Aguardando Confirmação` sem frequências; confirmação/recusa atômicas e auditadas; `school_class_id`/`school_term_id` explícitos; **sem limpeza destrutiva** (re-seleção vigente é bloqueada); reeleição após desligamento/recusa cria **novo registro**; "não inscrito" grava `selecionado_sem_inscricao=1`, `codpescad` e `motivo_sem_inscricao='eleicao_sem_inscricao'`; turmas multi-docente vinculam a solicitação correta (`RequisitionResolver`).

### 4.15 `frequencies`
`id` PK; `school_class_id` FK→school_classes (`restrict`); `school_term_id` FK→school_terms (`restrict`, denormalizado da turma e preenchido por `Frequency::booted()`); `student_id` FK→students (`restrict`); `month` (int); `registered` (bool default false). **Única: `(student_id, school_class_id, month)`.**

**Semestre e retificação (`P0-C13`, `DEC-07`):** a migration `add_school_term_to_frequencies` preenche `school_term_id` a partir da turma e o torna `NOT NULL` com FK `restrict`. `FrequencyService::assertEditable()` exige monitoria `Ativo`, período `Em Andamento`, mês letivo válido (março–junho no 1º semestre; agosto–novembro no 2º) e liberação a partir do dia 20. Meses passados continuam editáveis enquanto o período estiver `Em Andamento` (retificação retroativa auditada); depois de `Encerrado`, qualquer `PATCH` é bloqueado.

### 4.16 `scholarships` (sem timestamps)
`id` PK; `name`. Anexada via morfismo a `Enrollment` e `Requisition` através de `model_has_scholarships`.

### 4.17 `model_has_scholarships`
`scholarship_id` FK→scholarships (cascade); `model_type`; `model_id`. PK `(scholarship_id, model_id, model_type)`.

### 4.18 `courses`
`id` PK; `student_id` FK→students (`restrict`); `schoolterm_id` FK→school_terms (`restrict`); `nomcur`; `nomund`; `sglund`. **Única: `(student_id, schoolterm_id)`.** Armazena o curso (graduação/pós-graduação) de cada aluno por período (oriundo do Replicado), sem duplicatas.

### 4.19 `mail_templates`
`id` PK; `name`; `mail_class`; `description` (varchar 256); `sending_frequency`; `sending_date` (string nullable); `sending_hour` (string nullable); `active` (bool default false); `subject` (varchar 256); `body` (varchar 8192).

### 4.20 `self_evaluations`
`id` PK; `selection_id` FK→selections (`restrict`, única); `student_amount` (uint); `homework_amount` (uint); `secondary_activity` (texto nullable); `workload` (uint); `workload_reason` (texto nullable); `comments` (texto nullable).

### 4.21 `instructor_evaluations`
`id` PK; `selection_id` FK→selections (`restrict`, única); `ease_of_contact`; `efficiency`; `reliability`; `overall` (todos uintTinyInt); `comments` (texto nullable).

Avaliações e registros de curso têm vínculo formal de integridade
(`selection_id` e `(student_id, schoolterm_id)` com FK `restrict` e índice
único), eliminando órfãos e impedindo duplicatas ou cascatas destrutivas
(`DEC-05`).

### 4.22 Tabelas de apoio (framework)
`failed_jobs`, `jobs`, `queue_monitor` (romanzipp) e as tabelas de permissão do Spatie (`permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions`). A tabela `password_resets` foi removida (`DEC-25`). A tabela `personal_access_tokens` e o pacote `laravel/sanctum` foram **removidos** (`ETP-049`): não existe rota de API nem consumidor de tokens pessoais.

> **Dono explícito de `queue_monitor` (`ETP-049`):** é escrita pelos jobs monitorados (`ProcessGetSchoolClassesFromReplicado` e demais jobs enfileirados), lida por `MonitorController@getImportSchoolClassesJob` (rota `GET /monitor/getimportschoolclassesjob`) e podada por `App\Console\Commands\PruneOperationalDataCommand` conforme `config/queue-monitor.php` (`retention_days`, default 14, `QUEUE_MONITOR_RETENTION_DAYS`). Jobs em execução nunca são removidos; a tabela é mantida de forma deliberada, não é resíduo.

> **Exceção de cascata (`DEC-05`):** `model_has_scholarships.scholarship_id` mantém
> `ON DELETE CASCADE` apenas em relação ao catálogo de bolsas; não é histórico
> acadêmico e a remoção do vínculo acompanha a extinção da bolsa.

> **Implementado no `P2-C03` (`DEC-25`):** a tabela sem uso `password_resets` foi removida pela migration `2026_11_29_000014_drop_unused_password_resets_table`.

### 4.23 Trilha de auditoria (`DEC-05`) — implementada

Tabela `audit_logs`: `id`; `actor_id` (FK→users, `restrict`, nullable); `actor_codpes` (string, `''` para ações de sistema); `action` (string, index); `entity_type` (classe do modelo); `entity_id` (unsignedBigInteger, nullable); `before`/`after` (JSON nullable, apenas campos relevantes); `ip`/`user_agent` (nullable); `created_at` (index). **Sem `updated_at`.**

- O model `App\Models\AuditLog` tem `$timestamps = false`, `$guarded = []` e sobrescreve `save()`/`delete()` para lançar `RuntimeException` após a criação; a única porta de escrita é `AuditLog::record()`.
- `App\Services\AuditLogger` expõe `selectionCreated`, `selectionConfirmed`, `selectionRefused`, `selectionPreterided`, `selectionDismissed`, `frequencyChanged`, `schoolTermCreated/Updated`, `requisitionChanged`, `rolesChanged`, `emptyRecordDeleted`, `historyDownloaded`, `reportDownloaded` e `certificateRequested`. Os métodos resolvem o ator autenticado, o IP/User-Agent e filtram `before/after` para não gravar senha, token ou PII desnecessária.
- A escrita ocorre na mesma transação da ação auditada; rollback remove o log junto com a operação.
- O Gate `visualizar auditoria` permite Admin/Secretaria; a tela de consulta entra no `P1-C09`.
- **`certificate_requests` (`P0-C14`):** registro imutável da solicitação de Atestado de Monitoria (`selection_id`, solicitante, `school_term_id`, `requested_at`, `protocol` único, `status`, `outbox_id`/`email_message_id` reservados para a caixa de saída). A criação e o `certificate.requested` ocorrem na mesma transação.

> **Contrato de payload (`ETP-049`, `DTC-015`):** `audit_logs.before`/`after` guardam um objeto JSON `{campo: valor}` com apenas os campos relevantes da entidade antes/depois da ação; `NULL` quando o evento não altera estado ou não há diff, e nunca senha/token/PII dispensável. `mail_outbox.payload` é um envelope JSON versionado por `payload_version`: `>= 1` usa `{"version":1,"mailable":"<classe>","payload":"<base64 do mailable serializado>"}`; `0` identifica linha legada com o mailable serializado diretamente. A restauração só aceita as classes de `MailOutboxPayload::ALLOWED_CLASSES` (`allowed_classes` fechado). O comentário das colunas é aplicado pela migration `2026_11_29_000031_add_payload_contract_comments`.

A retenção tem 2 camadas: (1) histórico acadêmico oficial preservado em longo prazo; (2) anexos e dados operacionais temporários com substituição/limpeza programada e parametrizável, incluindo PDFs de histórico escolar antigos, logs técnicos (30 a 90 dias) e registros antigos de fila.

### 4.24 Nomes legados funcionais mantidos (`DEC-25`)

- A coluna `schoolterm_id` (sem underscore entre `school` e `term`) é mantida
  em `courses` e `school_records` por compatibilidade com o banco em produção.
  Não há renomeação cosmética; consultas e índices usam exatamente esse nome.
- A rota `/schoolRecords` (camel case) é mantida para os fluxos de histórico
  escolar. Renomeá-la quebraria links e favoritos em uso; a documentação usa
  o nome real da rota, não uma forma "corrigida" inexistente.

---

## 5. Arquitetura e Fluxo de Requisições

- **Rotas:** todas as rotas da aplicação estão em `routes/web.php` (grupo de middleware web). Não há grupo de API nem `/api/user`; o canal de broadcast e o `BroadcastServiceProvider` foram removidos (`DEC-23`). Uma rota de console `inspire` (closure) em `routes/console.php`. Há também `POST /csp-report` (`CspReportController`, com `throttle:30,1`), que valida `Content-Type` (`application/csp-report`, `application/reports+json` ou `application/json`) e o schema do relatório, registra relatórios válidos sanitizados em `csp_report` e registra corpo inválido de forma observável em `csp_report_invalid` (`ETP-033`).
- **Edital (`DEC-23`):** o download é um link `GET /schoolterms/{schoolterm}/edital` (`schoolterms.publicNotice`), público, estável e compartilhável por semestre, sem parâmetro de caminho.
- **Controllers** validam via Form Requests, verificam autorização via `Gate::allows`/`hasRole` e renderizam views Blade ou retornam JSON.
- **Views** ficam em `resources/views`, baseadas em `parent.blade.php` (laravel-usp-theme). Subpastas espelham os recursos.
- **Jobs** para operações longas (importação de turmas) com monitoramento de progresso via queue-monitor. A importação do banco antigo foi **removida** (`DEC-09`).
- **Comandos Artisan** para comparar/sincronizar dados com o Replicado.

### Mapa de Rotas → Controller (rotas web)

| Método | URI | Controller@método | Nome |
|--------|-----|-------------------|------|
| GET | `/` | MainController@index | home |
| GET | `/users/loginas` | UserController@loginas | users.loginas |
| GET | `/users/search` | UserController@search | users.search |
| RES | `/users` | UserController (index/edit/update) | users |
| RES | `/schoolterms` | SchoolTermController (exceto show) | schoolterms |
| GET | `/schoolterms/{schoolterm}/edital` | SchoolTermController@publicNotice | schoolterms.publicNotice |
| GET | `/schoolclasses/{schoolclass}/enrollments` | SchoolClassController@enrollments | schoolclasses.enrollments |
| GET | `/schoolclasses/search` | SchoolClassController@search | schoolclasses.search |
| PATCH | `/schoolclasses/import` | SchoolClassController@import | schoolclasses.import |
| GET | `/schoolclasses/{schoolclass}/electedTutors` | SchoolClassController@electedTutors | schoolclasses.electedTutors |
| RES | `/schoolclasses` | SchoolClassController | schoolclasses |
| GET | `/instructors/evaluations` | InstructorEvaluationController@instructorIndex | instructorevaluations.instructorIndex |
| GET | `/instructors/{instructor}/requisitions` | InstructorController@requisitions | instructors.requisitions |
| GET | `/instructors/search` | InstructorController@search | instructors.search |
| RES | `/instructors` | InstructorController (index/destroy) | instructors |
| RES | `/requisitions` | RequisitionController | requisitions |
| GET | `/students/selfevaluations` | SelfEvaluationController@studentIndex | selfevaluations.studentIndex |
| RES | `/students` | StudentController (index/destroy) | students |
| GET | `/enrollments/showAll` | EnrollmentController@showAll | enrollments.showAll |
| RES | `/enrollments` | EnrollmentController | enrollments |
| POST | `/schoolrecords/download` | SchoolRecordController@download | schoolrecords.download |
| RES | `/schoolRecords` | SchoolRecordController | schoolRecords |
| POST | `/selections/selectunenrolled` | SelectionController@selectUnenrolled | selections.selectunenrolled |
| GET | `/selections/{selection}/confirm` | SelectionController@confirmShow | selections.confirm |
| POST | `/selections/{selection}/confirm` | SelectionController@confirmStore | selections.confirmStore |
| POST | `/selections/{selection}/decline` | SelectionController@decline | selections.decline |
| GET | `/selections/{schoolclass}/enrollments` | SelectionController@enrollments | selections.enrollments |
| RES | `/selections` | SelectionController (exceto update) | selections |
| GET | `/monitor/getimportschoolclassesjob` | MonitorController@getImportSchoolClassesJob | — |
| GET | `/emails` | EmailController@index | emails.index |
| GET | `/emails/selections` | EmailController@indexSelections | emails.indexSelections |
| GET | `/emails/selectionConfirmations` | EmailController@indexSelectionConfirmations | emails.indexSelectionConfirmations |
| GET | `/emails/attendanceRecords` | EmailController@indexAttendanceRecords | emails.indexAttendanceRecords |
| GET | `/emails/selfEvaluations` | EmailController@indexSelfEvaluations | emails.indexSelfEvaluations |
| GET | `/emails/instructorEvaluations` | EmailController@indexInstructorEvaluations | emails.indexInstructorEvaluations |
| POST | `/emails/triggerSelections` | EmailController@triggerSelections | emails.triggerSelections |
| POST | `/emails/triggerSelectionConfirmations` | EmailController@triggerSelectionConfirmations | emails.triggerSelectionConfirmations |
| POST | `/emails/triggerAttendanceRecords` | EmailController@triggerAttendanceRecords | emails.triggerAttendanceRecords |
| POST | `/emails/triggerSelfEvaluations` | EmailController@triggerSelfEvaluations | emails.triggerSelfEvaluations |
| POST | `/emails/triggerInstructorEvaluations` | EmailController@triggerInstructorEvaluations | emails.triggerInstructorEvaluations |
| GET | `/frequencies/{schoolclass}/{tutor}` | FrequencyController@show | frequencies.show |
| GET | `frequencies/{frequency}` | FrequencyController@confirm | frequencies.confirm |
| PATCH | `frequencies/{frequency}` | FrequencyController@update | frequencies.update |
| GET | `frequencies` | FrequencyController@index | frequencies.index |
| POST | `/csp-report` | CspReportController | csp.report |
| GET | `/reports` | ReportController@index | reports.index |
| GET | `/v1/reports/external` | ReportController@external | reports.external.v1 (Bearer obrigatório em produção; envelope único — `DOS-020`/`DTC-009`) |
| GET | `/reports/external` | ReportController@external | reports.external (alias depreciado; responde `Deprecation`/`Sunset`) |
| POST | `/reports/make` | ReportController@make | reports.make |
| PATCH | `/tutors/turnintovolunteer/{selection}` | TutorController@turnIntoVolunteer | tutors.turnintovolunteer |
| PATCH | `/tutors/turnintononvolunteer/{selection}` | TutorController@turnIntoNonVolunteer | tutors.turnintononvolunteer |
| PATCH | `/tutors/revoke/{selection}` | TutorController@revoke | tutors.revoke |
| GET | `/tutors` | TutorController@index | tutors.index |
| GET | `/certificates` | CertificateController@index | certificates.index |
| GET | `/certificates/make/{selection}` | CertificateController@make | certificates.make (alvo Fase 2: `POST` com CSRF — `DEC-02`/`TEC-05`) |
| POST | `/mailtemplates/test` | MailTemplateController@test | mailtemplates.test |
| PATCH | `/mailtemplates/activate/{mailtemplate}` | MailTemplateController@activate | mailtemplates.activate (CSRF; `TEC-05`) |
| PATCH | `/mailtemplates/deactivate/{mailtemplate}` | MailTemplateController@deactivate | mailtemplates.deactivate (CSRF; `TEC-05`) |
| GET | `/mailoutbox` | MailOutboxController@index | mailoutbox.index (Secretaria/Admin) |
| PATCH | `/mailoutbox/{mailoutbox}/retry` | MailOutboxController@retry | mailoutbox.retry (somente falhas) |
| POST | `/mailoutbox/retry-failed` | MailOutboxController@retryFailed | mailoutbox.retryFailed (somente falhas) |
| RES | `/mailtemplates` | MailTemplateController | mailtemplates |
| RES | `/selfevaluations` | SelfEvaluationController | selfevaluations |
| RES | `/instructorevaluations` | InstructorEvaluationController | instructorevaluations |

### 5.1 Organização interna do código (`DEC-19`)

O sistema permanece um **monólito Laravel padrão**. A organização cirúrgica extrai classes de serviço/casos de uso apenas para os **5 fluxos críticos**:

1. **Seleção e Ciclo da Monitoria** — eleição, confirmação/recusa, preterição, desligamento, unicidade e elegibilidade.
2. **Frequência** — criação na confirmação, janela mensal, retificação e autorização por docentes da turma.
3. **Calendário e Transição de Semestres** — 3 estados, datas inclusivas, fechamento e catch-up.
4. **Comunicação e Caixa de Saída de E-mails** — fila, modelos, histórico e reenvio de falhas.
5. **Consultas de Relatório e Atestado** — dados prontos para PDF, sem SQL/Eloquent dentro dos templates LaTeX.

**Auditoria transversal (`P0-C04`):** `AuditLogger` registra os eventos críticos dos fluxos acima em `audit_logs` imutável, sempre na mesma transação da operação. Nenhum fluxo escreve auditoria por fora do serviço.

**Ordem canônica de escrita (`P0-C09`, `TEC-02`):** todos os `store`/`update`/`destroy` críticos seguem a ordem invariável *autorizar → validar pré-condições → abrir `DB::transaction` → escrever*. `SelectionController@store/selectUnenrolled`, `RequisitionController@store/update`, `EnrollmentController@store/update/destroy`, `SchoolClassController@store/update/import`, `UserController@update`, `SchoolRecordController@store/update`, `TutorController@revoke/turnInto*` e `SchoolTermService@create/update` só alteram dados depois das guardas e executam operações multi-tabela atomicamente. Falha em autorização ou pré-condição não deixa escrita parcial. Departamentos são comparados exclusivamente por `department_id` inteiro via `App\Services\DepartmentScope` (`sameDepartment`, `sameDepartmentId`, `instructorDepartment`), nunca por `==` entre instâncias Eloquent.

**Bloqueio de exclusão (`P0-C06`, `DEC-05`):** `DeletionGuard` é a fonte única de verdade sobre exclusão física. `canDelete(Model)` devolve `allowed`, `reason` e `dependencies`; todo `destroy()` real executa `Gate → DeletionGuard → DB::transaction → AuditLogger::emptyRecordDeleted → delete`. Cadastros com histórico são bloqueados no serviço e no banco (FKs `restrict`), e a UI mostra o motivo. O modal reutilizável `resources/views/partials/deleteConfirm.blade.php` resume a entidade e as dependências e confirma por **botão explícito** ("Excluir cadastro vazio"), sem digitação da palavra `EXCLUIR`.

Textos soltos de situação são substituídos por **Enums/constantes centralizadas** para: estados da monitoria (`Aguardando Confirmação`, `Recusado`, `Ativo`, `Concluído`, `Desligado`), estados do período letivo (`Em Preparação`, `Em Andamento`, `Encerrado`) e frequências de envio de e-mail.

> **Implementado (`P1-C06`, `DEC-19`):** os 5 serviços foram extraídos, os
> templates LaTeX recebem apenas DTOs (sem SQL/Eloquent) e os estados foram
> centralizados em Enums.

### 5.2 Decisões transversais de desempenho, privacidade, idioma e limpeza

- **Paginação (`DEC-18`):** listagens grandes (inscritos, monitores, turmas, frequências, atestados, usuários e docentes) usam **paginação no servidor obrigatoriamente combinada com busca/filtros no servidor**, para localizar qualquer aluno, número USP, disciplina ou docente em todas as páginas. O pool PHP-FPM é versionado e dimensionado para picos semestrais.

> **Implementado (`P1-C08`, `DEC-18`/`TEC-10`/`TEC-12`):** paginação + busca no
> servidor em inscritos, monitores, turmas, atestados, usuários e inscrições por
> turma; índices aditivos/idempotentes; N+1 removido com `with`/`withCount`/
> ordenação SQL (sem `sort()` em PHP) e importação de turmas sempre em fila
> (`ShouldBeUnique`), aditiva e com falha explícita; pool `docker/php/www.conf`
> versionado.
- **Privacidade (`DEC-16`, `DEC-17`):** minimização de dados; remoção de telefone pessoal das listagens e da consulta de sexo; aviso preventivo nos campos livres (*"Evite inserir dados médicos ou informações pessoais sensíveis"*); no relatório interno em PDF mantêm-se nomes e cursos, **removendo a exposição de e-mails na listagem impressa**; **Aviso de Privacidade** curto no rodapé e na inscrição, informando finalidade, quem acessa, cookies essenciais e retenção, e esclarecendo que dados cadastrais oficiais vêm do Júpiter/Replicado e devem ser retificados junto à Secretaria de Graduação. Atendimento a titulares pelo canal `monitoria@ime.usp.br`; dados e arquivos restritos à infraestrutura institucional USP, **sem armazenamento externo (ex.: Amazon S3)**; Sentry/GlitchTip com `send_default_pii = false` e sem valores de SQL.
- **Idioma e acessibilidade (`DEC-22`, `TEC-11`):** sistema oficialmente **monolíngue em `pt-BR`**, sem infraestrutura de tradução; conformidade prática **WCAG 2.1/2.2 Nível AA** nos fluxos principais (teclado, rótulos, contraste e zoom), mantendo o tema institucional USP/Bootstrap. Inclui `<html lang="pt-BR">`, `locale = 'pt_BR'` e traduções do Laravel em português, IDs únicos, `<label for>` associados, `<main>`/`<nav>`/`<thead scope>`, `role="dialog"`, `role="alert"`/`aria-live`, nomes acessíveis em botões de ícone, trava contra duplo clique e páginas 403/404/500 em português. Limites de formulário visíveis, feedback de sucesso/erro por campo e alerta ao sair de formulário longo sem salvar.

> **Implementado (`P1-C10`, `DEC-22`/`TEC-10`/`TEC-11`):** `pt_BR` como
> locale/fallback/faker (`APP_LOCALE` documentado), `resources/lang/pt_BR`
> completo, tema com `<html lang="pt-BR">`, skip-link, `<main>` e `<nav>`;
> IDs duplicados corrigidos (`menulateral`, `periodoId` por modal, `revokeForm`
> por linha, checkboxes de e-mail), `label for` e `role="dialog"`/`aria-labelledby`
> nos modais, tabelas com `<thead>`/`scope`, `aria-label` em ícones e foco
> `:focus-visible`. Formulários exibem o erro real do campo, “Salvo com sucesso”,
> limite de comentários 1000 (fonte única `config('monitoria.forms')`),
> “PDF até 1 MB”, `dd/mm/aaaa`, trava de duplo envio, `beforeunload` e tratamento
> de erro/timeout no polling AJAX. `periodoId` está no modal de relatório e a
> busca usa filtros do servidor. Páginas 403/404/419/429/500/503 em português.
- **Correções técnicas pontuais (`TEC-10`):** classe de e-mail correta no teste de avaliação do docente; leitura apenas de atributos existentes em `MailTemplateContext`; `periodoId` incluído no modal de busca de turmas; falha explícita no atestado sem `CERTIFICATE_SECRETARIA_EMAIL`; nomes de gráficos sem colisão e `create_graphs.py` robusto a `courses` vazio; `ShouldBeUnique` real e proteção contra divisão por zero em jobs; `CspReportController` sem `user:pass@`; `school_term_id` obrigatório nas buscas de turma em `store`/importação.
- **Configuração de runtime (`TEC-09`):** `config/monitoria.php` é a fonte única de `unidade`, `is_supervisor`, `force_https`, `trusted_proxies`, `log_as_administrator`, `e2e.*`, `replicado.pathlog`, `report.python_cmd`, `report.external_version`, `report.external_allow_query_token`, `report.external_sunset`, `backup.*`, `alerts.*` (`TECH_ALERT_EMAIL`, deduplicação e janela de `failed_jobs`) e `health.*`; `config/services.php` concentra `external_report.token` e `external_report.next_token` (dupla credencial para rotação). Nenhum arquivo de `app/`, `routes/`, `resources/` ou `bootstrap/` chama `env()`; o `bootstrap/app.php` carrega a mesma fonte diretamente porque o repositório de configuração ainda não está vinculado naquele ponto. Em `APP_ENV=production`, o `AppServiceProvider@boot` valida `APP_DEBUG=false`, `APP_KEY` não vazia, `CERTIFICATE_SECRETARIA_EMAIL` e `EXTERNAL_REPORT_TOKEN`, falhando com mensagem clara. Não há redirecionamento global de e-mail: `Mailpit` é usado apenas em desenvolvimento/teste.
> **Implementado (`P1-C09`, `DEC-20`):** logs `daily` (60 dias) e canal `alerts`;
> `X-Request-Id`/`correlation_id` em requisições e jobs; Sentry sem PII e sem SQL
> (`before_send` + `SentryScrubber`); `monitoria:health` completo (banco, fila,
> storage, scheduler e `failed_jobs`); `monitoria:alerts` para falhas e agendador
> inativo; worker com `--timeout=3600`, `retry_after=3900`, `backoff` progressivo
> e `stop_grace_period: 90s`.
- **Segurança de rotas (`TEC-05`, `TEC-06`):** mutações de estado usam `POST`/`PATCH` com CSRF (nunca `GET`); o parâmetro `redirect` do login SenhaÚnica aceita apenas caminhos internos relativos; `TRUSTED_PROXIES` restrito ao proxy real (default apenas loopback), com `Permissions-Policy` e `Cache-Control: no-store` em telas autenticadas com dados pessoais.

> **Implementado (`P1-C07`, `DEC-16`/`DEC-17`/`TEC-06`/`TEC-10`):** escopo departamental para Membro de Comissão em inscritos/históricos (visão global preservada para Presidente/Vice/Secretaria/Admin), remoção de telefone e de `getSexo`/`sexpes`, aviso nos 5 campos livres, `/privacidade`, `userinfo` removido do CSP, `Permissions-Policy`/`Cache-Control: no-store` e `TRUSTED_PROXIES` padrão loopback.
- **Limpeza (`DEC-09`, `DEC-23`, `DEC-24`, `DEC-25`):** rotas/stubs mortos (`Activity`, `Recommendation`, `Department`, CRUD vazios, 12 Form Requests bloqueados, 4 Policies desligadas, testes de stubs), `/api/user` e o canal de broadcast morto foram removidos no `P2-C01`. A importação legada web **já foi removida** (`DEC-09`). A rota inexistente `/students/test` **não existe** e não deve ser documentada (`TEC-14`). A tabela sem uso `password_resets`, as variáveis `AWS_*`, `PUSHER_*` e `MEMCACHED_*` e os drivers `s3`/`mailgun`/`postmark`/`ses` foram removidos no `P2-C03`. Nomes legados funcionais (`schoolterm_id`, `/schoolRecords`) são mantidos. O suporte E2E (`E2eSeed`, `FakeReplicadoDb`, `FreezeE2eClock` e `E2eServiceProvider`) vive em `tests/Support/E2e/` e só é registrado em `testing` + `E2E_MODE=true` (`P2-C02`). A suíte E2E roda apenas em **Chromium**.
- **Tema visual (`DEC-24`):** o `laravel-usp-theme` é consumido do espelho institucional `ime-usp-br/laravel-usp-theme`, com commit `ee57f53cbf3fc95ad0ed68b5ab6d31cc64cd604e` travado no `composer.json`/`composer.lock` (`P2-C02`). O repositório não publica tags; a revisão fixa é o mecanismo de versionamento e deve ser revisada periodicamente (`ETP-049`/`DTC-015`).
- **Dependências Python (`ETP-049`/`DTC-015`):** `app/Scripts/Python/requirements.txt` é um lock completo com versões exatas e `--hash=sha256:` para cada distribuição; o install no `Dockerfile` opera em modo `--require-hashes` implícito. A verificação de vulnerabilidades é `pip-audit -r app/Scripts/Python/requirements.txt`. O pacote `laravel/sanctum` foi removido do `composer.json`/`composer.lock` por ausência de rotas de API.
- **Banco (`DEC-18`):** MariaDB 10.5 mantido até o DevOps disponibilizar novo servidor; nomes de colunas/rotas legados não são renomeados (`DEC-25`).

> **Implementado (`P2-C03`, `DEC-22`/`DEC-25`):** revisão final de acessibilidade/idioma concluída e resíduos de configuração (`password_resets`, `AWS_*`, `PUSHER_*`, `MEMCACHED_*`, drivers `s3`/`mailgun`/`postmark`/`ses` e broadcast) removidos.

---

## 6. Referência Funcional por Módulo

### 6.1 Períodos Letivos — `SchoolTermController`

| Método | Permissão | Comportamento |
|--------|-----------|---------------|
| `index` | `visualizar periodo letivo` | Lista todos os períodos ordenados por `year`, `period` decrescente. |
| `create` | `criar periodo letivo` | Exibe formulário de criação (`new SchoolTerm`). |
| `store` | `criar periodo letivo` | Valida e rejeita `(year, period)` já existente **sem sobrescrever**. Cria via `SchoolTermService`, que garante no máximo 1 `Em Preparação` e 1 `Em Andamento`, grava `public_notice_file_path` e registra `school_term.created` na auditoria. |
| `edit` | `editar periodo letivo` | Formulário de edição com seletor dos 3 estados e campo de justificativa. |
| `update` | `editar periodo letivo` | Atualiza via `SchoolTermService`, validando transições e slots; reabertura/ajuste exige Administrador + justificativa; registra `school_term.updated` com antes/depois. Se nova `public_notice` for enviada, substitui o caminho. |
| `destroy` | `deletar periodo letivo` | Exclusão real via `DeletionGuard`: cadastro vazio é removido em transação com `AuditLogger::emptyRecordDeleted`; período com turmas, seleções, históricos ou cursos é bloqueado com o motivo exibido (`DEC-05`). |
| `publicNotice` | público | `GET /schoolterms/{schoolterm}/edital` (`schoolterms.publicNotice`): resolve o período por `id`, exige `public_notice_file_path` existente no storage e baixa o PDF como `edital_monitoria_<ano>_<semestre>.pdf`. Link estável e compartilhável por semestre, sem parâmetro de caminho (`DEC-23`). |

> **Implementado no `P0-C07`:** o singleton "Aberto/Fechado" foi substituído
> pelos 3 estados com `status_slot` único; `(ano, semestre)` duplicado é
> rejeitado no `store` (edição só explícita via `update`, com auditoria). O
> download do edital foi convertido em link `GET` estável no `P2-C01`
> (`DEC-23`).

### 6.2 Turmas — `SchoolClassController`

| Método | Permissão | Comportamento |
|--------|-----------|---------------|
| `index` | `visualizar turma` | Seleciona o período (`periodoId`, etapa `turmas` via `SchoolTermLocator`, senão o mais recente). **Escopo por papel:** `Docente` (não Membro) → turmas em que é instrutor; `Membro Comissão` (não Secretaria) → turmas do próprio departamento; senão todas as turmas do período. |
| `create` | `criar turma` | Associa nova turma ao período escolhido; popula departamentos do Replicado (`Department::getFromReplicadoByInstitute(config('monitoria.unidade'))`). |
| `store` | `criar turma` | Busca turma por `(codtur, coddis)` **escopada ao `school_term_id`**; se não existir no período, cria e anexa instrutores (`Instructor::firstOrCreate(getFromReplicadoByCodpes)`) e horários. Se existe no período **sem instrutores**, anexa instrutores + horários e atualiza; com instrutores → aviso "já cadastrada". A mesma `codtur/coddis` em outro período não é reaproveitada. |
| `edit` | `editar turma` | Formulário de edição. |
| `update` | `editar turma` | Desanexa e reanexa instrutores (usando `Pessoa::obterNome`) e horários; atualiza a turma. |
| `destroy` | `deletar turma` | `DeletionGuard` bloqueia se houver inscrições, solicitações, seleções ou frequências. Turma vazia: desanexa instrutores/horários, audita e exclui em transação (`DEC-05`, sem cascata destrutiva). |
| `import` | `importar turmas do replicado` | **Sempre** despacha o job `ProcessGetSchoolClassesFromReplicado` (fila, `ShouldBeUnique` por período); a busca por `(codtur, coddis)` usa `whereBelongsTo($schoolTerm)`. Erros de enfileiramento/processamento são exibidos e registrados no monitor de filas. |
| `search` | `visualizar turma` | Filtra turmas de um período por `coddis`. |
| `enrollments` | `visualizar inscrição` | Renderiza a view de inscrições da turma. |
| `electedTutors` | `registrar frequencia` | Renderiza a view de monitores eleitos de uma turma. |

**Configuração da flag (`TEC-09` / `DIV-CTR-007`):** `IS_SUPERVISOR_CONFIG` permanece apenas como telemetria/configuração histórica; não decide mais síncrono vs. fila. A importação é **sempre** enfileirada (`DEC-18`).

> **Implementado (`P1-C08`, `DEC-18`/`TEC-10`/`TEC-12`):** importação de turmas
> sempre em fila (`ShouldBeUnique` por período, `$tries=1`, `$timeout=3600`),
> aditiva (docentes manuais preservados com `syncWithoutDetaching`), sem
> divisão por zero com lista vazia e falhas registradas em `failed()`.

### 6.3 Docentes — `InstructorController`

| Método | Acesso | Comportamento |
|--------|--------|---------------|
| `index` | **Gate `visualizar docente` antes de qualquer consulta.** Caminho JSON: consulta o Replicado por `codpes`, verifica vínculo "Docente" e retorna o DTO mínimo `{codpes, nompes}` (`nompes: null` quando não há vínculo); nunca retorna stack/dados brutos. Caminho web: lista docentes com `SUM(requisitions.requested_number)` (com solicitações, ordenados por quantidade decrescente), mesclados com docentes sem solicitações. |
| `requisitions` | `visualizar docente` | Renderiza as solicitações do docente (`instructors.requisitions`). |
| `search` | `visualizar docente` | Filtra docentes por `codpes`. |
| `destroy` | `deletar docente` | `DeletionGuard` bloqueia docente com solicitações ou monitorias via requisição; cadastro vazio desanexa turmas, audita e exclui. |

### 6.4 Solicitações de Monitor — `RequisitionController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `index` | `Docente` (janela de solicitação), `Membro Comissão` (próprio departamento) ou `Secretaria`/`Admin` com `gerenciar solicitação de monitor` | Docente vê apenas turmas em que é instrutor e mantém as validações de janela/período; Secretaria/Admin veem todas as turmas do período selecionado (`periodoId`, com fallback para o período da etapa) inclusive fora da janela; Membro vê o próprio departamento. |
| `create` | `criar solicitação de monitor`; a turma deve ter `isInstructor(codpes do usuário)` e estar no período de solicitação | Exibe formulário. |
| `store` | `criar solicitação de monitor` | Valida em `store` as mesmas pré-condições do `create` (usuário é instrutor da turma e a turma está no período de solicitação) **antes** de escrever; define `instructor_id` = instrutor do usuário autenticado e, dentro de `DB::transaction`, cria a solicitação, anexa atividades (`Activity::firstOrCreate`), cria recomendações (atualizando/criando alunos a partir do Replicado por `codpes`) e anexa `others_scholarships`. |
| `edit` | `editar solicitação de monitor`; Docente dono + janela de solicitação, ou Secretaria/Admin (`gerenciar`) | Formulário de edição; para gestores inclui transferência de responsável e exclusão com impacto. |
| `update` | `editar solicitação de monitor`; Docente dono ou Secretaria/Admin | `RequisitionManagementService@update` em `DB::transaction`: `sync` de atividades, exclusão/recriação de recomendações, `sync` de bolsas e atualização de `requested_number`/`priority`/`comments`; audita `requisition.changed` com snapshot completo. Gestores não ficam presos à janela de solicitação. |
| `transfer` (`PATCH requisitions/{requisition}/transfer`) | `gerenciar solicitação de monitor` (Secretaria/Admin) | `RequisitionManagementService@transferInstructor` troca `instructor_id` para docente do mesmo departamento (ou que já ministra a turma), garante o vínculo `school_class.instructors` e audita antes/depois. Docente recebe 403. |
| `destroy` | `deletar solicitação de monitor` (Secretaria/Admin) | `RequisitionManagementService@delete` usa `DeletionGuard`: bloqueia qualquer solicitação com seleções (qualquer estado) ou recomendações, orientando `Preterir`/`Desligar`; solicitação vazia desanexa atividades/bolsas, audita `record.deleted_empty` e exclui. |

> **Implementado no `P0-C06`/`P1-C02` (`DEC-12B` / `DEC-05`):**
> `destroy` usa `DeletionGuard` e auditoria; a Secretaria/Admin ganhou
> autonomia para **editar, transferir o docente responsável e excluir**
> solicitações vazias pela interface, sempre em transação e com auditoria. A
> exclusão física continua proibida quando há histórico.

### 6.5 Alunos — `StudentController`

- `index`: caminho JSON — dado `codpes`, retorna `Student::getFromReplicadoByCodpes` em JSON (ou `""`); dado `nompes`, retorna `getFromReplicadoByNompes` (apenas pessoas com vínculo `Aluno`). Retorna `""` quando nada encontrado.
- `create`/`store` guardam o papel `Aluno`, mas não contêm lógica (stubs). `show/edit/update` vazios. `destroy` exige `editar usuario` (Admin/Secretaria), consulta o `DeletionGuard` e só remove aluno sem inscrições, seleções, frequências, cursos, históricos ou recomendações, com auditoria.

### 6.6 Inscrições — `EnrollmentController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `index` | `Aluno`; período de inscrições; existe período vigente; período vigente == período de inscrições | Se o aluno não possui histórico escolar para o período vigente → redireciona para `schoolRecords.create`. Lista as turmas do período de inscrições; mescla turmas já inscritas primeiro, depois as não inscritas ordenadas por `coddis`. |
| `create` | `Aluno`; período de inscrições | **Guarda de máximo:** conta `coddis` distintos em que o aluno está inscrito nas turmas do período; se `>= schoolterm->max_enrollments` → aviso "excedeu o número máximo de inscrições". |
| `store` | `Aluno`; período de inscrições | Define `student_id` = aluno do usuário autenticado. **Antes de escrever**, `EnrollmentEligibility` exige histórico escolar do período, valida que a turma pertence ao período de inscrições e aplica o limite por `coddis` (permitindo repetir uma disciplina já inscrita). **Para cada turma da mesma `coddis` no período** cria uma inscrição e anexa bolsas, tudo em `DB::transaction`. |
| `edit` | `Aluno`; período de inscrições | Formulário de edição. |
| `update` | `Aluno`; período de inscrições | Exige histórico escolar do período (o aluno já inscrito o enviou) e normaliza booleanos `voluntario`/`disponibilidade_*`. Atualiza **todas as inscrições do mesmo aluno + coddis no período**, ressincronizando as bolsas de cada uma, em `DB::transaction`. |
| `destroy` | `Aluno`; período de inscrições | Busca todas as inscrições do aluno+coddis no período. Se alguma possuir `Selection` → bloqueia a exclusão ("você foi selecionado... comunique a comissão"). Caso contrário, exclui todas em `DB::transaction`. |
| `showAll` | `visualizar todos inscritos` | Lista alunos com inscrições no período escolhido, ordenados por nome. **Membro Comissão** vê apenas turmas do próprio departamento; Presidente, Vice, Secretaria e Administrador mantêm a visão global (`DEC-16`). Sem telefone pessoal e sem consulta de sexo. |

### 6.7 Histórico Escolar — `SchoolRecordController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `create` | `Aluno`; período de inscrições | Exibe formulário de upload. |
| `store` | `Aluno`; período de inscrições | Armazena o PDF sob `{year}{period[0]}`; cria `SchoolRecord` para o período de inscrições + aluno autenticado. Redireciona para inscrições. |
| `update` | `Aluno`; período de inscrições | Substitui o `file_path` no lugar. |
| `download` | `baixar histórico escolar` | Baixa o arquivo armazenado como `{primeirosegmentodocaminho}.pdf` (validado pela regra `StorageFileExists`). **Membro Comissão** só baixa histórico de aluno com inscrição em turma do próprio departamento no período; Presidente, Vice, Secretaria e Administrador mantêm acesso global (`DEC-16`). |
| index/show/edit/destroy | — | Stubs vazios. |

### 6.8 Seleção de Monitores — `SelectionController`

| Método | Guarda | Comportamento normativo (`DEC-03`/`DEC-04`; alvo Fase 2) |
|--------|--------|---------------|
| `index` | `Selecionar monitor` | Exige período vigente. `Secretaria/Admin/Presidente`: todas as solicitações de turmas do período vigente, ordenadas por departamento. `Membro Comissão`: solicitações apenas do próprio departamento. O `Vice-Presidente` tem visão global de inscritos/históricos pelas telas de inscrição/histórico (`DEC-16`), mas **não** acessa a tela de seleção por não possuir `Selecionar monitor`; só o Presidente seleciona em todos os departamentos (`DEC-11`). |
| `store` | `Selecionar monitor` | Dado `enrollment_id`: valida período da etapa, unicidade **sem limpeza destrutiva** (monitoria vigente em outra turma ou na mesma turma é bloqueada sem apagar histórico) e escopo de departamento **antes** de abrir `DB::transaction`; resolve explicitamente a `requisition_id` (`RequisitionResolver`) e repopula `Course` do Replicado. A seleção nasce **`Aguardando Confirmação`**, com `school_term_id` e **sem frequências** (`DEC-03`). Guarda de papel por departamento via `DepartmentScope` (`Membro` apenas no próprio). |
| `destroy` | `Preterir monitor` | Permitido **apenas** para seleção `Aguardando Confirmação`, sem frequência/avaliação, com guarda de departamento e `DeletionGuard`; a remoção é transacional e registra `selection.preterided` na auditoria. Para `Ativo`/`Concluído`/`Desligado`/`Recusado`, a operação é bloqueada e a saída é **Desligar** no menu Monitores (`DEC-03`, `DEC-05`). |
| `enrollments` | `Selecionar monitor` | Lista inscrições de uma turma: já selecionados por último, alunos com seleção no período primeiro, recomendados primeiro; a interface separa **Preterir** (Aguardando) de **Desligar** (Ativo) e mostra status/alertas. |
| `selectUnenrolled` | implícita via papéis | Autoriza o departamento **antes** de qualquer escrita (inclusive `Student::updateOrCreate`), valida que não está inscrito na turma e não tem monitoria vigente em outra turma; `EnrollmentEligibility` exige histórico escolar, salvo dispensa excepcional da Secretaria (`dispensar histórico escolar`) com justificativa, registrada em `audit_logs` (`enrollment.history_waived`). Em `DB::transaction` cria `Enrollment` padrão e a seleção `Aguardando Confirmação` **sem frequências**, gravando `selecionado_sem_inscricao=1`, autor (`codpescad`) e `motivo_sem_inscricao` estruturado (`DEC-04`). |

#### 6.8.1 Ciclo de vida normativo da monitoria (`DEC-03`, `DEC-04`, `TEC-02`)

Estados oficiais:

| Estado | Significado | Efeitos |
|---|---|---|
| **Aguardando Confirmação** (`Selecionado`) | Aluno eleito pela Comissão, ainda sem frequências criadas. | Secretaria dispara e-mail de convocação com prazo **informativo de 3 dias**; nada é cancelado automaticamente. |
| **Recusado** | Aluno recusou a vaga no sistema. | Libera imediatamente a vaga da turma e o aluno para outra disciplina. |
| **Ativo** | Aluno confirmou a vaga (ou a Secretaria confirmou em nome dele). | Cria os meses de frequência do semestre. |
| **Concluído** | Monitoria ativa encerrada normalmente ao fim do semestre. | Preserva frequências e avaliações. |
| **Desligado** | Encerramento antecipado de monitoria **Ativa**. | Exige **motivo obrigatório** e **data de fim de vínculo**; apaga apenas frequências de meses futuros não registradas; preserva frequências passadas e avaliações. |

Regras normativas:

- **Preterir vs. Desligar:** *Preterir* (com modal de confirmação) só é permitido em **Aguardando Confirmação**, antes de existir frequência ou avaliação. Após **Ativo**, a única saída é **Desligar**, preservando todo o histórico.
- **Proibição de re-seleção destrutiva:** é proibido "eleger novamente" por cima de uma monitoria ativa apagando o histórico. Aluno *Recusado* ou *Preterido* pode ser eleito em outra turma. Aluno *Desligado* que assuma outra turma recebe um **novo registro separado**, mantendo o desligamento anterior intacto.
- **Unicidade estrita:** no máximo **1 monitoria vigente** por aluno/semestre (considerando `Selecionado` e `Ativo`) e por turma, garantida no banco. Em turmas multi-docente, a seleção vincula explicitamente a **solicitação docente** correta.
- **Seleção e reposição:** não há bloqueio rígido de data final; a seleção principal ocorre após as inscrições (com aviso visual se tentada antes), mas permanece aberta ao longo do semestre para reposições e vagas remanescentes.
- **`requested_number` e `priority`** (*Imprescindível*, *Extremamente necessário*, *Importante*) são **informativos**: não travam a eleição, mas exibem alerta visual quando a Comissão elege acima do pedido.
- **Limite de inscrições e histórico escolar:** o limite máximo conta por **disciplina (`coddis`)** e é validado no servidor (`store`). O Histórico Escolar em PDF é obrigatório na inscrição e na seleção; dispensa excepcional só pela Secretaria, com justificativa.
- **Eleger não inscrito:** permitido para vagas remanescentes/reposições, restrito a Secretaria/Comissão, marcado formalmente com `selecionado_sem_inscricao = true`, **autor e motivo**, e visível na frequência/avisos.
- **Remanejamento de monitor:** usar o fluxo padrão — *Preterir* (se ainda não ativo) ou *Desligar* com motivo *"Remanejamento de disciplina/turma"* + **nova eleição** na turma de destino.
- **Ordem de execução (`TEC-02`):** *autorizar → validar pré-condições → `DB::transaction` → escrever*; departamentos comparados por `department_id` inteiro.

> **Implementado no `P0-C09`/`P0-C10` (`TEC-02`/`TEC-03`):** `store` de
> solicitação revalida vínculo docente e janela aberta; `store`/`update` de
> inscrição revalidam o limite por `coddis`, o período da turma e o histórico
> escolar, e a dispensa de histórico é restrita à Secretaria, com justificativa
> e auditoria.
>
> **Implementado no `P0-C11`/`P0-C12` (`DEC-03`/`DEC-04`):** eleição cria
> `Aguardando Confirmação` **sem frequências**; confirmação/recusa são
> transacionais, auditadas e restritas ao aluno dono (ou Secretaria/Admin);
> convocação em lote grava `confirm_sent_at`; pendentes não aparecem em
> atestado/avaliação; a limpeza destrutiva foi **removida**; **Preterir** só
> vale para `Aguardando Confirmação` e **Desligar** só para `Ativo`; reeleição
> após desligamento/recusa gera **novo registro**; "não inscrito" grava autor e
> motivo estruturado; a unicidade é garantida no banco (`vigente` + `UNIQUE`).

### 6.9 Frequência — `FrequencyController`

| Método | Guarda | Comportamento implementado (`P0-C13`) |
|--------|--------|---------------|
| `index` | `Docente` ou `Secretaria`/`Admin` com `registrar frequencia` | Lista seleções `Ativo` do período `Em Andamento`. Docente vê as turmas em que é **docente atual** (`schoolclass.instructors`), inclusive após troca de carga didática; Secretaria/Admin veem todas. |
| `show` | URL assinada temporária OU docente atual da turma OU Secretaria/Admin com `registrar frequencia`, e o tutor pertence à turma | Exibe os registros de frequência mensal do tutor, o estado do período e o aviso de retificação. |
| `confirm` (`GET frequencies/{frequency}`) | URL assinada temporária OU docente/Secretaria | Abre a confirmação com o **estado solicitado explícito** (`registered=1/0`). |
| `update` (`PATCH frequencies/{frequency}`) | URL assinada temporária OU docente atual da turma OU Secretaria/Admin | `UpdateFrequencyRequest` exige `registered` booleano e grava exatamente o valor desejado (idempotente, sem toggle). Bloqueia seleção não `Ativo`, período `Encerrado`, mês fora do semestre e mês futuro/antes do dia 20. Cada alteração grava `frequency.changed` com `before`/`after` via `AuditLogger::frequencyChanged`. |

### 6.10 Monitores — `TutorController`

| Método | Guarda | Comportamento normativo (`DEC-11`/`DEC-12B`; alvo Fase 2) |
|--------|--------|---------------|
| `index` | Logado; baseado em papel | `Admin/Secretaria/Presidente/Vice`: todas as seleções do período. `Membro Comissão`: seleções do próprio departamento. `Docente`: seleções das turmas em que é **docente atual**. Outros → 403. |
| `revoke` | `Secretaria/Admin` | Bloqueia se a seleção não for `Ativo`. Em `DB::transaction`, exclui **apenas** frequências de meses estritamente futuros (`month > mês atual`) e não registradas, preservando o mês corrente, os meses passados, as frequências registradas e as avaliações; define `sitatl=Desligado`, `motdes` (do request validado), `dtafimvin=hoje` e registra `selection.dismissed` na auditoria (`DEC-03`). |
| `turnIntoVolunteer` / `turnIntoNonVolunteer` | `Secretaria/Admin` | Bloqueia se não `Ativo`. Altera o flag `voluntario` da inscrição vinculada em `DB::transaction`. |

> **Implementado (`P1-C01`/`P1-C02`, `DEC-11`/`DEC-12B`):** desligamento e alternância de
> voluntário são habilitados apenas para monitorias **Ativas**; a alteração de
> bolsista/voluntário após a seleção passa a ser **exclusiva da Secretaria**
> (o aluno só altera enquanto não selecionado). O remanejamento entre turmas usa
> *Preterir/Desligar + Nova Eleição*. No desligamento, preservar o mês corrente,
> os meses passados e as avaliações, apagando apenas frequências de **meses
> futuros** ainda não registradas (`DEC-03`). Toda ação crítica entra na trilha de
> auditoria.

### 6.11 Atestado de Monitoria — `CertificateController`

**Terminologia oficial (`DEC-02`):** o documento chama-se exclusivamente
**"Atestado de Monitoria"**. Na visão do aluno, o botão é **"Solicitar
Atestado"** (via `POST`).

| Método | Guarda | Comportamento atual |
|--------|--------|---------------|
| `index` | Papéis `Aluno`, `Secretaria`, `Admin`, ou qualquer usuário que já teve seleção | `Secretaria/Admin`: todas as seleções `Ativo`/`Concluído` do período. `Aluno`/monitor: suas próprias seleções `Ativo`/`Concluído`, da mais recente para a mais antiga. Situações `Desligado`, `Recusado` e `Aguardando Confirmação` não entram na listagem; se acessadas diretamente, retornam motivo claro. Se vazio → aviso "você não realizou nenhuma monitoria". |
| `request` (`POST certificates/{selection}/request`) | Dono da seleção (ou Secretaria/Admin) | Valida elegibilidade, exige `CERTIFICATE_SECRETARIA_EMAIL` e modelo Manual ativo, cria `certificate_requests` com protocolo único, enfileira o e-mail com PDF e grava `certificate.requested`. |
| `generate` (`POST certificates/{selection}/generate`) | `Secretaria`/`Admin` | Valida elegibilidade e baixa o PDF (`certificates.completed` para `Concluído`; `certificates.ongoing` para `Ativo`) com nome `atestado_<codpes>.pdf`. Não há mais `GET /certificates/make`. |

Modalidades e regras implementadas (`P0-C14`):

- **Atestado de Vínculo em Andamento:** disponível para monitoria **Ativo**, declarando no texto que a monitoria está em andamento no semestre.
- **Atestado de Conclusão:** disponível apenas para monitoria **Concluído** **e** com pelo menos `certificate.min_frequencies` (padrão 1) frequência `registered=true`; monitoria sem presença registrada retorna erro claro.
- **Situações sem atestado:** *Desligado*, *Recusado* e *Aguardando Confirmação* retornam mensagem clara de motivo.
- **Protocolo:** cada solicitação grava `selection_id`, solicitante, `school_term_id`, data/hora, status (`pendente`/`enviado`/`erro`) e protocolo único `YYYYMMDD-XXXXXXXXXX`, exibido na listagem. Conferência final, assinatura no **USP ASSINA** e envio do documento assinado permanecem na Secretaria.
- **Falha explícita:** `CERTIFICATE_SECRETARIA_EMAIL` vazio ou modelo de e-mail ausente retornam aviso e **não** criam solicitação nem exibem falso sucesso (`TEC-10`).
- **PDF:** todos os valores interpolados passam por `LatexEscaper` (`TEC-04`), `SafeLatexValue` aplica allowlist a `coddis`/`nomdis`, o `pdflatex` roda via `scripts/pdflatex-safe.sh` com `-no-shell-escape` e `openin_any/openout_any=p`; nome/cargo da coordenação vêm de `config/certificate.php`; `ZaraSignature.png` foi removida (`DEC-16`).

### 6.12 Modelos de E-mail — `MailTemplateController`

| Método | Guarda | Comportamento atual |
|--------|--------|---------------|
| `index`/`create`/`edit` | `Editar E-mails` | CRUD de UI. |
| `store` | `Editar E-mails` | Decodifica o JSON combinado `description_and_mail_class` em `description` + `mail_class`. Rejeita nome duplicado. |
| `update` | `Editar E-mails` | Decodifica o campo combinado; rejeita nome duplicado (excluindo a si mesmo); **rejeita** dois modelos ativos com envio Manual para a mesma mail_class; se `sending_frequency == Manual`, limpa `sending_date`/`sending_hour`. |
| `destroy` | `Editar E-mails` | Exclui o modelo. |
| `activate` (`PATCH`) | `Editar E-mails` | Bloqueia dois modelos ativos com envio Manual para a mesma mail_class; define `active=true`. |
| `deactivate` (`PATCH`) | `Editar E-mails` | Define `active=false`. |
| `test` | `Disparar emails` | Usa `MailOutboxService`; escolhe registro real por mail_class, corrige a classe do teste de avaliação para `NotifyInstructorAboutEvaluation` e enfileira o exemplo para o endereço informado. |

> **Implementado (`P1-C04`, `DEC-11`/`DEC-13`/`TEC-05`):** edição restrita ao
> Administrador; no máximo **1 modelo ativo por finalidade/frequência**; o
> catálogo `App\Support\MailTemplatePlaceholders` valida os placeholders de
> assunto/corpo no salvamento; agendamento mensal com dia 31 usa o último dia
> válido do mês; `activate`/`deactivate` são `PATCH` com CSRF.

### 6.13 Autoavaliação — `SelfEvaluationController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `index` | `Visualizar auto avaliações` | Lista autoavaliações do período (por ano+periodo). |
| `studentIndex` | `Aluno` | Lista as seleções `Ativo`/`Concluído` do próprio aluno, da mais recente para a mais antiga (mesmo filtro de "monitor efetivo"). |
| `create` | URL assinada temporária OU `Aluno` autenticado | A seleção deve existir; o período deve estar na janela de avaliação (`isInEvaluationPeriod`); a monitoria deve estar `Ativo`; se autenticado, a seleção deve pertencer ao usuário. No fluxo público, um link já submetido informa que a edição exige login. |
| `store` | URL assinada temporária do `store` OU `Aluno` autenticado dono | Sem login, exige `hasValidSignature()` e que o `selection_id` do corpo coincida com o `selectionID` assinado na URL; revalida janela, estado `Ativo` e inexistência de avaliação prévia (uso único). Autenticado, permite atualizar a própria avaliação. Usa `DB::transaction`, `updateOrCreate(['selection_id'])` e `AuditLogger`. |
| `show` | Aluno dono, ou `Visualizar auto avaliações` | Exibe uma avaliação. |
| `edit`/`update` | `Aluno` dono | Edita/atualiza a própria avaliação. |
| `destroy` | — | Stub vazio. |

### 6.14 Avaliação do Docente — `InstructorEvaluationController`

Espelha a autoavaliação, mas para docentes:
- `index` exige `Visualizar avaliações dos docentes`.
- `instructorIndex` exige `Docente` e lista seleções `Ativo`/`Concluído` das **turmas em que é docente atual** (não apenas solicitante).
- `create` exige URL assinada temporária ou `Docente` autenticado **docente atual da turma** da seleção; período na janela de avaliação e monitoria `Ativo`.
- `store` sem login exige assinatura temporária válida e `selection_id` igual ao `selectionID` assinado; revalida janela/estado e bloqueia nova submissão pública (uso único), com `DB::transaction`, `updateOrCreate(['selection_id'])` e `AuditLogger`. Autenticado, o docente atual atualiza a avaliação.
- `show` restringe a **docente atual da turma** ou a quem tem a permissão.
- `edit`/`update` pelo **docente atual da turma**.

### 6.15 Disparo de E-mails — `EmailController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `index` | `Disparar emails` | Página inicial. |
| `indexSelections` | `Disparar emails` | Turmas do período com seleções (para escolher quais notificar). |
| `indexAttendanceRecords` | `Disparar emails` | Calcula meses válidos (`1°` → 3,4,5,6; `2°` → 8,9,10,11); valida o mês selecionado; se não informado, deriva do mês atual (>= dia 20) com clamp nos limites do período. Lista frequências não registradas do mês de monitores `Ativo`. |
| `indexSelfEvaluations` | `Disparar emails` | Seleções **Ativas** sem autoavaliação. |
| `indexInstructorEvaluations` | `Disparar emails` | Seleções **Ativas** sem avaliação de docente. |
| `triggerSelections` | `Disparar emails` | Exige modelo ativo **Manual** para `NotifyInstructorAboutSelectAssistant` e `NotifySelectStudent`. Para cada turma selecionada: envia e-mail para o instrutor + cada aluno `Ativo`. |
| `triggerAttendanceRecords` | `Disparar emails` | Exige modelo ativo Manual para `NotifyInstructorAboutAttendanceRecord`. Para cada frequência: envia e-mail a **todos os docentes atuais da turma** com **URL assinada temporária** para a página de frequência. |
| `triggerSelfEvaluations` | `Disparar emails` | Exige modelo ativo Manual para `NotifyStudentAboutSelfEvaluation`. Envia e-mail a cada aluno de **monitoria Ativa** sem autoavaliação, com URL assinada temporária para o formulário.
| `triggerInstructorEvaluations` | `Disparar emails` | Exige modelo ativo Manual para `NotifyInstructorAboutEvaluation`. Envia e-mail a **todos os docentes atuais da turma** com URL assinada temporária. |

Regras normativas (`DEC-13`, `DEC-14`):

- **Todos os mailables em fila (`ShouldQueue`)**, com envio isolado por destinatário: a falha de 1 endereço não interrompe o lote.
- **Histórico de envios (caixa de saída):** grava destinatário, tipo de mensagem, data/hora, status *Enviado* ou *Erro* e detalhe da falha. A Secretaria consulta o que saiu e **reenvia apenas os que falharam**, sem duplicar para quem já recebeu.
- **Confirmação de disparo manual:** modal mostra o total de destinatários.
- **Frequência e avaliação:** avisos enviados a **todos os docentes vinculados à turma**, e somente para monitorias **Ativas** (nunca para *Desligadas*, *Recusadas* ou *Aguardando Confirmação*).
- **Links assinados temporários:** expiram ao fim da janela de avaliação ou do ciclo mensal de frequência; a ação de salvar valida assinatura, janela, estado elegível e aplica `throttle`; após o envio único da avaliação, o link público é invalidado (edição posterior exige login do titular).

> **Implementado (`P1-C05`, `DEC-14`/`TEC-05`):** links públicos gerados por
> `temporarySignedRoute`, `store` revalida assinatura/janela/estado, uso único
> aplicado com auditoria e `throttle` nas rotas públicas; login sem open redirect.

### 6.16 Usuários — `UserController`

| Método | Guarda | Comportamento |
|--------|--------|---------------|
| `index` | `editar usuario` | Lista usuários com papéis "especiais" (Administrador, Secretaria, Membro Comissão, Presidente/Vice) primeiro e os demais depois. |
| `edit` | `editar usuario` | Formulário de edição com papéis. |
| `update` | `editar usuario` | Em `DB::transaction`, desanexa todos os papéis, atribui os papéis validados (`exists:roles,name`) e atualiza o usuário; audita `rolesChanged` com papéis antes/depois. Secretaria não atribui/remove `Administrador`. A sincronização automática é suspensa durante a operação para preservar a decisão do operador. |
| `search` | `editar usuario` | Filtra por nome (like), codpes e papéis. |
| `loginas` | `editar usuario` | Renderiza a view "logar como" (UI auxiliar de impersonação). |

> Os métodos `create/store/show/destroy` foram removidos no `P2-C01`
> (`DEC-23`); o recurso expõe apenas `index`, `edit` e `update`.

### 6.17 Importação do Banco Antigo — removida (`DEC-09`)

- O `OldDBController`, o job `ProcessImportOldDB`, o `ImportOldDBRequest`, a view
  `olddb/index`, as rotas `olddb.*`/`monitor.getImportOldDBJob` e o item de menu
  "Importar DB Antigo" foram **removidos**. Acessar `/olddb`,
  `/olddb/import` ou `/monitor/getImportOldDBJob` retorna 404.
- Eventual lote histórico residual deve ser tratado uma única vez por script
  controlado de linha de comando, fora do fluxo web, com backup prévio e
  validação. Não há comando de importação exposto pela aplicação.

### 6.18 Relatórios — `ReportController`

- `index` exige `gerar relatorio`; lista períodos.
- `make` exige `gerar relatorio`; usa `ReportPdfCache::remember` com lock, `ReportGraphService` (diretório temporário isolado) e `ReportService`, renderiza `reports.latex` via LaraTeX (somente DTO `ReportData`) e baixa `relatorio.pdf`. O cache por semestre é invalidado por observer em `Selection`/`Course`/`SchoolClass`/`SchoolTerm`.
- `external` — **sem autenticação de sessão**; contrato versionado em `/v1/reports/external` (`DOS-020`/`DTC-009`), com `/reports/external` mantido como alias depreciado. Em produção exige `Authorization: Bearer <token>` (`config('services.external_report.token')` e, na rotação, `config('services.external_report.next_token')`). O token em query (`?token=...`) é recusado por padrão em produção; durante a janela de depreciação (`PND-008`) ele só é aceito com `REPORT_EXTERNAL_ALLOW_QUERY_TOKEN=true` (config `monitoria.report.external_allow_query_token`) e a resposta inclui `Deprecation: true` e `Sunset` (`REPORT_EXTERNAL_SUNSET`). O uso por credencial (bearer/query e slot primário/próximo) é registrado em `external_report.credential_used` para medir a adoção antes de desligar o query token. `ano` é inteiro 1900–2100 e `periodo` é estritamente `1`/`2`, mapeado para `1° Semestre`/`2° Semestre` (sem `LIKE`). Sucesso e erro usam o mesmo envelope `{contract_version, status, message, data, error}`; sucesso devolve `data.report` em base64 e erro devolve `error.code`/`error.message` com 401/404/422/500, sem stack. Especificação em `docs/openapi/report-external.yaml`.
- **Views LaTeX:** `reports.latex` e `reports.latex-external` recebem apenas `$data` (`App\Services\Reports\ReportData`); nenhuma consulta Eloquent/DB acontece no template (`TEC-12`).
- **Gráficos:** `create_graphs.py` recebe `--output-dir` isolado, grava nomes por `st_id` e trata `courses` vazio (legenda “Sem dados”) sem divisão por zero.

> **Implementado (`P1-C06`, `DEC-15`/`DEC-19`/`TEC-10`/`TEC-12`):** serviço de
> relatórios sem queries no template, cache de PDF com lock/invalidação,
> gráficos isolados e contrato externo estrito com transição para Bearer.

### 6.19 Monitor de Filas — `MonitorController`

- `getImportSchoolClassesJob` exige o Gate `visualizar monitor de fila`
  (Secretaria/Admin) **antes** de consultar a tabela `queue_monitor` e retorna o
  registro mais recente do job de turmas como DTO mínimo
  `{id, name, progress, status, failed}` — sem `data`, `exception`, `job_id`
  ou stack trace (`TEC-08`). Aluno/Docente recebem `403`.
- O consultor do job de importação legada foi removido junto com `OldDB`.

### 6.20 Controllers autônomos removidos (`DEC-23`)

Os controllers `ActivityController`, `DepartmentController` e
`RecommendationController`, os 12 Form Requests permanentemente bloqueados e as
4 Policies não registradas foram removidos no `P2-C01`. Departamentos continuam
sendo criados implicitamente pelos fluxos de importação de turmas, atividades
pelas solicitações e recomendações pelas solicitações, preservando a gestão
definida na `DEC-12B`. As rotas de `Student`/`Instructor`/`User`/`SchoolTerm`
foram reduzidas às operações reais (`index`, `destroy`, `edit`, `update` e
`publicNotice` conforme o recurso).

---

## 7. Fluxos de Trabalho Detalhados

### 7.1 Ciclo anual de monitoria (ponta a ponta)
1. **Admin/Secretaria cria um Período Letivo Em Preparação** (`schoolterms.create` → `store`): envia o edital em PDF, define as janelas de solicitação/inscrição/avaliação. O `SchoolTermService` rejeita `(ano, semestre)` duplicado e garante no máximo 1 preparação e 1 andamento; sem sobrescrita silenciosa e com auditoria.
2. **Turmas são importadas do Replicado** (`schoolclasses.import`): **sempre** via fila (`ProcessGetSchoolClassesFromReplicado`, `ShouldBeUnique` por período), com progresso no monitor de filas, falha explícita e política aditiva de docentes (`DEC-18`).
3. **Professores solicitam monitores** (`requisitions.create` → `store`): escolhem uma turma que ministram, número de monitores, prioridade, atividades, recomendações opcionais e outras bolsas declaradas.
4. **Alunos se inscrevem** (`enrollments`): enviam primeiro o **histórico escolar**; depois se inscrevem nas disciplinas (inscrevendo em **todas as turmas** daquela `coddis`), indicando disponibilidade, preferência por voluntário, horário e outras bolsas. O limite por `coddis` é validado no servidor.
5. **A comissão seleciona os monitores** (`selections`): elege o aluno, que fica **Aguardando Confirmação** (`Selecionado`) **sem frequências**. A Secretaria dispara a convocação; o aluno **confirma** (vira `Ativo` e cria frequências) ou **recusa** (vira `Recusado`, liberando vaga e aluno). A seleção permanece aberta para reposições.
6. **Monitoria**: monitores `Ativo` têm frequência mensal lançada a partir do dia 20; docentes da turma e a Secretaria registram/retificam com auditoria.
7. **Avaliações:** autoavaliações dos alunos e avaliações dos docentes, uma por seleção, via links assinados temporários.
8. **Fechamento:** na data final, o agendador transforma `Ativo` → `Concluído`, com recuperação de atrasos; Admin/Secretaria podem **Desligar** um monitor a qualquer momento (motivo + data de fim, preservando histórico).
9. **Pós-período:** **Atestado de Monitoria** para `Ativo` (vínculo em andamento) e `Concluído` (com frequência mínima); relatórios agregados em LaTeX, com cache por semestre.

> **Resolução de período (`P0-C08`):** cada etapa consulta `SchoolTermLocator` com a etapa correta em vez de um singleton global; todas as janelas usam `CalendarWindow` e são inclusivas até 23:59:59 em `America/Sao_Paulo`.

### 7.2 Eleição de um monitor (criação de seleção)
```
SelectionController@store
 ├─ autorização: 'Selecionar monitor'                (P0-C09)
 ├─ validar pré-condições (inscrição, janela, histórico, limite, unicidade, departamento via department_id)
 ├─ abrir DB::transaction
 ├─ definir student_id, school_class_id, requisition_id (solicitação correta), codpescad, sitatl
 ├─ repopular Course do aluno+período (Replicado)
 ├─ guarda: aluno não pode ter monitoria vigente em outra turma (Selecionado/Ativo)
 ├─ guarda de papel/departamento (Membro apenas no próprio departamento)
 └─ Selection::firstOrCreate + efeitos do estado
```
A eleição nasce `Aguardando Confirmação` **sem frequências**: a confirmação (`sitatl=Ativo`) chama `Frequency::createFromSelection(months ativos)`, a recusa (`Recusado`) libera aluno e vaga. Não existe limpeza destrutiva: re-selecionar monitoria vigente é bloqueado (sem apagar frequências/avaliações) e reeleger após desligamento/recusa cria um **novo registro**.

**Atestado no ciclo (`P0-C14`):** ao final do semestre, a Secretaria/Admin gera o PDF por `POST certificates/{selection}/generate`; o aluno solicita por `POST certificates/{selection}/request`, que cria protocolo em `certificate_requests` e notifica a Secretaria por e-mail com o PDF anexado. Conclusão exige frequência registrada; falhas de configuração ou de LaTeX são explícitas.

### 7.3 Desligamento, Preterição e remanejamento
```
TutorController@revoke (Secretaria/Admin)
 ├─ exigir sitatl == Ativo
 ├─ exigir motivo e data de fim de vínculo
 ├─ excluir somente frequências futuras NÃO registradas
 ├─ preservar frequências passadas e avaliações
 ├─ definir sitatl=Desligado, motdes, dtafimvin
 └─ registrar na trilha de auditoria
```
**Preterir** (`SelectionController@destroy`) só é permitido em `Aguardando Confirmação`, com confirmação explícita, antes de existir frequência/avaliação e sob `DeletionGuard`; a remoção gera auditoria. Após `Ativo`, a saída é sempre **Desligar**. Remanejamento de turma usa Preterir/Desligar + Nova Eleição, gerando novo registro quando necessário.

**Troca de docente responsável (`P1-C02`):** a Secretaria/Admin usa
`PATCH requisitions/{id}/transfer`; a solicitação e seu histórico permanecem
ligados à turma, o novo docente é incluído em `school_class.instructors` e a
frequência/listagem passam a considerar a lista atual de docentes, sem o erro
"Você não ministra esta disciplina".

### 7.4 Alternar voluntário
`TutorController@turnIntoVolunteer/NonVolunteer` alterna o flag `voluntario` da inscrição vinculada (somente quando a seleção é `Ativo`).

**Implementado (`P1-C01`):** a partir de `Aguardando Confirmação`/`Ativo`, o
aluno não altera mais a própria inscrição pela policy; a Secretaria/Admin com
`editar inscrição` pode corrigir `voluntario` diretamente pela inscrição, com
histórico preservado.

### 7.5 Fluxo de frequência mensal
- As frequências são criadas **na confirmação** da monitoria (`Ativo`), para os meses ativos do semestre (3-6 ou 8-11), com `school_term_id` da turma.
- `GET frequencies/{frequency}` abre a página de **confirmação** com o estado desejado explícito; `PATCH frequencies/{frequency}` grava exatamente `registered=true/false`, bloqueado por:
  - seleção `Ativo`;
  - período letivo `Em Andamento`;
  - mês letivo válido para o semestre;
  - mês não futuro e >= dia 20 do mês atual.
- A **retificação retroativa** de meses passados é permitida enquanto o período estiver `Em Andamento` e a monitoria `Ativo`; cada alteração gera `frequency.changed` com antes/depois.
- Instrutores **atuais da turma** e a Secretaria/Admin com `registrar frequencia` visualizam/registram via `frequencies.show` (URL assinada temporária ou login), com auditoria.

### 7.6 Inscrição em uma disciplina (múltiplas turmas)
Quando um aluno se inscreve, uma `Enrollment` é criada **por turma** que compartilha a mesma `coddis` no período de inscrições. Edição/exclusão operam sobre esse conjunto completo como uma unidade.

### 7.7 Guarda ao desinscrever
Se a inscrição do aluno está associada a uma `Selection` (ou seja, foi selecionado na disciplina), a exclusão é bloqueada com mensagem para contatar a comissão.

---

## 8. Tarefas Automatizadas / Agendadas (ScheduledTasks)

`app/Console/ScheduledTasks.php::register()` (chamado em `routes/console.php`) registra dois jobs que rodam **a cada minuto** e consultam o banco em runtime:

1. **Disparo agendado de e-mails** para cada `MailTemplate` com `active=true` e `sending_frequency != "Manual"`, por tipo de frequência:
   - `Única`: quando `now == sending_date` e `now == sending_hour`.
   - `Mensal`: quando `now.day == sending_date` e `now == sending_hour` (dia 31 ajustado para o último dia válido do mês).
   - `Inicio do período de avaliação`: para cada período com `start_date_evaluations >= now - sending_date`, envia em `start_date_evaluations + sending_date` dias.
   - `Final do período de avaliação`: para cada período com `end_date_evaluations >= now + sending_date`, envia em `end_date_evaluations - sending_date` dias.
2. **Fechamento automático do período (`P0-C15`)**: `ScheduledTasks::closeFinishedTerms()` delega ao `SchoolTermClosureService`, que busca todos os períodos `Em Andamento` com `finished_at <= now` (catch-up), trava a linha com `lockForUpdate`, muda o período para `Encerrado`, converte seleções `Ativo` em `Concluído` e grava `school_term.updated`/`selection.concluded` em `audit_logs`. Períodos já `Encerrado` não são reprocessados. As janelas de avaliação usam `CalendarWindow` até 23:59:59 do último dia.

`sendEmail(MailTemplate)` despacha por `mail_class` (as mesmas classes de e-mail do EmailController) usando os mesmos filtros de consulta; e-mails de frequência incluem URLs assinadas para as rotas de exibição.

**Operação (`DEC-07`, `DEC-20`):**

- O agendador roda em **serviço `scheduler` dedicado no Docker**, com trava contra execução duplicada e **recuperação automática de atrasos**: se o servidor estava reiniciando no horário final, ao voltar ele detecta o período vencido e conclui as monitorias pendentes, gravando a data de encerramento.
- O worker de fila tem timeout alinhado à duração real dos jobs (`--timeout=3600`), `backoff` progressivo e `stop_grace_period: 90s` para não matar relatórios/importações no meio; `QUEUE_RETRY_AFTER=3900` é estritamente maior que o timeout do worker.
- O agendador grava heartbeat a cada minuto; `monitoria:health --scheduler-only` falha acima de 300s e `monitoria:alerts` alerta quando o heartbeat passa de 26h. Além do probe `/up`, há verificação interna de saúde de **banco, fila, armazenamento, heartbeat e `failed_jobs` recentes** (`DEC-20`).
- Logs têm **rotação temporal automática (60 dias, configurável entre 30 e 90)**, canal `alerts`,
  identificador de correlação por requisição/job (`X-Request-Id` / `correlation_id`) e não gravam dados pessoais sensíveis (`DEC-20`).

**Implementado no `P0-C15`/`P1-C09`:** o compose declara `scheduler` com a mesma imagem,
`CONTAINER_ROLE=scheduler`, `stop_grace_period: 90s` e healthcheck
`monitoria:health --scheduler-only`; o entrypoint executa `schedule:work`. Os
eventos usam `name(...)->withoutOverlapping(10)->onOneServer()` e o fechamento
tem `Cache::lock('scheduler:close-terms', 300)`. O heartbeat
`storage/framework/scheduler.last-run` é atualizado a cada minuto por tarefa
dedicada, independente do fechamento de períodos. O worker roda com
`--tries=3 --timeout=3600 --max-time=7200`; jobs longos mantêm `$tries=1` e
`$timeout=3600`.

---

## 9. Jobs e Filas em Segundo Plano

### 9.1 `ProcessGetSchoolClassesFromReplicado`
- Despachado por `SchoolClassController@import` **sempre** para a fila (`DEC-18`).
- Monitorado via `romanzipp` (progresso 0→100).
- `implements ShouldBeUnique` (`uniqueId` por `school_term_id`), `$tries=1`, `$timeout=3600`, `$backoff=[300]`.
- Para cada turma de `SchoolClass::getFromReplicadoBySchoolTerm(periodo)`: find-or-create por `(codtur,coddis)`, adiciona instrutores/horários com `syncWithoutDetaching` (preserva vínculos manuais), salvar. Lista vazia conclui em 100% sem divisão por zero; `failed()` registra erro explícito e dispara alerta técnico (sem PII).

### 9.2 Serviço `scheduler` (`P0-C15`/`P1-C09`)
- Container próprio (`CONTAINER_ROLE=scheduler`) executa `php artisan schedule:work`; não migra, não semeia e não usa a rede `web`.
- `ScheduledTasks::register()` agenda heartbeat (a cada minuto), `monitoria:alerts` (horário), e-mails e fechamento com `name`, `withoutOverlapping` e `onOneServer()`.
- `ScheduledTasks::closeFinishedTerms()` adquire `Cache::lock('scheduler:close-terms', 300)` e delega ao `SchoolTermClosureService`; grava o heartbeat `storage/framework/scheduler.last-run`.
- `php artisan monitoria:health --scheduler-only` falha se o heartbeat tiver mais de 300s; sem a opção, executa o conjunto completo (banco, fila, storage, scheduler e `failed_jobs`). `monitoria:alerts` usa a janela de 26h para o agendador.

### 9.3 Alertas automáticos e privacidade (`P1-C09`, `DEC-20`)
- `App\Services\TechnicalAlertService` centraliza alertas de erro 500 (handler global), `JobFailed` (`NotifyTechnicalAlertOfJobFailure`) e agendador inativo (`monitoria:alerts`).
- O canal de log `alerts` sempre registra; quando `TECH_ALERT_EMAIL` está definido, envia `NotifyTechnicalAlert` de forma síncrona (a fila pode ser o componente com problema). Alertas repetidos são deduplicados por `TECH_ALERT_DEDUPE_MINUTES`.
- O alerta contém somente classe/mensagem limitada, rota, conexão/fila e correlação. Nunca inclui payload, cookies, `Authorization`, SQL ou `codpes`.
- Sentry/GlitchTip: `send_default_pii=false`, `breadcrumbs.sql_queries=false`, `breadcrumbs.sql_bindings=false` e `App\Support\SentryScrubber` remove request/user/extra e breadcrumbs SQL antes do envio.

### 9.4 `ProcessImportOldDB` (removido — `DEC-09`)
- O job web de importação do banco antigo foi removido junto com
  `OldDBController`, `ImportOldDBRequest`, rotas, view e item de menu. Não há
  despacho por HTTP nem consulta de progresso desse job.
- Eventual importação histórica residual ocorre por script único de linha de
  comando, com backup e validação, fora da aplicação.

---

## 10. Comandos do Console

### 10.1 `report:compare-classes`
Compara turmas e professores entre o banco local e o Replicado para um período.
- **Opções:** `--format=table|json|csv`, `--schoolterm=ID`, `--output=caminho`, `--detailed`, `--only-instructor-diffs`, `--show-instructor-details`.
- Fluxo: validar ambiente (classe Replicado presente, `config('monitoria.unidade')`, conexão com o banco), resolver o período (opção ou aberto), coletar turmas locais e do Replicado, comparar pela chave `codtur_coddis`, separar diferenças em apenas-local / apenas-replicado / diferenças-de-professores / idênticos / outras-diferenças, calcular `instructor_sync_rate` e emitir o relatório no formato escolhido.
- Retorna 0 em sucesso, 1 em erro.

### 10.2 `sync:class-instructors`
Sincronização aditiva de professores do Replicado nas turmas locais.
- **Opções:** `--schoolterm=ID`, `--dry-run`, `--class=ID`.
- Fluxo: validar ambiente; coletar dados locais + Replicado; encontrar professores presentes no Replicado mas ausentes localmente por chave de turma correspondente; em `--dry-run` retorna JSON de pré-visualização (`{status:"preview", summary, changes}`); senão aplica dentro de transação no banco (get-or-create de cada professor, anexa relação apenas se ausente) e retorna `{status:"completed", summary, results}`. Nunca remove professores.

### 10.3 `monitoria:health`
- **Opções:** `--scheduler-only` (usado pelo healthcheck do container `scheduler`), `--deep` (compatibilidade; o modo padrão já é completo).
- Verifica `SELECT 1` no banco, fila pendente e idade do job mais antigo, escrita/leitura real em `storage/framework`, heartbeat do scheduler (300s) e `failed_jobs` na janela configurada.
- Imprime `OK`/`ERRO` por item e retorna código 1 se qualquer checagem falhar. `/up` continua sendo o probe leve do container.
- Ajuste por ambiente: `HEALTH_SCHEDULER_MAX_AGE`, `HEALTH_QUEUE_MAX_AGE`, `HEALTH_FAILED_JOBS_WINDOW` e `HEALTH_PROBE_PATH`.

### 10.4 `monitoria:alerts`
- **Opções:** `--dry-run`.
- Executado de hora em hora pelo scheduler; alerta `failed_jobs` na janela (padrão 24h) e ausência de heartbeat do scheduler acima de `ALERTS_SCHEDULER_MAX_AGE` (padrão 93600s = 26h).
- Deduplica por `TECH_ALERT_DEDUPE_MINUTES` e retorna código 1 quando encontra problemas, sem interromper o agendamento.

---

### 10.5 Qualidade, Larastan e CI (`P1-C11`, `DEC-21`/`TEC-06`/`TEC-13`)
- **PHPStan/Larastan nível 5** configurado em `phpstan.neon`, com `phpstan-baseline.neon` para o legado. O CI roda `vendor/bin/phpstan analyse --memory-limit=1G --no-progress`; a meta é zero erros fora da baseline (evita novos 500 por nulos/tipos).
- **Factories** preenchidas para `Activity`, `ClassSchedule`, `Department`, `Enrollment`, `Frequency`, `Instructor`, `Recommendation`, `Requisition`, `SchoolRecord`, `SchoolTerm`, `SchoolClass`, `Selection` e `Student`; `FactoryFulfillmentTest` cria cada registro e valida as chaves.
- **Fila/agendador reais:** `QueueSchedulerIntegrationTest` troca para `queue=database`, processa `QueueProbeJob` com `queue:work --once` e executa `schedule:run` com `Carbon::setTestNow`, conferindo fechamento e heartbeat. `TutorScenarioTest` também congela o relógio para não depender de dezembro.
- **Sem testes tautológicos ou `skip` P0:** `ExampleTest` e o caso “replicado dependente” foram removidos; `ComposeSchedulerTest` roda no container (o `.dockerignore` inclui os compose files); os skips de frequência no Playwright viraram asserções sobre a fixture congelada.
- **`FictitiousMonitorSeeder`** recusa execução em `production` (guarda de ambiente) e não cria dados fictícios.
- **Relação `BelongsToThrough`:** o pacote é `staudenmeir/belongs-to-through`, mas o namespace público da trait permanece `Znck\Eloquent\Traits\BelongsToThrough` (confirmado em `vendor/staudenmeir/belongs-to-through/src/Traits/BelongsToThrough.php`). Os models importam a trait diretamente (`use BelongsToThrough;`) e não usam FQCN inline.
- **CI:** Node fixado por digest no `.github/workflows/ci.yml` (`TEC-06`), na mesma versão do `Dockerfile`; Larastan roda antes do PHPUnit.


## 11. Sistema de E-mails (Modelos e Disparos)

### 11.1 Classes de e-mail (objetos Mailable)
Todas montam corpo/assunto renderizando o **template armazenado na linha do banco** (`mailtemplate->subject`/`body`) com um array de contexto sanitizado, usando **Twig 3 com sandbox** (`MailTemplateRenderer`/`MailTemplateSecurityPolicy`) e estilizando com CSS inline de `public/css/mail.css` (`CssToInlineStyles`). A sintaxe Blade-like documentada (`{{ $var->prop }}`, `@foreach`, `@if`, `count()`) é convertida para Twig de forma segura; `@php`, `@include` e funções/métodos não permitidos são rejeitados.

| Mailable | Destinatário | Variáveis de contexto |
|----------|--------------|-----------------------|
| `NotifySelectStudent` | aluno selecionado | `student`, `schoolclass` |
| `NotifyInstructorAboutSelectAssistant` | **todos os docentes atuais da turma** | `schoolclass`, `instructor`, `plural` (tem >1 seleções) |
| `NotifyInstructorAboutAttendanceRecord` | **todos os docentes atuais da turma** | `schoolclass`, `instructor`, `student`, `month`, `year`, `period`, `link` (assinado) — **retorna null (cancela o envio) se a seleção não for Ativo** (registra log) |
| `NotifyStudentAboutSelfEvaluation` | aluno selecionado | `student`, `instructor`, `schoolclass`, `selection`, `link` (assinado) |
| `NotifyInstructorAboutEvaluation` | **todos os docentes atuais da turma** | `student`, `instructor`, `schoolclass`, `selection`, `link` (assinado) |
| `NotifyStudentAboutSelectionConfirmation` | aluno `Aguardando Confirmação` | `student`, `schoolclass`, `selection`, `link` (link autenticado para `/selections/{selection}/confirm`) |
| `NotifyCertificateRequest` | `CERTIFICATE_SECRETARIA_EMAIL` | `student`, `schoolclass`, `schoolterm`, `selection`; PDF anexado |

**Regras normativas (`DEC-13`):**

- **Todos** os mailables implementam `ShouldQueue` e usam `afterCommit()`, com **isolamento por destinatário** (`P1-C04`).
- **Caixa de saída (`mail_outbox`, `P1-C04`):** `MailOutboxService` registra o envelope versionado do mailable em `payload`/`payload_version`, destinatário, status (`queued`/`sending`/`sent`/`failed`), tentativas, `idempotency_key` e `correlation_id`; o contrato do payload está na Seção 4.23 (`ETP-049`). `RecordMailOutboxSent` correlaciona pelo header `X-Outbox-Id`; `MarkMailOutboxFailed` marca falhas de job. `/mailoutbox` (Secretaria/Admin) lista e `PATCH .../retry`/`POST .../retry-failed` reenviam **somente** registros `failed`.
- **Destinatários:** avisos de seleção/frequência/avaliação vão a **todos os docentes atuais** de `school_class.instructors` e somente para monitorias **Ativas**.
- **Modelos:** no máximo 1 ativo por finalidade/frequência; `AllowedMailTemplatePlaceholders` valida assunto/corpo contra o catálogo por `mail_class`; dia 31 ajustado para o último dia do mês.
- **Atestado (`NotifyCertificateRequest`):** enfileirado apenas por `CertificateService::request()`, que gera registro em `mail_outbox`, preenche `certificate_requests.outbox_id` e mantém o status `pendente`/`enviado`/`erro`; o destinatário é `CERTIFICATE_SECRETARIA_EMAIL` e o PDF é anexado.

### 11.2 Frequências de envio
Catálogo central (`App\Enums\MailSendingFrequency`): `Única`, `Mensal`, `Inicio do período de avaliação`, `Final do período de avaliação` e `Manual`. `fromLegacy()` aceita as variantes acentuadas (`Início`/`Fim`) usadas em textos antigos.

- `Manual`: disparado via `EmailController` (exige modelo ativo Manual por classe de e-mail) ou via `MailTemplateController@test` (envio de exemplo).
- `Única`, `Mensal`, `Inicio do período de avaliação`, `Final do período de avaliação`: agendadas pelo `ScheduledTasks` no serviço `scheduler` (ver Seção 8).

### 11.3 URLs assinadas
Os links de autoavaliação, avaliação de docente e frequência são gerados por `App\Support\PublicLink` com `URL::temporarySignedRoute(...)` (`DEC-14`/`TEC-05`). A expiração usa `CalendarWindow` no fuso `America/Sao_Paulo`: frequência ao fim do mês corrente (23:59:59) e avaliação ao fim de `end_date_evaluations` do período. O controller valida `hasValidSignature()`; o envio público (`store`) revalida a assinatura, exige que o identificador do corpo coincida com o parâmetro assinado, confere janela e estado `Ativo`, aplica `DB::transaction`/auditoria e invalida o link após a submissão única (edição posterior exige login do titular). As rotas públicas usam `throttle:public-evaluation` (10/min por IP+seleção) e `throttle:public-frequency` (20/min por IP). O parâmetro `redirect` do login SenhaÚnica é sanitizado por `App\Rules\InternalRedirect` no middleware `SanitizeLoginRedirect` (apenas caminhos internos relativos).

**Desvio global de e-mail (corrigido — `TEC-07`):** não há
`Mail::alwaysTo(MAIL_DEV_TEST)` em ambiente algum. Desenvolvimento usa Mailpit
ou mailer `array`/`log`; produção usa exclusivamente o SMTP configurado.

> **Implementado (`P1-C04`, `DEC-13`/`TEC-05`):** todos os mailables estão em
> fila (`ShouldQueue`), a caixa de saída e o reenvio seletivo de falhas estão
> ativos; a invalidação de uso único na avaliação segue o `P0-C12`.

---

## 12. Relatórios e Geração em LaTeX

- `config/laratex.php`: `binPath=scripts/pdflatex-safe.sh` (wrapper que força `-no-shell-escape`, `openin_any=p` e `openout_any=p`), `tempPath=app/`; `LARATEX_PATH` permite sobrescrever em ambientes com wrapper equivalente. O wrapper entra no diretório do `.tex` e passa o arquivo relativo, então os templates referenciam assets como `images/...` e `graphs/...` (relativos a `storage/app`), compatíveis com o modo paranoid.
- **Script Python de gráficos** (`app/Scripts/Python/create_graphs.py`) conecta-se via credenciais do env (`DB_HOST/PORT/USERNAME/PASSWORD/DATABASE`), lê `school_terms`, `selections`, `school_classes`, `departments`, `courses` e gera dois gráficos no diretório recebido em `--output-dir` (isolado por `ReportGraphService`):
  1. `monitorias_por_departamento.jpg` — barras empilhadas de monitorias por departamento ao longo dos semestres.
  2. `monitorias_pie_{st_id}.jpg` — pizza de monitores por tipo de curso (Pós-Graduação vs Graduação) e localização (IME vs fora); com `courses` vazio gera a legenda “Sem dados”.
- **`App\Services\Reports\ReportService`** é a fonte única das consultas e devolve `ReportData`. **`reports.latex`** (interno) e **`reports.latex-external`** (externo) recebem somente o DTO: visão geral global (turmas, monitores solicitados, inscrições, monitores eleitos) por departamento (MAC/MAP/MAE/MAT), tabela resumo geral, parágrafos de perfil dos monitores por curso com gráficos opcionais, e tabelas longas por departamento com monitores eleitos (disciplina, turma, professor solicitante, monitores com flags de voluntário e cursos). Nenhuma chamada Eloquent/DB ocorre no template.
- Relatórios são gerados sob demanda por quem tem a permissão (`make`) ou pelo endpoint externo protegido por token/Bearer (`external` → PDF em base64 no JSON).

**Regras normativas (`DEC-15`, `DEC-19`, `TEC-04`):**

- **Escape LaTeX:** todas as variáveis interpoladas são escapadas com `LatexEscaper`; caracteres permitidos em códigos/nomes de disciplina são validados; `pdflatex` roda com `-no-shell-escape` e restrições de leitura/escrita externa.
- **Cache por semestre:** o PDF é salvo em `storage` com trava contra geração simultânea; sem alterações no semestre (especialmente `Encerrado`), o download entrega o cache.
- **Serviço de relatório:** a consulta SQL/Eloquent sai dos templates LaTeX para um serviço/caso de uso dedicado; os templates recebem apenas dados prontos (`DEC-19`).

> **Implementado (`P1-C06`, `DEC-15`/`DEC-19`/`TEC-10`/`TEC-12`):** `ReportService`/`ReportData`, `ReportPdfCache` com lock/invalidação por observer, `ReportGraphService` com diretório isolado, `create_graphs.py` tolerante a `courses` vazio e `/v1/reports/external` versionado, com Bearer obrigatório em produção, dupla credencial, envelope único e `Sunset` documentados em `docs/openapi/report-external.yaml` (`ETP-033`).
- **Gráficos:** nomes de arquivo não colidem entre semestres e `create_graphs.py` não quebra com lista de cursos vazia (`TEC-10`).

---

## 13. Integração com o Replicado (Banco Acadêmico da USP)

**Porta única (`P1-C03`, `DEC-12`/`TEC-10`):** `App\Services\Replicado\ReplicadoService`
centraliza timeout, retry, cache curto e tradução de falhas. Os models e
controllers mantêm métodos públicos como fachada, mas **nenhum chama o pacote
diretamente** — todos usam `ReplicadoService::rows/fetch/vinculos`.

- `ReplicadoResult` distingue `ok`, `unavailable` e `not_found`; DTOs
  `PessoaData`, `VinculoData` e `TurmaData` normalizam o retorno.
- Runtime de produção usa PDO `dblib` próprio com `PDO::ATTR_TIMEOUT`
  (`REPLICADO_TIMEOUT`, padrão 5s); testes/E2E continuam usando o pacote
  substituído por `ReplicadoStubs`/`FakeReplicadoDb`.
- `REPLICADO_RETRY` limita retentativas curtas e `REPLICADO_CACHE_TTL` (padrão
  600s) define o cache de leituras; resultados `unavailable` **nunca** são
  cacheados.
- `User::syncVinculoRoles()` usa `ReplicadoService::vinculos` e
  `mostRecentVinculo`: se `unavailable`, preserva `Aluno`/`Docente` e registra
  warning; se `ok`, escolhe o vínculo ativo mais recente.
- `nome_social` é preenchido via Replicado e exibido por `nome_exibicao`
  (`nome_social ?: nompes/name`) em telas, e-mails e atestados.
- `codpes` é único em `users`, `students` e `instructors`; a migration
  `unique_codpes_and_dedupe` reatribui FKs antes de remover duplicatas.
- Consultas migradas: `Student` (pessoa/vínculo), `Instructor`
  (docente por codpes/turma), `SchoolClass` (disciplinas/turmas/estimativa),
  `ClassSchedule`, `Department`, `Course` e `User::getVinculosFromReplicadoByCodpes`.
  `getTelefonesFromReplicado` e `getSexo` foram removidos (`P1-C07`, `DEC-16`); `getPronounTreatment()` retorna tratamento neutro "Docente " sem consultar `sexpes`.

Configuração: `config/replicado.php` lê `REPLICADO_HOST/PORT/DATABASE/...`,
`REPLICADO_TIMEOUT`, `REPLICADO_RETRY` e `REPLICADO_CACHE_TTL`. Nenhum `env()`
é chamado em runtime.

**Regras normativas (`DEC-12`, `DEC-16`, `DEC-25`, `TEC-09`, `TEC-12`):**

- **Camada centralizada:** toda consulta ao Replicado passa por um único serviço/adaptador interno, com **timeout curto**, captura segura de falhas (sem `die()`) e **cache temporário** para listagens (ex.: atestados).
- **Tolerância a quedas:** o sistema distingue *erro/indisponibilidade* de *pessoa sem vínculo*. Com o Replicado fora, usuários já cadastrados **mantêm seus papéis** e continuam acessando; apenas ações que exigem consulta inédita mostram aviso amigável.
- **Vínculo mais recente:** a verificação considera todos os vínculos ativos/mais recentes (matrícula restabelecida, pós-graduação, transição aluno→docente), atualizando papéis sem prender a conta no perfil antigo.
- **Nome social:** tem prioridade sobre o nome civil em telas, listas, e-mails e atestados.
- **Identidade única:** `codpes` é chave única em `users`, `students` e `instructors`; mudança de nome atualiza o registro, sem duplicar.
- **Minimização (`P1-C07`):** telefone pessoal removido das listagens da Comissão; consulta de sexo (`sexpes`) eliminada; redação neutra em e-mails, telas e atestados. Membros de Comissão ficam restritos ao próprio departamento; Presidente/Vice/Secretaria/Admin mantêm visão global.
- **Configuração compatível com cache:** nenhuma chamada direta a `env()` fora de `config/*.php`; configurações críticas validadas no boot.

> **Implementado (`P1-C08`, `DEC-18`/`TEC-12`):** índices aditivos e idempotentes
> em `students(nompes)`, `school_classes(school_term_id, department_id)`,
> `selections(school_term_id, sitatl)`, `selections(school_class_id, sitatl)`,
> pivôs, `queue_monitor(name/progress)`, `courses(schoolterm_id)` e
> `users(name)`; `users.codpes`, avaliações e curso permanecem únicos sem
> duplicação. Listagens paginadas com busca no servidor e N+1 removido.
>
> **Higiene de índice (`ETP-049`/`DTC-015`):** com `codpes` único em
> `users`/`students`/`instructors`, as antigas únicas compostas
> `students_codpes_nompes_unique` e `instructors_codpes_nompes_unique` são
> redundantes e foram removidas pela migration
> `2026_11_29_000030_drop_redundant_indexes_and_tables`. A tabela
> `queue_monitor` permanece com dono explícito e retenção.

---

## 14. Referência de Validação (Form Requests)

Todos os 47 Form Requests foram inspecionados. **Nenhum realiza autorização em `authorize()` (retornam literal `true`/`false`).** Regras de validação principais:

**SchoolTerm** (`Store`/`Update`): `year` numérico; `period` em `1° Semestre,2° Semestre`; `status` usa os 3 estados canônicos `Em Preparação,Em Andamento,Encerrado` (`DEC-07B`); o mapeamento legado `Aberto`/`Fechado` é aceito apenas na leitura de registros históricos; `max_enrollments` numérico >0; `public_notice` PDF ≤1000KB (`sometimes` no update); todas as datas `date_format:d/m/Y` com restrições `before` pareadas.

**SchoolClass** (`Store`): `periodoId` numérico; `department_id` numérico; `codtur` numérico; `coddis`,`nomdis`,`tiptur` obrigatórias; `dtainitur`/`dtafimtur` `d/m/Y` com `before`; `horarios.*` array com `diasmnocp in seg,ter,qua,qui,sex,sab,dom`, `horent`/`horsai` `H:i` em ordem; `instrutores.*.codpes` numérico. (`Update` omite codtur/coddis/nomdis/periodoId/department_id.)

**Requisition** (`Store`/`Update`): `school_class_id` numérico **e existente**; `requested_number` numérico >0; `priority` em `1,2,3`; `recommendations.*.codpes` numérico; `activities.*` nas 3 atividades padrão; `scholarships.*` exists em Scholarship.

**Enrollment** (`Store`): `school_class_id` numérico **e existente**; booleanos; `preferencia_horario` obrigatória; `observacoes` max 65500; `scholarships.*` exists. Além disso, `EnrollmentEligibility` aplica no servidor o limite por `coddis` e o histórico escolar obrigatório, com dispensa auditada apenas pela Secretaria. (`Update` idêntico, sem school_class_id.)

**SchoolRecord**: arquivo obrigatório, PDF, ≤1000KB. **Selection**: `enrollment_id` numérico (store); `school_class_id`+`codpes` numéricos e `dispensar_historico`/`motivo_dispensa` opcionais (selectUnenrolled). **Frequency** `UpdateFrequencyRequest`: regras vazias (autorização tratada no controller). **SelfEvaluation** store/update: exige `selection_id`, `selection_hash`, `student_amount`,`homework_amount`,`workload` inteiros, opcionais `secondary_activity`/`workload_reason`/`comments`; `comments` ≤1000. **InstructorEvaluation** store/update: `ease_of_contact`,`efficiency`,`reliability`,`overall` em `0,1,2`; `comments` ≤1000 nos dois sentidos (`config('monitoria.forms.comments_max')`, exibido na tela com `maxlength`).

**MailTemplate**: `name` obrigatória; `subject` ≤256; `body` ≤8192; `sending_date`/`sending_hour` obrigatórios exceto `Manual`; `SafeMailTemplate` bloqueia diretivas PHP e `AllowedMailTemplatePlaceholders` rejeita variáveis fora do catálogo da `mail_class` (`P1-C04`). **User** `UserRequest`: `email` única (respeita o `id` atual); `roles` array min 1. O request da importação do banco antigo foi removido junto com o fluxo web (`DEC-09`). **Trigger requests**: arrays de IDs.

**Regra personalizada:** `StorageFileExists` — verifica `Storage::exists(caminho)` para caminhos de arquivo baixáveis; mensagem "O arquivo não foi encontrado no servidor. Entrar em contato com o administrador da pagina."

> **Implementado no `P0-C10` (`TEC-03`):** `store()` aplica as mesmas regras do `create()` (vínculo do docente, janela aberta, `max_enrollments` por disciplina e histórico escolar), com `exists` nos `school_class_id`.
>
> **Implementado no `P2-C01` (`DEC-23`):** os 12 Form Requests permanentemente
> bloqueados foram removidos. O endurecimento dos requests de
> disparo/relatório/teste (`exists`/`email`, `ano`/`periodo` estritos) foi
> concluído nos commits de `TEC-08`/`P1`.

---

## 15. Matriz de Autorização (normativa — `DEC-11`, `DEC-12B`, `DEC-16`, `TEC-08`)

Esta matriz é a **fonte única** para menu lateral, Policies e controllers, e está materializada em `config/permissions.php` (`P1-C01`). O papel `Monitor` **não existe** (seeder + migration de limpeza). `Administrador` tem todas as permissões e é o único que atribui/remove o papel de Administrador.

| Permissão / ação | Secretaria | Docente | Aluno | Presidente | Vice Pres. | Membro Comissão |
|---|---|---|---|---|---|---|
| visualizar todos inscritos / históricos | ✔ (todos os deptos) | | | ✔ (todos os deptos) | ✔ (todos os deptos) | ✔ (somente próprio depto) |
| visualizar menu de configuração | ✔ | ✔ | | | | |
| editar usuario | ✔ (exceto Admin, com auditoria) | | | | | |
| visualizar periodo letivo | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| criar/editar periodo letivo | ✔ | | | | | |
| visualizar turma | ✔ | ✔ (próprias) | ✔ | ✔ | ✔ | ✔ (próprio depto) |
| criar/editar turma | ✔ | ✔ (somente próprias e do próprio departamento; sem alterar docentes) | | | | |
| importar turmas do replicado | ✔ | | | | | |
| buscar turmas | ✔ | | | | | |
| visualizar docente | ✔ | | | | | |
| visualizar solicitação de monitor | ✔ | ✔ (próprias) | | ✔ | ✔ | ✔ (próprio depto) |
| criar/editar solicitação de monitor | ✔ (editar/transferir/excluir) | ✔ (próprias) | | | | |
| gerenciar solicitação de monitor | ✔ (global) | | | | | |
| visualizar inscrição | ✔ | | ✔ | ✔ | ✔ | ✔ (próprio depto) |
| fazer/editar/deletar inscrição | | | ✔ (dentro da janela; não altera voluntariedade após seleção) | | | |
| Selecionar monitor | ✔ | | | ✔ (todos os deptos) | | ✔ (próprio depto) |
| Preterir monitor | ✔ | | | ✔ (todos os deptos) | | ✔ (próprio depto) |
| Disparar emails | ✔ | | | | | |
| registrar/ver frequência | ✔ (com auditoria) | ✔ (todas as turmas que ministra) | | | | |
| gerar relatorio | ✔ | | | ✔ | ✔ | ✔ (próprio depto) |
| visualizar monitores | ✔ | ✔ (próprias turmas) | | ✔ | ✔ | ✔ (próprio depto) |
| Editar E-mails | | | | | | |
| Editar modelos de e-mail (código/variáveis) | | | | | | |
| Visualizar auto avaliações | ✔ | | | ✔ | ✔ | ✔ (próprio depto) |
| Visualizar avaliações dos docentes | ✔ | ✔ (próprias) | | ✔ | ✔ | ✔ (próprio depto) |
| Emitir/Solicitar Atestado | ✔ | | ✔ (próprias) | | | |
| baixar histórico escolar | ✔ | | | ✔ | ✔ | ✔ (próprio depto) |
| dispensar histórico escolar | ✔ (excepcional, com justificativa e auditoria) | | | | | |
| alterar bolsista/voluntário pós-seleção | ✔ (exclusivo) | | | | | |
| visualizar auditoria | ✔ | | | | | |
| visualizar monitor de fila (`/monitor/*`) | ✔ | | | | | |

Regras de acesso complementares:

- **Secretaria:** opera períodos, turmas, solicitações (inclusive **editar, transferir o docente responsável ou excluir**, com auditoria — `DEC-12B`), inscrições, seleção, desligamento, relatórios, atestados e usuários (exceto Admin). Tem acesso efetivo à tela de frequências.
- **Presidente de Comissão:** permissão **efetiva** de selecionar/preterir em **todos os departamentos**, além de visão global de inscritos e históricos.
- **Vice-Presidente, Secretaria e Admin:** visão de inscritos/históricos de **todos os departamentos**.
- **Membro de Comissão:** restrito ao próprio departamento; pode acumular docência, com registro em auditoria.
- **Docente:** restrito às próprias turmas; **proibido** alterar a lista de professores da turma ou criar turma fora do departamento. A frequência é permitida a **todos os docentes atuais da turma**.
- **Aluno:** vê apenas as próprias inscrições e o próprio histórico pelas telas de inscrição; não possui a permissão `visualizar todos inscritos`.
- **Edição de modelos de e-mail:** restrita ao **Administrador**.
- **`LOG_AS_ADMINISTRATOR`:** revoga o papel quando o `codpes` é removido da lista.
- **Auditoria:** o Gate `visualizar auditoria` é restrito a Administrador/Secretaria; a trilha é imutável e escrita apenas por `AuditLogger`.
- **`/monitor/*`:** restrito a Admin/Secretaria, com DTO mínimo e sem stack trace/dados brutos.
- **`/instructors` JSON:** atrás do Gate `visualizar docente`; `electedTutors` valida vínculo/escopo.
- **Higiene de acessos:** Secretaria/Admin revisam semestralmente a lista de membros da Comissão na abertura do período.

Views e controllers devem obedecer exatamente a esta matriz (fim das divergências entre menu, Policy e controller).

**Comparação de departamento (`P0-C09`):** toda checagem de escopo usa `App\Services\DepartmentScope` ou o `department_id` inteiro (`sameDepartment`/`sameDepartmentId`/`instructorDepartment`). É proibido comparar models de `Department` com `==`, que depende de atributos internos e já produziu autorização indevida em `SelectionController`.

**Implementado no `P1-C01`:** a matriz é aplicada pelo seeder
(`config/permissions.php`), o papel `Monitor` foi removido, o Presidente passou
a selecionar/preterir globalmente, a visão global de Vice/Secretaria/Presidente
foi ampliada, a edição de modelos permanece restrita ao Admin, e os endpoints
`/monitor/*` e `/instructors` JSON têm Gate antes de consultar o Replicado, com
DTO mínimo. A autonomia da Secretaria sobre solicitações (`DEC-12B`) entra no
`P1-C02`; a liberação de frequência a **todos os docentes atuais** da turma é
concluída no `P1-C02`/`P1-C04`.

---

## 16. Fundação para Testes / Checklist de Cenários

Esta seção enumera cenários testáveis agrupados por domínio, para guiar a geração de testes baseados em cenários.

**Fundação de Enums (`P0-C03`):** `tests/Unit/EnumsTest.php` cobre valores, labels, `fromLegacy`, vigência/finalidade e transições proibidas; `tests/Feature/Scenario/StatusMigrationTest.php` prova que a migration normaliza `Aberto`/`Fechado`/`Concluido` e que o `down()` reverte apenas esses valores. `ScenarioTestCase` criou helpers com o vocabulário canônico, mantendo a leitura dos valores legados.

### 16.1 Período Letivo
- [x] Enums `SchoolTermStatus` e `SelectionStatus` como fonte única dos estados.
- [x] Migration de normalização dos valores legados, com `down()` reversível.
- [ ] Criar período **Em Preparação** quando já existe outro Em Preparação → bloqueado.
- [ ] Criar período **Em Andamento** quando já existe outro Em Andamento → bloqueado.
- [ ] Criar período sem `(ano, semestre)` duplicado; duplicidade deve ser **rejeitada** (não sobrescrever).
- [ ] Preparar próximo semestre enquanto o atual está Em Andamento → permitido.
- [ ] Criar período com datas inválidas (início > fim) → erros de validação.
- [ ] Janela inclusiva até 23:59:59 em `America/Sao_Paulo`.
- [ ] Enviar/substituir edital em PDF; rejeitar não-PDF; rejeitar >1000KB.
- [ ] Baixar edital por **link `GET` público e compartilhável por semestre**; caminho inexistente falha.
- [ ] Fechamento/catch-up: período vencido conclui monitorias ativas mesmo após reinício do servidor.

### 16.2 Turma
- [ ] Store de nova turma (codtur+coddis) — cria turma, anexa instrutores, horários.
- [ ] Store de codtur+coddis duplicado:
  - sem instrutores → anexa instrutores/horários e atualiza;
  - com instrutores → aviso, sem alteração.
- [ ] Update desanexa/reanexa instrutores e horários.
- [ ] Destroy desanexa pivôs e exclui **somente cadastro sem histórico**; com monitorias/frequências/avaliações/atestados vinculados, a exclusão é bloqueada (`DEC-05`).
- [ ] Import do Replicado **sempre em fila**, com erro explícito na tela em caso de falha.
- [ ] Política aditiva de docentes: adiciona do Replicado sem remover vínculos manuais da Secretaria.
- [ ] Index com escopo por papel: Docente vê as próprias turmas; Membro vê as do departamento; demais veem todas.
- [ ] Busca por coddis.

### 16.3 Solicitação de Monitor
- [ ] Não-Docente bloqueado; período encerrado / janela de solicitação encerrada / período vigente divergente → redireciona com aviso.
- [ ] Create exige ser instrutor da turma + período de solicitação ativo.
- [ ] Store persiste atividades, recomendações (criando alunos do Replicado) e bolsas.
- [ ] Update substitui atividades/recomendações/bolsas.

### 16.4 Inscrição e Histórico Escolar
- [x] Deve enviar o histórico escolar antes de se inscrever (redireciona para schoolRecords.create).
- [x] Inscrição cria uma inscrição em **cada** turma da `coddis` do período.
- [x] Guarda de máximo de inscrições (`max_enrollments`) por `coddis`, revalidada também em `enrollments.store` (`TEC-03`).
- [x] Histórico escolar obrigatório no `store`, com dispensa excepcional da Secretaria justificada e auditada.
- [ ] Update propaga para todas as inscrições da mesma coddis e ressincroniza bolsas.
- [ ] Delete bloqueado se houver seleção na disciplina; senão exclui todas as inscrições da mesma coddis.
- [ ] showAll lista todos os alunos com inscrições num período.

### 16.5 Seleção
- [x] `SelectionStatus` cobre os 5 estados e `SelectionStatusMachine` define as transições permitidas/proibidas.
- [x] Eleição cria **Aguardando Confirmação** (`Selecionado`) **sem frequências**.
- [x] Confirmação do aluno dono autenticado → `Ativo` + frequências criadas.
- [x] Recusa → `Recusado`, libera vaga e aluno para outra disciplina.
- [x] Unicidade estrita: máx. 1 monitoria vigente por aluno/semestre e por turma (coluna gerada `vigente` + `UNIQUE`).
- [x] Turma multi-docente vincula a solicitação correta (`RequisitionResolver`).
- [x] Proibida re-seleção destrutiva por cima de monitoria ativa; reelegibilidade de desligado gera **novo registro**.
- [x] Preterir só `Aguardando Confirmação`; Desligar só `Ativo`, apagando apenas meses futuros não registrados e preservando avaliações.
- [x] "Eleger não inscrito" grava `selecionado_sem_inscricao`, autor e `motivo_sem_inscricao`.
- [ ] Bloqueio quando aluno já tem monitoria vigente em outra turma.
- [ ] Membro Comissão só seleciona no próprio departamento; Presidente seleciona em todos.
- [ ] `requested_number`/`priority` informativos, com alerta visual ao exceder.
- [ ] Limite de inscrições por `coddis` validado no `store`; histórico obrigatório.
- [ ] `selectUnenrolled` marca `selecionado_sem_inscricao=true` com autor/motivo e gera vínculo visível na frequência.
- [ ] Preterir só em `Selecionado`, com modal; após `Ativo`, só Desligar.
- [ ] Remanejamento via Preterir/Desligar + Nova Eleição.
- [ ] Auditoria de seleção/confirmação/recusa/preterição/desligamento.

### 16.6 Frequência
- [x] Criação **na confirmação** da monitoria, vinculada ao `school_term_id` da turma.
- [x] `PATCH` idempotente recebendo `registered` explícito (sem inversão cega).
- [x] Bloqueio quando a seleção não é `Ativo` ou o período não está `Em Andamento`.
- [x] Janela de mês: bloqueada antes do dia 20 e para meses futuros; valida mês letivo do semestre.
- [x] Retificação retroativa permitida em `Em Andamento`, com `frequency.changed` (antes/depois).
- [x] Todos os docentes atuais da turma e a Secretaria/Admin com `registrar frequencia` podem registrar/retificar, com auditoria.
- [x] `show` acessível via URL assinada temporária válida; docente autenticado da turma + tutor pertence à turma.

### 16.7 Monitores
- [ ] Revoke exige Secretaria/Admin + `Ativo`; exclui frequências futuras não registradas; define Desligado + motdes + dtafimvin.
- [ ] Alternância voluntário/não voluntário apenas quando `Ativo`.

### 16.8 Atestado de Monitoria
- [ ] Terminologia única "Atestado de Monitoria" e botão "Solicitar Atestado" (`POST`).
- [ ] Vínculo em Andamento só para `Ativo`; Conclusão só para `Concluído` (com frequência mínima).
- [ ] `Desligado`, `Recusado` e `Aguardando Confirmação` não emitem atestado, com motivo claro.
- [ ] Protocolo de solicitação registrado; falha explícita se `CERTIFICATE_SECRETARIA_EMAIL` vazio.
- [ ] Nome/cargo da coordenação configurável; escape LaTeX; assinatura no USP ASSINA.
- [ ] Propriedade verificada; `GET` de emissão migra para `POST`.

### 16.9 Avaliações
- [ ] Autoavaliação create/store via link assinado (hash sobre JSON da seleção) vs dono autenticado; período deve estar na janela de avaliação.
- [ ] Avaliação de docente: permissão de **docente atual da turma** e janela de período.
- [ ] updateOrCreate garante uma avaliação por seleção.

### 16.10 E-mails
- [ ] Trigger exige modelo ativo Manual por classe de e-mail (senão aviso).
- [ ] Trigger de seleção envia e-mail ao instrutor + todos os alunos selecionados.
- [ ] Trigger de frequência envia e-mail a **todos os docentes da turma** com link assinado temporário; e-mail cancelado se monitor não `Ativo`.
- [ ] Triggers de autoavaliação/avaliação de docente apenas para seleções sem avaliação.
- [ ] Validação de mês para registros de frequência (meses permitidos, clamp nos limites).
- [ ] Todos os mailables em fila, com isolamento por destinatário e histórico (caixa de saída).
- [ ] Reenvio apenas de falhas, sem duplicar envios bem-sucedidos.
- [ ] Links assinados temporários; link de avaliação invalidado após submissão única.

### 16.11 Modelos de E-mail
- [ ] Nome duplicado rejeitado (store e update excluindo a si mesmo).
- [ ] Dois modelos ativos com envio Manual para a mesma mail_class rejeitados (update e activate).
- [ ] Frequência Manual limpa sending_date/hour.
- [ ] E-mail de teste usa um exemplo real; falha graciosamente se nenhum existir.

### 16.12 Usuários
- [ ] update desanexa todos os papéis e depois atribui os selecionados.
- [ ] busca por nome/codpes/papéis.
- [ ] Sincronização automática de papéis `Aluno`/`Docente` por vínculos no save; `LOG_AS_ADMINISTRATOR` concede Admin.

### 16.13 Relatórios
- [ ] `make` exige permissão; executa o script de gráficos e retorna PDF.
- [ ] `external` exige token correto + ano + periodo; retorna PDF em base64. **No sucesso, `status: true`**; token/parâmetros errados → `status: false` + mensagem.
- [ ] `Authorization: Bearer` aceito; query string em transição.
- [ ] `ano`/`periodo` com validação estrita; cache de PDF por semestre com lock.

### 16.14 Importação do Banco Antigo
- [x] Fluxo web **removido** (`DEC-09`): rotas `/olddb` e
  `/monitor/getImportOldDBJob` retornam 404; controller, job, request, view e
  item de menu não existem (`LegacyImportRemovedTest`).
- [ ] Eventual importação histórica só por script controlado de linha de
  comando, com backup e validação, fora da aplicação.

### 16.15 Comandos
- [ ] `report:compare-classes` em table/json/csv; comportamentos das opções; falhas de validação de ambiente.
- [ ] `sync:class-instructors` JSON de dry-run vs transação commitada; garantia de só-aditivo; rollback em falha.

### 16.16 Agendamento
- [x] E-mails por cada tipo de frequência (Única/Mensal/Inicio/Final da avaliação) via `ScheduledTasks`.
- [ ] Ajuste do dia 31 para o último dia válido do mês.
- [x] Fechamento automático: períodos vencidos são encerrados e `Ativo` → `Concluído`.
- [x] Serviço `scheduler` dedicado com `withoutOverlapping`/`onOneServer` e `Cache::lock`.
- [x] Catch-up: `SchoolTermClosureService` fecha períodos vencidos mesmo após indisponibilidade.
- [x] Alerta/healthcheck quando o agendador não executa (heartbeat de 300s).

### 16.17 Verificação automática (`DEC-21`)

- [x] Subconjunto crítico rodando com **fila e agendador reais** (`QueueSchedulerIntegrationTest`), sem `skip` em fluxos P0.
- [x] Larastan/PHPStan no CI com baseline, impedindo novos erros 500 por nulos.
- [x] Factories preenchidas e verificação automática de acessibilidade nas telas principais.
- [x] Testes de regressão para troca de docente na turma, eleito sem inscrição visível na frequência, bloqueio entre departamentos, preservação de estado após 403 e falha do Replicado.
- [x] Higiene de testes (`TEC-13`): guarda de ambiente no `FictitiousMonitorSeeder`; relógio congelado (`Carbon::setTestNow`) em `TutorScenarioTest`; `KernelScenarioTest` executa `schedule:run` real; trait importada de `Znck\Eloquent\Traits\BelongsToThrough` (namespace do pacote `staudenmeir`).

---

*Fim do documento. Atualizado em 2026-11-28 conforme o Consolidado Oficial de Decisões (`DEC-01` a `DEC-25`, `DEC-07B`, `DEC-12B`, `TEC-01` a `TEC-14`). A análise original do código-fonte é de 2026-08-21.*