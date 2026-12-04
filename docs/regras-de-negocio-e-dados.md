# Regras de Negócio, Autorização e Modelo de Dados — Sistema de Monitoria (IME-USP)

Este documento descreve o funcionamento real do domínio, as máquinas de estado, a matriz de autorização efetiva no código-fonte, o dicionário de dados (incluindo o que é garantido pelo banco vs. pela aplicação) e o ciclo de vida dos dados pessoais.

---

## Sumário

1. [Ciclo de Vida do Período Letivo](#1-ciclo-de-vida-do-período-letivo)
2. [Máquina de Estados da Monitoria (`Selection.sitatl`)](#2-máquina-de-estados-da-monitoria-selectionsitatl)
3. [Atores, Papéis e Matriz Real de Autorização](#3-atores-papéis-e-matriz-real-de-autorização)
4. [Regras de Negócio por Módulo](#4-regras-de-negocio-por-módulo)
5. [Modelo de Dados e Diagrama ER](#5-modelo-de-dados-e-diagrama-er)
6. [Dados Pessoais (PII), Exclusão e Retenção](#6-dados-pessoais-pii-exclusão-e-retenção)
7. [Limitações Conhecidas de Domínio e Dados](#7-limitações-conhecidas-de-domínio-e-dados)

---

## 1. Ciclo de Vida do Período Letivo

O sistema opera organizado em semestres letivos (`SchoolTerm`), identificados pela chave única `(year, period)`, onde `period` assume `'1° Semestre'` ou `'2° Semestre'` e `status` assume `'Aberto'` ou `'Fechado'`.

```mermaid
flowchart TD
    A["1. Abertura do Período Letivo<br/>(SchoolTerm status = Aberto + Edital PDF)"] --> B["2. Importação de Turmas do Replicado<br/>(SchoolClass, Department, Instructor, ClassSchedule)"]
    B --> C["3. Janela de Solicitações<br/>(Docentes criam Requisition + Activities + Recommendations)"]
    C --> D["4. Janela de Inscrições<br/>(Alunos enviam SchoolRecord PDF + Enrollment por coddis)"]
    D --> E["5. Seleção pela Comissão<br/>(Selection sitatl = Ativo + 4 meses de Frequency + snapshot Course)"]
    E --> F["6. Período de Monitoria<br/>(Docentes registram Frequency a partir do dia 20 de cada mês)"]
    F --> G["7. Janela de Avaliação<br/>(SelfEvaluation do monitor + InstructorEvaluation do docente)"]
    G --> H["8. Fechamento das Seleções (finished_at 23:59)<br/>(Kernel converte Selection Ativo -> Concluido)"]
    H --> I["9. Pós-Período<br/>(Atestados via Secretaria/USP ASSINA + Relatórios PDF)"]
```

### Regras de Período e Janelas Temporais (`app/Models/SchoolTerm.php`)

Todas as datas de `SchoolTerm` são recebidas e exibidas no formato `d/m/Y` sob o fuso `America/Sao_Paulo` (`config/app.php:70`). Os mutators do model convertem datas iniciais para `startOfDay()` (`00:00:00`) e datas finais para `endOfDay()` (`23:59:59`) (`app/Models/SchoolTerm.php:48-83`).

| Regra / Janela | Método / Local | Comportamento Real no Código |
|---|---|---|
| **Único período `Aberto`** | `SchoolTermController@store:62-69` e `@update:124-131` | Antes de salvar um período com `status = 'Aberto'`, o controller verifica se já existe outro registro `Aberto`. Se existir, aborta com aviso (`Session::flash`). A regra é aplicada via código (não há constraint física para `status` no MySQL). |
| **Janela de Solicitação** | `SchoolTerm::isRequisitionPeriod()` (`:164-168`) | Ativa quando `start_date_requisitions <= now() <= end_date_requisitions`. |
| **Janela de Inscrição** | `SchoolTerm::isEnrollmentPeriod()` (`:170-174`) | Ativa quando `start_date_enrollments <= now() <= end_date_enrollments`. |
| **Janela de Avaliação** | `SchoolTerm::isEvaluationPeriod()` / `isInEvaluationPeriod()` (`:176-186`) | Ativa quando `start_date_evaluations <= now() <= end_date_evaluations`. |
| **Alinhamento de Período Aberto** | `RequisitionController@index:38-41` e `EnrollmentController@index:38-41` | O sistema exige que o período `Aberto` (`getOpenSchoolTerm()`) seja o **mesmo** período que está com a janela de solicitação/inscrição aberta. Se divergirem, bloqueia o acesso e orienta contatar a Secretaria. |
| **Recadastro de mesmo `(year, period)`** | `SchoolTermController@store:73` | Utiliza `SchoolTerm::updateOrCreate(['year' => ..., 'period' => ...], $validated)`: enviar um ano/semestre já existente no `store` sobrescreve o período existente em vez de duplicar. |
| **Fechamento em `finished_at`** | `app/Console/Kernel.php:67-83` | No dia `finished_at` exatamente às `23:59`, o agendador altera `sitatl` de todas as `Selection` `Ativo` daquele semestre para `Concluido`. **Atenção:** o agendador **não** muda `SchoolTerm.status` para `Fechado`; a Secretaria deve alterar o status manualmente ao encerrar o semestre. |

---

## 2. Máquina de Estados da Monitoria (`Selection.sitatl`)

O vínculo de um aluno eleito monitor é representado por `Selection` (`app/Models/Selection.php`), cujo estado fica na coluna string `sitatl`.

> **Nota:** no código-fonte em produção existem apenas três estados: `Ativo`, `Concluido` e `Desligado` (além da exclusão física na preterição).

```mermaid
stateDiagram-v2
    [*] --> Ativo: Eleição (SelectionController@store / selectUnenrolled)
    Ativo --> Concluido: Fechamento agendado (Kernel em finished_at às 23:59)
    Ativo --> Desligado: Desligamento (TutorController@revoke)
    Ativo --> [*]: Preterição sem presença registrada (SelectionController@destroy)
    Ativo --> Ativo: Reeleição na mesma inscrição (remove anterior e recria)
    Desligado --> Ativo: Reeleição na mesma inscrição (remove anterior e recria)
    Concluido --> [*]: Importação legada já nasce Concluido (ProcessImportOldDB)
```

| Transição / Ação | Onde Ocorre | Pré-condições e Efeitos Colaterais |
|---|---|---|
| **Eleger inscrito** (`store`) | `SelectionController@store:72-131` | Exige permissão `Selecionar monitor` e período `Aberto`. Se a inscrição já possuía `Selection`, **apaga** suas frequências, autoavaliação, avaliação docente e a seleção anterior (`:82-87`). Bloqueia se o aluno já tiver seleção em **outra turma** do período aberto (`:108-113`). Cria `Selection` com `sitatl = "Ativo"`, atualiza `Course` do aluno e cria 4 meses de `Frequency` (`registered = false`). |
| **Eleger não inscrito** (`selectUnenrolled`) | `SelectionController@selectUnenrolled:246-302` | Exige que o aluno não tenha inscrição na turma, não tenha seleção no período aberto e possua `SchoolRecord` no período aberto. Cria uma `Enrollment` sintética (`preferencia_horario = "Indiferente"`, observação automática) + `Selection` (`Ativo`) + 4 meses de `Frequency`. |
| **Preterir monitor** (`destroy`) | `SelectionController@destroy:173-202` | Exige permissão `Preterir monitor`. **Bloqueia** se existir qualquer `Frequency` do aluno na turma com `registered = true` (orientando usar o desligamento em `/tutors`). Caso contrário, apaga as frequências e exclui fisicamente a `Selection`. |
| **Desligar monitor** (`revoke`) | `TutorController@revoke:64-96` | Exige papel `Secretaria` ou `Administrador` e `sitatl == "Ativo"`. Exclui `frequencies` com `registered = false` e `month >= (int)date('m')` (preservando meses anteriores e presenças já registradas). Atualiza `sitatl = "Desligado"`, `motdes` (motivo obrigatório, máx. 512 caracteres) e `dtafimvin = date("d/m/Y")`. |
| **Concluir período** | `app/Console/Kernel.php:67-83` | Em `finished_at` às `23:59`, converte todas as seleções `Ativo` do semestre para `Concluido`. |

---

## 3. Atores, Papéis e Matriz Real de Autorização

A autorização utiliza `spatie/laravel-permission`, combinando verificações `Gate::allows('<permissão>')` e `Auth::user()->hasRole(...)` diretamente nos controllers e views.

> **Arquitetura de Policies:** os 6 arquivos em `app/Policies/*` (`EnrollmentPolicy`, `FrequencyPolicy`, `RecommendationPolicy`, `SchoolRecordPolicy`, `SelectionPolicy`, `StudentPolicy`) são **stubs com métodos vazios** e não estão registrados em `app/Providers/AuthServiceProvider.php:14-17`. Toda a autorização reside nos controllers.

### 3.1 Provisionamento Automático de Papéis e Pessoas

1. **No salvamento de `User` (`app/Models/User.php:51-115`):**
   - Se `str_contains((string) env('LOG_AS_ADMINISTRATOR'), (string) $user->codpes)` for verdadeiro, o usuário recebe o papel `Administrador`.
   - O método `syncVinculoRoles()` consulta `VINCULOPESSOAUSP` no Replicado para vínculos ativos (`dtafimvin IS NULL`):
     - `tipvin` contendo `ALUNOGR`, `ALUNOPOS` ou `ALUNOPOSESP` → atribui (ou remove, se não tiver mais) o papel `Aluno`.
     - `tipvin` contendo `SERVIDOR` com `tipfnc == 'Docente'` → atribui (ou remove) o papel `Docente`.
2. **No acesso à página inicial (`app/Http/Controllers/MainController.php:14-26`):**
   - Se o usuário logado tiver papel `Aluno` e seu `codpes` ainda não existir na tabela `students`, cria o registro via `Student::getFromReplicadoByCodpes`.
   - Se tiver papel `Docente` e não existir em `instructors`, cria o registro via `Instructor::getFromReplicadoByCodpes`.
3. **Papéis administrativos e de comissão:** `Secretaria`, `Membro Comissão`, `Presidente de Comissão`, `Vice Presidente de Comissão` e `Administrador` são atribuídos manualmente em `/users` (`UserController@update`). O papel `Monitor` é semeado em `RolesAndPermissionsSeeder.php:122` sem permissões associadas.

### 3.2 Matriz de Permissões Semeadas (`RolesAndPermissionsSeeder.php`)

O papel `Administrador` recebe `Permission::all()`.

| Permissão | Secretaria | Docente | Aluno | Membro Comissão | Presidente / Vice |
|---|:---:|:---:|:---:|:---:|:---:|
| `visualizar menu de configuração` | ✔ | ✔ | | | |
| `editar usuario` | ✔ | | | | |
| `visualizar periodo letivo` | ✔ | ✔ | ✔ | | |
| `criar periodo letivo` / `editar periodo letivo` | ✔ | | | | |
| `deletar periodo letivo` | *(só Admin)* | | | | |
| `visualizar turma` | ✔ | ✔ | ✔ | | |
| `criar turma` / `editar turma` | ✔ | ✔ | | | |
| `deletar turma` | *(só Admin)* | | | | |
| `importar turmas do replicado` / `buscar turmas` | ✔ | | | | |
| `visualizar docente` | ✔ | | | | |
| `visualizar/criar/editar solicitação de monitor` | | ✔ | | | |
| `visualizar inscrição` | ✔ | | ✔ | | |
| `fazer/editar/deletar inscrição` | *(só editar/deletar)* | | ✔ | | |
| `visualizar todos inscritos` | ✔ | | | ✔ | ✔ |
| `baixar histórico escolar` | ✔ | | | ✔ | |
| `Selecionar monitor` / `Preterir monitor` | ✔ | | | ✔ | |
| `Disparar emails` / `Editar E-mails` | ✔ | | | | |
| `registrar frequencia` | ✔ | ✔ | | | |
| `gerar relatorio` | ✔ | | | ✔ | |
| `visualizar monitores` | ✔ | | | ✔ | |
| `Emitir Atestado` | ✔ | | ✔ | | |
| `Visualizar auto avaliações` | ✔ | | | ✔ | ✔ |
| `Visualizar avaliações dos docentes` | ✔ | | | ✔ | ✔ |

### 3.3 Regras de Escopo e Divergências de Autorização nos Controllers

Além da tabela do seeder, os controllers aplicam regras adicionais (e apresentam algumas assimetrias importantes):

- **Escopo por Departamento para `Membro Comissão`:**
  - Em `SchoolClassController@index:58-60`, `SelectionController@index:44-50`, `@store:118-125`, `@destroy:189-196` e `TutorController@index:43-47`, quando o usuário é `Membro Comissão` (e não possui `Secretaria`), ele só visualiza e opera sobre turmas pertencentes ao departamento do seu registro em `instructors`.
- **`Presidente de Comissão` na Seleção:**
  - `SelectionController@index:41` e `@store:115` incluem `'Presidente de Comissão'` na checagem `hasRole(...)`, porém o `RolesAndPermissionsSeeder` **não** concede a permissão `Selecionar monitor` a esse papel — fazendo com que o `Gate::allows('Selecionar monitor')` barre o acesso na entrada do método (`:30`, `:74`).
- **Escopo de `Docente` em Turmas vs. Solicitações:**
  - Em `SchoolClassController@index:54-57`, o Docente só lista turmas que ministra. Em `RequisitionController@create:63` e `@edit:145`, há checagem `$turma->isInstructor(Auth::user()->codpes)`.
  - Porém, em `SchoolClassController@edit/update:165-208` e `RequisitionController@store/update:85-122,168-206`, o controller verifica apenas a permissão (`Gate::allows('editar turma')` / `editar solicitação de monitor`), sem repetir a verificação de vínculo com a turma.
- **Acesso a `/tutors` por `Docente`:**
  - `TutorController@index:48-52` permite que o `Docente` liste os monitores das suas solicitações (mesmo sem ter a permissão `visualizar monitores` que exibe o item no menu lateral). Na view `tutors/index.blade.php`, os botões "Desligar" e "Mudar" (voluntário) aparecem para todos, mas `TutorController@revoke` e `turnInto*` exigem papel `Secretaria` ou `Administrador` (`403` para Docente).

---

## 4. Regras de Negócio por Módulo

### 4.1 Turmas (`SchoolClassController`, `SchoolClass`)
- **Chave de negócio:** `(codtur, coddis)` é única no banco (`school_classes`).
- **Cadastro manual (`store:99-146`):**
  - Se não existir turma com `(codtur, coddis)`, cria o registro e vincula instrutores (buscando dados no Replicado via `Instructor::getFromReplicadoByCodpes`) e horários (`ClassSchedule`).
  - Se já existir o registro **sem instrutores vinculados**, vincula os instrutores/horários e atualiza os dados.
  - Se já existir **com instrutores**, rejeita com aviso.
- **Diferença entre importação síncrona e via fila (`import:228-263`):**
  - Quando `IS_SUPERVISOR_CONFIG=false`, importa de forma síncrona na requisição HTTP e **apenas cria** turmas cujo `(codtur, coddis)` ainda não exista.
  - Quando `IS_SUPERVISOR_CONFIG=true`, despacha o job `ProcessGetSchoolClassesFromReplicado`, que cria turmas novas e **também reescreve (`detach`/`attach`)** instrutores e horários das turmas já existentes.

### 4.2 Solicitações de Monitores (`RequisitionController`, `Requisition`)
- **Cardinalidade:** `SchoolClass` possui `hasOne(Requisition)` (`app/Models/SchoolClass.php:77-79`) e a tabela `requisitions` possui `UNIQUE(instructor_id, school_class_id)`. Na tela de listagem (`requisitions/index.blade.php:96-100`), se um co-docente da mesma turma já registrou solicitação, os demais docentes visualizam *"Já foi solicitado pelo Prof. Dr. ..."*.
- **Campos obrigatórios (`StoreRequisitionRequest`):**
  - `requested_number`: numérico `> 0`.
  - `priority`:
    - `3` → *Imprescindivel*
    - `2` → *Extremamente necessário, mas não imprescindivel*
    - `1` → *Importante, porém posso abrir mão do auxilio de um monitor*
  - `activities`: array contendo uma ou mais das três atividades semeadas (`Atendimento a alunos`, `Correção de listas de exercícios`, `Fiscalização de provas`).
- **Indicações e Bolsas:** o docente pode indicar alunos por `codpes` (criados/atualizados localmente a partir do Replicado e salvos em `recommendations`) e marcar outras bolsas (`others_scholarships`).

### 4.3 Histórico Escolar e Inscrições (`SchoolRecordController`, `EnrollmentController`)
- **Pré-requisito de Histórico Escolar:** ao acessar `GET /enrollments` (`EnrollmentController@index:46-48`), se o aluno não possuir registro em `school_records` para o período aberto, é redirecionado para `GET /schoolRecords/create`. O arquivo deve ser PDF de até 1000 KB (`StoreSchoolRecordRequest`) e é gravado em `storage/app/{year}{period[0]}/`.
- **Teto de inscrições (`max_enrollments`):** verificado em `EnrollmentController@create:83-88` contando a quantidade de `coddis` distintos em que o aluno já está inscrito no período.
- **Agrupamento por disciplina (`coddis`):**
  - Ao enviar `POST /enrollments` (`store:122-130`) para uma turma, o sistema localiza **todas as turmas do período** com o mesmo `coddis` e cria um registro em `enrollments` (e vínculos em `model_has_scholarships`) para cada uma delas.
  - A edição (`update:204-219`) e a exclusão (`destroy:242-264`) também propagam a operação para todas as inscrições do aluno naquele `coddis` no período.
- **Proteção contra exclusão de monitor eleito:** `destroy:248-256` impede que o aluno apague a inscrição se qualquer turma daquele `coddis` já tiver uma `Selection` vinculada à inscrição dele.

### 4.4 Seleção e Ordenação de Candidatos (`SelectionController`, `TutorController`)
- **Ordenação na tela de seleção (`SelectionController@enrollments:214-242`):** a coleção de inscritos da turma é ordenada (e invertida com `reverse()`) para exibir no topo:
  1. Alunos já eleitos na própria turma;
  2. Alunos recomendados pelo docente na `Requisition` (`recommendations`);
  3. Alunos que ainda não possuem seleção em outra turma do período aberto.
- **Regra de uma monitoria por semestre:** `SelectionController@store:108-113` e `selectUnenrolled:259` bloqueiam a eleição se o aluno já possuir `Selection` em outra turma do período `Aberto`.
- **Snapshot de Curso (`Course::getCourseFromReplicado`):** durante `SelectionController@store:95-99`, o sistema consulta o vínculo do aluno no Replicado na data `started_at` do período (`Graduação` via `PROGRAMAGR`/`CURSOGR` ou `PósGraduação` via `AGPROGRAMA`/`NOMECURSO`) e salva/atualiza o registro em `courses`.
- **Voluntariado (`TutorController@turnIntoVolunteer` / `turnIntoNonVolunteer:98-140`):** permitido apenas para `Secretaria`/`Administrador` quando `selection->sitatl == "Ativo"`, alterando `enrollment->voluntario` (`1` ou `0`).

### 4.5 Registro de Frequência (`FrequencyController`, `Frequency`)
- **Meses ativos por semestre (`Frequency::createFromSelection:32-51`):**
  - `1° Semestre`: meses `3, 4, 5, 6` (março a junho).
  - `2° Semestre`: meses `8, 9, 10, 11` (agosto a novembro).
- **Janela de registro (`FrequencyController@update:140-156`):**
  - A seleção correspondente deve estar com `sitatl == "Ativo"`.
  - Bloqueia se `frequency->month > date("m")` (mês futuro) ou se `frequency->month == date("m")` e `date("d") < 20` (antes do dia 20 do mês corrente).
  - Meses anteriores ao mês corrente permanecem abertos para marcação/desmarcação enquanto a seleção estiver `Ativo`.

### 4.6 Autoavaliação e Avaliação Docente (`SelfEvaluationController`, `InstructorEvaluationController`)
- **Acesso duplo (Sessão ou Link Assinado):** o formulário `create` pode ser aberto pelo usuário logado dono do vínculo ou através do link assinado (`URL::signedRoute`) recebido por e-mail, desde que `schoolterm->isInEvaluationPeriod()` seja verdadeiro (`SelfEvaluationController.php:104`, `InstructorEvaluationController.php:102`).
- **Validação de integridade no `store`:** quando submetido sem sessão autenticada, o controller valida o campo oculto `selection_hash` com `Hash::check(json_encode($selection->toArray()), $validated["selection_hash"])` e persiste via `updateOrCreate(['selection_id' => $selection->id])`.
- **Escalas:**
  - `SelfEvaluation.workload`: `0` (*Pesado*), `1` (*Razoável*), `2` (*Leve*).
  - `InstructorEvaluation` (`ease_of_contact`, `efficiency`, `reliability`, `overall`): `0` (*Ótimo*), `1` (*Bom*), `2` (*Regular*).

### 4.7 Atestados / Certificados (`CertificateController`)
- **Elegibilidade:** na listagem (`index:50-55`) entram seleções com `sitatl != "Desligado"`. Na geração (`make:83`), exige-se `sitatl == "Concluido"` ou `sitatl == "Ativo"`.
- **Fluxo diferenciado por perfil (`make:83-111`):**
  - **Secretaria ou Administrador:** compila imediatamente o template LaTeX (`certificates.completed` para `Concluido` ou `certificates.ongoing` para `Ativo`) via `LaraTeX` e faz o download de `atestado_{codpes}.pdf`.
  - **Aluno:** **não** baixa o PDF diretamente. O sistema busca um `MailTemplate` ativo com `mail_class = "NotifyCertificateRequest"` e `sending_frequency = "Manual"`, gera o PDF em memória e envia um e-mail com o anexo para `config('certificate.secretaria_email')` (`CERTIFICATE_SECRETARIA_EMAIL`), para que a Secretaria valide o documento no **USP ASSINA** e o envie ao aluno.

---

## 5. Modelo de Dados e Diagrama ER

### 5.1 Diagrama de Entidade-Relacionamento (As-Built)

- Linhas **sólidas (`||--o{`)**: chaves estrangeiras físicas (`FOREIGN KEY ... ON DELETE CASCADE`) criadas nas migrations.
- Linhas **tracejadas (`||..o{` / `||..o|`)**: relacionamentos implementados apenas no Eloquent/aplicação (tabelas sem constraint `FOREIGN KEY` física no MySQL).

```mermaid
erDiagram
    departments ||--o{ instructors : "FK department_id (CASCADE)"
    departments ||--o{ school_classes : "FK department_id (CASCADE)"
    school_terms ||--o{ school_classes : "FK school_term_id (CASCADE)"
    school_terms ||--o{ school_records : "FK schoolterm_id (CASCADE)"

    students ||--o{ school_records : "FK student_id (CASCADE)"
    students ||--o{ enrollments : "FK student_id (CASCADE)"
    school_classes ||--o{ enrollments : "FK school_class_id (CASCADE)"

    instructors ||--o{ requisitions : "FK instructor_id (CASCADE)"
    school_classes ||--o{ requisitions : "FK school_class_id (CASCADE)"
    requisitions ||--o{ recommendations : "FK requisition_id (CASCADE)"
    students ||--o{ recommendations : "FK student_id (CASCADE)"

    students ||--o{ selections : "FK student_id (CASCADE)"
    school_classes ||--o{ selections : "FK school_class_id (CASCADE)"
    enrollments ||--o{ selections : "FK enrollment_id (CASCADE)"
    requisitions ||--o{ selections : "FK requisition_id (CASCADE)"

    students ||--o{ frequencies : "FK student_id (CASCADE)"
    school_classes ||--o{ frequencies : "FK school_class_id (CASCADE)"

    instructors ||..o{ instructor_school_class : "pivô sem FK"
    school_classes ||..o{ instructor_school_class : "pivô sem FK"
    class_schedules ||..o{ class_schedule_school_class : "pivô sem FK"
    school_classes ||..o{ class_schedule_school_class : "pivô sem FK"
    activities ||..o{ activity_requisition : "pivô sem FK"
    requisitions ||..o{ activity_requisition : "pivô sem FK"

    selections ||..o| self_evaluations : "lógica hasOne (sem FK/UNIQUE)"
    selections ||..o| instructor_evaluations : "lógica hasOne (sem FK/UNIQUE)"
    students ||..o{ courses : "lógica (sem FK/UNIQUE)"
    school_terms ||..o{ courses : "lógica (sem FK/UNIQUE)"

    scholarships ||--o{ model_has_scholarships : "FK scholarship_id (CASCADE)"
    enrollments ||..o{ model_has_scholarships : "polimórfica model_id (sem FK)"
    requisitions ||..o{ model_has_scholarships : "polimórfica model_id (sem FK)"
```

### 5.2 Dicionário de Tabelas do Domínio e Nível de Garantia

| Tabela | PK / Índices `UNIQUE` no Banco | FKs Físicas (`ON DELETE CASCADE`) | Regras Garantidas Apenas na Aplicação (Código) |
|---|---|---|---|
| `users` | `id`, `UNIQUE(email)` | — | `codpes` (`int`) não possui `UNIQUE` no banco; sincronização de papéis via hook `User::saved`. |
| `school_terms` | `id`, `UNIQUE(year, period)` | — | Apenas um registro com `status = 'Aberto'` por vez (`SchoolTermController`). |
| `departments` | `id`, `UNIQUE(codset)` | — | Populada sob demanda a partir do Replicado (`nomabvset`, `nomset`, `sglund`, `nomund`). |
| `school_classes` | `id`, `UNIQUE(codtur, coddis)` | `school_term_id`, `department_id` | Datas `dtainitur`/`dtafimtur` convertidas via mutator `d/m/Y`. |
| `instructors` | `id`, `UNIQUE(codpes, nompes)` | `department_id` | Identidade lógica no código é `codpes`, mas a constraint inclui `nompes`. |
| `class_schedules` | `id`, `UNIQUE(diasmnocp, horent, horsai)` | — | `diasmnocp` em `seg..dom` validado no Form Request. |
| `instructor_school_class` | `id` *(sem UNIQUE)* | *(nenhuma)* | Desanexado/anexado manualmente no controller e no job de importação. |
| `class_schedule_school_class` | `id` *(sem UNIQUE)* | *(nenhuma)* | Desanexado/anexado manualmente no controller e no job de importação. |
| `requisitions` | `id`, `UNIQUE(instructor_id, school_class_id)` | `instructor_id`, `school_class_id` | Relação 1:1 por turma (`SchoolClass::hasOne`); `priority` (`1..3`) como `varchar`. |
| `activities` | `id`, `UNIQUE(description)` | — | 3 atividades padrão semeadas por `ActivitySeeder`. |
| `activity_requisition` | `id` *(sem UNIQUE)* | *(nenhuma)* | Sincronizado em `RequisitionController@store/update`. |
| `students` | `id`, `UNIQUE(codpes, nompes)` | — | Identidade lógica no código é `codpes`, mas a constraint inclui `nompes`. |
| `school_records` | `id`, `UNIQUE(student_id, schoolterm_id)` | `student_id`, `schoolterm_id` | Caminho `file_path` do PDF em `storage/app/{year}{period[0]}`. |
| `enrollments` | `id`, `UNIQUE(school_class_id, student_id)` | `student_id`, `school_class_id` | Criação/edição/exclusão em lote para todas as turmas do mesmo `coddis`. |
| `recommendations` | `id`, `UNIQUE(student_id, requisition_id)` | `student_id`, `requisition_id` | Recriadas em `RequisitionController@update`. |
| `selections` | `id` *(sem UNIQUE)* | `student_id`, `school_class_id`, `enrollment_id`, `requisition_id` | Unicidade por inscrição e regra de 1 seleção por aluno no período aberto; domínio de `sitatl`. |
| `frequencies` | `id`, `UNIQUE(student_id, school_class_id, month)` | `student_id`, `school_class_id` | Não possui FK para `selections.id`; meses `3..6` ou `8..11` e janela do dia 20 no código. |
| `scholarships` | `id` *(sem UNIQUE)* | — | 5 bolsas semeadas (`PEEG`, `PAE`, `PAPI`, `Pós do IME`, `Outras`); sem timestamps. |
| `model_has_scholarships` | `PRIMARY(scholarship_id, model_id, model_type)` | `scholarship_id` | Polimorfismo para `Enrollment` e `Requisition` sem FK no lado `model_id`. |
| `courses` | `id` *(sem UNIQUE)* | *(nenhuma)* | `updateOrCreate(['student_id', 'schoolterm_id'])` em `SelectionController@store`. |
| `self_evaluations` | `id` *(sem UNIQUE)* | *(nenhuma)* | 1 por `selection_id` via `updateOrCreate`; `workload` (`0..2`). |
| `instructor_evaluations` | `id` *(sem UNIQUE)* | *(nenhuma)* | 1 por `selection_id` via `updateOrCreate`; notas (`0..2`). |
| `mail_templates` | `id` *(sem UNIQUE)* | *(nenhuma)* | Unicidade de `name` e de modelo `Manual` ativo por `mail_class` validada no controller. |

---

## 6. Dados Pessoais (PII), Exclusão e Retenção

### 6.1 Inventário de Dados Pessoais Tratados

| Categoria | Atributos / Artefatos | Onde é Armazenado | Origem |
|---|---|---|---|
| **Identificação e Contato** | `codpes` (Nº USP), `nompes` / `name`, `codema` / `email` | `users`, `students`, `instructors` | SenhaÚnica (OAuth) e Replicado USP |
| **Contato Telefônico** | `codddi`, `codddd`, `numtel` | **Não persistido localmente** (consultado em tempo real e exibido em `/enrollments/showAll`) | Replicado (`TELEFPESSOA` via `Student::getTelefonesFromReplicado`) |
| **Sexo / Gênero** | `sexpes` (`M`/`F`) | **Não persistido localmente** (usado em tempo real para flexão de pronomes e texto de atestados) | Replicado (`PESSOA` via `Student::getSexo` e `Instructor::getSexo`) |
| **Acadêmico e Socioeconômico** | PDF do histórico escolar (`file_path`), curso (`nomcur`), `voluntario`, outras bolsas (`scholarships`), `observacoes` | `school_records`, `storage/app/{year}{period[0]}/*.pdf`, `courses`, `enrollments`, `model_has_scholarships` | Upload do aluno, formulário de inscrição e Replicado |
| **Desempenho e Vínculo** | Situação (`sitatl`), motivo de desligamento (`motdes`), presença mensal (`registered`), notas e comentários de avaliação, autor da seleção (`codpescad`) | `selections`, `frequencies`, `self_evaluations`, `instructor_evaluations` | Comissão, docentes e alunos |
| **Canais Técnicos** | Conteúdo bruto de CSV importado e stack traces; logs de aplicação | `jobs.payload`, `failed_jobs`, `queue_monitor`, `storage/logs/laravel.log`, `storage/logs/replicado.log` | Filas, Monolog e pacote `uspdev/replicado` |

### 6.2 Política Atual de Exclusão e Retenção

- **Sem `SoftDeletes` e sem expurgo automático:** nenhuma model utiliza `SoftDeletes` e o `app/Console/Kernel.php` não possui rotinas de expurgo ou anonimização. Dados e PDFs permanecem armazenados indefinidamente.
- **Efeito de `ON DELETE CASCADE`:** excluir uma `SchoolClass` (`SchoolClassController@destroy`) ou um `SchoolTerm` remove em cascata todas as `enrollments`, `selections`, `frequencies`, `requisitions` e `recommendations` vinculadas, enquanto registros em `self_evaluations`, `instructor_evaluations`, `courses` e arquivos físicos em `storage/app/` (que não têm FK física) permanecem no banco/disco.
- **Substituição de Histórico Escolar:** quando o aluno reenvia o histórico (`SchoolRecordController@update:120-124`), um novo arquivo PDF é gravado em `storage/app/{year}{period[0]}/` e o `file_path` é atualizado, mantendo o arquivo anterior no diretório.

---

## 7. Limitações Conhecidas de Domínio e Dados

| Tema | Comportamento Observado no Código | Evidência | Cuidado Operacional / Recomendação |
|---|---|---|---|
| **Aluno `Desligado` bloqueado em outra turma** | A verificação de "já eleito em outra turma do período aberto" não filtra `sitatl != 'Desligado'`. Um aluno desligado continua impedido pelo sistema de ser eleito para outra turma no mesmo semestre. | `SelectionController.php:108-113`, `Student.php:75-87` | Se um aluno desligado precisar assumir outra turma no mesmo semestre, é necessário preterir/remover a seleção antiga antes (caso não tenha presença) ou intervir via banco. |
| **Reeleição apaga histórico da mesma inscrição** | Se `SelectionController@store` for chamado para uma inscrição que já tem `Selection`, ele apaga `Frequency`, `SelfEvaluation`, `InstructorEvaluation` e a `Selection` antes de validar as demais guardas. | `SelectionController.php:82-87` | Evitar reeleger uma inscrição que já possui frequências ou avaliações consolidadas. |
| **Ramo autenticado de `FrequencyController@update`** | Quando `GET frequencies/{frequency}` é acessado por um docente logado **sem** o parâmetro `signature` na URL, o código referencia `$schoolclass->isInstructor(...)`, mas `$schoolclass` não está definida no método `update` (apenas `$frequency->schoolclass`), gerando erro 500. | `FrequencyController.php:132-135` | A view `frequencies/show.blade.php:35-37` já contorna isso gerando links com `URL::signedRoute('frequencies.update', ...)` (que entram pelo ramo `$request->has("signature")`). Sempre acionar o registro de presença pelos botões da tela `frequencies.show` ou pelo link do e-mail. |
| **Unicidade de pessoa por `(codpes, nompes)`** | As tabelas `students` e `instructors` usam `UNIQUE(codpes, nompes)` em vez de `UNIQUE(codpes)`, e o job `ProcessGetSchoolClassesFromReplicado` faz `updateOrCreate` usando `nompes` + `codpes`. | Migrations `2022_02_21_174312`, `2022_03_03_172712`; `ProcessGetSchoolClassesFromReplicado.php:65` | Se o nome de um docente ou aluno for alterado no Replicado, uma nova importação pode criar um segundo registro para o mesmo `codpes`. |
| **Solicitação de certificado sem `CERTIFICATE_SECRETARIA_EMAIL`** | Se o template `NotifyCertificateRequest` estiver ativo mas `CERTIFICATE_SECRETARIA_EMAIL` estiver vazio no `.env`, o e-mail não é disparado e o aluno ainda recebe a mensagem de sucesso. | `CertificateController.php:104-110` | Garantir que `CERTIFICATE_SECRETARIA_EMAIL` esteja sempre preenchido em produção. |
| **Guardas de inscrição aplicadas apenas nas telas GET** | A exigência de `SchoolRecord` é verificada em `EnrollmentController@index` e o teto `max_enrollments` em `EnrollmentController@create`, mas não são revalidados em `EnrollmentController@store`. | `EnrollmentController.php:46-48,83-88,101-134` | Manter o fluxo normal de navegação pelas telas do sistema. |
| **Autorização por objeto e edição de modelos** | A verificação de vínculo com o objeto (ex.: dono da inscrição ou da avaliação em `update`) não está centralizada em Policies, e modelos de e-mail (`MailTemplate`) são renderizados via `Blade::render`. | `app/Policies/*`, `app/Mail/*.php`, controllers | Manter as permissões administrativas (`Editar E-mails`, `Disparar emails`, `editar usuario`) restritas exclusivamente à equipe confiável da Secretaria e Administração. |