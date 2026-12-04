# Arquitetura, Fluxos Assíncronos e Integrações — Sistema de Monitoria (IME-USP)

Este documento descreve a arquitetura real (*as-built*) do monólito Laravel, a organização de diretórios e código ativo vs. inativo, o funcionamento das filas e do agendador, os contratos das integrações externas (`Replicado`, `SenhaÚnica`, `Python/LaraTeX`, `SMTP`, `Sentry`), os endpoints JSON expostos e a estrutura da suíte de testes.

---

## Sumário

1. [Visão Macro e Topologia](#1-visão-macro-e-topologia)
2. [Organização do Monólito Laravel](#2-organização-do-monólito-laravel)
3. [Filas, Jobs, Mailables e Agendador (`Kernel`)](#3-filas-jobs-mailables-e-agendador-kernel)
4. [Integrações Externas](#4-integrações-externas)
5. [Contratos JSON e Endpoints Internos/Externos](#5-contratos-json-e-endpoints-internosexternos)
6. [Arquitetura da Suíte de Testes (`ScenarioTestCase` e `ReplicadoStubs`)](#6-arquitetura-da-suíte-de-testes-scenariotestcase-e-replicadostubs)
7. [Limitações Conhecidas de Arquitetura e Integrações](#7-limitações-conhecidas-de-arquitetura-e-integrações)

---

## 1. Visão Macro e Topologia

O sistema é um **monólito Laravel 8 (`v8.83.23`) sobre PHP 7.4-FPM**, com renderização server-side (Blade + Bootstrap 4 / jQuery) e comunicação direta com o banco de dados local (MySQL 5.7) e com o banco acadêmico institucional Replicado (Sybase via `pdo_dblib`).

```mermaid
flowchart LR
    subgraph Clientes["Clientes e Atores"]
        U["Navegador Web<br/>(Aluno, Docente, Secretaria, Comissão)"]
        EXT["Consumidor Externo<br/>(GET /reports/external)"]
        CRON["Cron do Sistema<br/>(php artisan schedule:run)"]
    end

    subgraph App["Monólito Laravel 8 (PHP-FPM)"]
        NG["Nginx"] --> FPM["Controllers + Form Requests"]
        FPM --> MOD["Models Eloquent"]
        WK["Worker de Fila<br/>(queue:work / queue:listen)"] --> MOD
        CRON --> KRN["App\\Console\\Kernel"]
        KRN --> MOD
    end

    subgraph Subprocessos["Subprocessos Locais"]
        PY["Python 3<br/>(app/Scripts/Python/create_graphs.py)"]
        TEX["pdflatex<br/>(ismaelw/laratex)"]
    end

    subgraph Estado["Persistência e Estado Local"]
        MY[("MySQL 5.7<br/>(Domínio + jobs + queue_monitor)")]
        FS[("Disco Local storage/app<br/>(Editais, Históricos PDF, Gráficos, Temp TeX)")]
        SESS[("Sessão e Cache em Arquivo<br/>(storage/framework/*)")]
        RED[("Redis<br/>(Declarado no Compose, sem uso ativo)")]
    end

    subgraph Externos["Serviços Institucionais e Terceiros"]
        REP[("Replicado USP<br/>(Sybase via uspdev/replicado)")]
        SU["SenhaÚnica USP<br/>(OAuth 1.0a)"]
        SMTP["Servidor SMTP"]
        SEN["Sentry / GlitchTip"]
    end

    EXT --> NG
    FPM --> SESS
    FPM --> FS
    FPM --> PY
    FPM --> TEX
    WK --> TEX
    MOD -->|Eloquent| MY
    PY -->|SQLAlchemy + PyMySQL| MY
    PY -->|Grava JPGs| FS
    TEX -->|Lê JPGs e gera PDF| FS
    MOD -->|SQL Sybase via DB::fetchAll| REP
    FPM -->|OAuth| SU
    FPM -->|Mail::send| SMTP
    WK -->|ShouldQueue| SMTP
    KRN -->|Mail::send| SMTP
    FPM -->|Canal sentry| SEN
    WK -->|Canal sentry| SEN
```

---

## 2. Organização do Monólito Laravel

A aplicação segue uma arquitetura **centrada em Controllers e Models ActiveRecord**, sem camadas intermediárias de *Services*, *Actions* ou *Repositories*.

### 2.1 Responsabilidades por Diretório

| Diretório / Arquivo | Papel Real na Aplicação |
|---|---|
| `routes/web.php` | Registra quase todas as rotas da aplicação (CRUDs `Route::resource`, rotas customizadas de importação, seleção, frequência, relatórios, certificados e monitoramento de jobs) sob o grupo de middleware `web`. |
| `routes/api.php` | Contém apenas a rota padrão `GET /api/user` sob `auth:sanctum`. |
| `app/Http/Controllers/*` | 23 controllers: validam entrada via Form Requests, executam checagens de autorização inline (`Gate::allows`, `hasRole`, `Auth::check`), orquestram Models, disparam Jobs/Mailables e retornam views Blade, downloads ou JSON. |
| `app/Http/Requests/*` | 59 Form Requests que concentram as regras de formato/tipo (`rules()`). Nenhum Form Request implementa lógica de permissão em `authorize()` (retornam booleano fixo `true` ou `false`). |
| `app/Models/*` | 19 Models Eloquent. Além de relacionamentos locais (incluindo `Znck\Eloquent\Traits\BelongsToThrough` e `Staudenmeir\EloquentHasManyDeep\HasRelationships`), 7 Models executam SQL Sybase diretamente no Replicado. |
| `app/Jobs/*` | 2 Jobs assíncronos de longa duração (`ProcessGetSchoolClassesFromReplicado` e `ProcessImportOldDB`), instrumentados com a trait `IsMonitored` (`romanzipp/laravel-queue-monitor`). |
| `app/Mail/*` | 6 classes `Mailable` que compilam templates Blade salvos na tabela `mail_templates` e aplicam CSS inline (`public/css/mail.css`). |
| `app/Console/Commands/*` | 2 comandos Artisan (`CompareClassesCommand` e `SyncClassInstructorsCommand`) para auditoria e sincronização aditiva de docentes com o Replicado. |
| `app/Console/Kernel.php` | Define agendamentos dinâmicos baseados nos registros de `mail_templates` e `school_terms`. |
| `app/Rules/StorageFileExists.php` | Regra customizada que valida `Storage::exists($value)` nos downloads de edital e histórico escolar. |
| `app/Scripts/Python/create_graphs.py` | Script Python invocado via `Symfony\Component\Process\Process` para gerar gráficos estatísticos direto do MySQL. |
| `public/js/app.js` | Contém o bundle Webpack **e** todos os handlers jQuery customizados da interface (modais, busca AJAX no Replicado, datepicker pt-BR e DataTables). |

### 2.2 Mapa de Rotas Web Ativas (`routes/web.php`)

| Módulo | Rotas Principais | Controller Responsável |
|---|---|---|
| **Home** | `GET /` (`home`) | `MainController@index` |
| **Usuários** | `GET /users/loginas`, `GET /users/search`, `Route::resource('users')` | `UserController` |
| **Períodos Letivos** | `Route::resource('schoolterms')`, `POST /schoolterms/download` | `SchoolTermController` |
| **Turmas** | `GET /schoolclasses/{schoolclass}/enrollments`, `GET /schoolclasses/search`, `PATCH /schoolclasses/import`, `GET /schoolclasses/{schoolclass}/electedTutors`, `Route::resource('schoolclasses')` | `SchoolClassController` |
| **Docentes** | `GET /instructors/{instructor}/requisitions`, `GET /instructors/search`, `Route::resource('instructors')` | `InstructorController` |
| **Solicitações** | `Route::resource('requisitions')` | `RequisitionController` |
| **Alunos e Histórico** | `Route::resource('students')`, `POST /schoolrecords/download`, `Route::resource('schoolRecords')` | `StudentController`, `SchoolRecordController` |
| **Inscrições** | `GET /enrollments/showAll`, `Route::resource('enrollments')` | `EnrollmentController` |
| **Seleção** | `POST /selections/selectunenrolled`, `GET /selections/{schoolclass}/enrollments`, `Route::resource('selections')` | `SelectionController` |
| **Frequências** | `GET /frequencies`, `GET /frequencies/{schoolclass}/{tutor}`, `GET /frequencies/{frequency}` (`frequencies.update`) | `FrequencyController` |
| **Monitores** | `GET /tutors`, `PATCH /tutors/revoke/{selection}`, `PATCH /tutors/turnintovolunteer/{selection}`, `PATCH /tutors/turnintononvolunteer/{selection}` | `TutorController` |
| **Avaliações** | `GET /students/selfevaluations`, `Route::resource('selfevaluations')`, `GET /instructors/evaluations`, `Route::resource('instructorevaluations')` | `SelfEvaluationController`, `InstructorEvaluationController` |
| **Modelos e E-mails** | `GET /emails`, `GET /emails/selections`, `GET /emails/attendanceRecords`, `GET /emails/selfEvaluations`, `GET /emails/instructorEvaluations`, `POST /emails/trigger*`, `POST /mailtemplates/test`, `GET /mailtemplates/activate/{mailtemplate}`, `GET /mailtemplates/deactivate/{mailtemplate}`, `Route::resource('mailtemplates')` | `EmailController`, `MailTemplateController` |
| **Certificados** | `GET /certificates`, `GET /certificates/make/{selection}` | `CertificateController` |
| **Relatórios** | `GET /reports`, `POST /reports/make`, `GET /reports/external` | `ReportController` |
| **Importação Legada** | `GET /olddb`, `POST /olddb/import` | `OldDBController` |
| **Progresso de Jobs** | `GET /monitor/getimportschoolclassesjob`, `GET /monitor/getImportOldDBJob` | `MonitorController` |

### 2.3 Código Morto, Stubs e Scaffolding Não Utilizado

Para evitar confusão durante manutenções, os seguintes artefatos existem na árvore do projeto mas **não possuem implementação ativa**:

| Artefato | Situação Real | Evidência |
|---|---|---|
| `ActivityController`, `DepartmentController`, `RecommendationController` | Controllers gerados por scaffolding com todos os métodos vazios e **sem rotas** apontando para eles. Atividades, departamentos e indicações são manipulados diretamente por `RequisitionController` e `SchoolClassController`. | `app/Http/Controllers/{Activity,Department,Recommendation}Controller.php` |
| `app/Policies/*` (6 classes) | Todas as métodos estão vazios (`//`) e `$policies` está comentado em `AuthServiceProvider`. | `app/Policies/*.php`, `app/Providers/AuthServiceProvider.php:14-17` |
| `GET /students/test` (`students.test`) | Rota declarada em `routes/web.php:59`, mas o método `test()` **não existe** em `StudentController` (retorna erro 500 se invocada). | `routes/web.php:59`, `app/Http/Controllers/StudentController.php` |
| Métodos `Route::resource` vazios | Diversos controllers expostos via `Route::resource` mantêm métodos não utilizados vazios (ex.: `SchoolTermController@show/destroy`, `StudentController@create/store/show/edit/update/destroy`, `InstructorController@create/store/show/edit/update/destroy`, `SelectionController@create/show/edit/update`, `FrequencyController@create/store/edit/destroy`, `UserController@create/store/show/destroy`). | `app/Http/Controllers/*` |
| `Store*Request` / `Update*Request` com `authorize() => false` | `StoreActivityRequest`, `UpdateActivityRequest`, `StoreDepartmentRequest`, `UpdateDepartmentRequest`, `StoreFrequencyRequest`, `StoreInstructorRequest`, `UpdateInstructorRequest`, `StoreRecommendationRequest`, `UpdateRecommendationRequest`, `StoreStudentRequest`, `UpdateStudentRequest`, `UpdateSelectionRequest` retornam `false` em `authorize()`. | `app/Http/Requests/*` |

---

## 3. Filas, Jobs, Mailables e Agendador (`Kernel`)

### 3.1 Jobs em Segundo Plano (`app/Jobs/`)

Ambos os jobs utilizam a trait `romanzipp\QueueMonitor\Traits\IsMonitored`, gravando progresso (`0` a `100`), tempo e falhas na tabela `queue_monitor`.

| Job | Onde é Despachado | Timeout | Comportamento Detalhado |
|---|---|---|---|
| `ProcessGetSchoolClassesFromReplicado` | `SchoolClassController@import:238` (apenas se `env('IS_SUPERVISOR_CONFIG')` for verdadeiro) | `3600s` | Recebe o `SchoolTerm`. Define progresso `0%` → busca turmas no Replicado (`SchoolClass::getFromReplicadoBySchoolTerm`) → define `20%` → para cada turma, faz `firstOrCreate` por `(codtur, coddis)`, remove (`detach`) e recria (`attach`) os vínculos de instrutores (`Instructor::updateOrCreate`) e horários (`ClassSchedule::firstOrCreate`), avançando o progresso até `100%`. |
| `ProcessImportOldDB` | `OldDBController@import:50` | `9999s` | Recebe o conteúdo bruto do arquivo CSV (`$file`) e o `codpes` do administrador (`$codpescad`). Divide o arquivo por `\n` e aceita linhas com exatamente **18 colunas** separadas por `;`. Para cada linha válida, busca docente e aluno no Replicado, cria/reutiliza `SchoolTerm` (`Fechado`), `SchoolClass` (`getFromReplicadoOldDB`), `Requisition`, `Enrollment`, `Selection` (`Concluido`), `Frequency` (`registered = 1`), `SelfEvaluation` e `InstructorEvaluation`. Linhas inválidas ou não encontradas no Replicado são acumuladas e salvas via `queueData(["status"=>"failed","linhas_com_erros"=>"[...]"])`. |

> **Atenção sobre `retry_after` e unicidade:**
> - Em `config/queue.php:41`, a conexão `database` define `'retry_after' => 1000` (16m40s), valor **menor** que os timeouts dos jobs (`3600s` e `9999s`). Se um job demorar mais de 1000 segundos e houver mais de um worker (ou o worker reiniciar), o job pode ser entregue novamente antes de terminar.
> - Ambos os jobs importam `Illuminate\Contracts\Queue\ShouldBeUnique`, mas não implementam a interface na declaração da classe.

### 3.2 Classes de E-mail (`app/Mail/*`) — Enfileiradas vs. Síncronas

Todas as classes `Mailable` buscam o assunto (`subject`) e o corpo (`body`) de um registro `MailTemplate`, renderizam o conteúdo com `Blade::render(html_entity_decode(...))` e convertem o CSS de `public/css/mail.css` para estilos inline com `CssToInlineStyles`.

| Classe `Mailable` | Implementa `ShouldQueue`? | `afterCommit()`? | Variáveis Disponíveis no Template Blade | Observações de Execução |
|---|:---:|:---:|---|---|
| `NotifySelectStudent` | **Sim** | Sim | `$schoolclass`, `$student` | Enfileirado quando `QUEUE_CONNECTION=database`. |
| `NotifyInstructorAboutSelectAssistant` | **Sim** | Sim | `$schoolclass`, `$instructor`, `$plural` (`1` se `>1` monitor na turma) | Enfileirado quando `QUEUE_CONNECTION=database`. |
| `NotifyCertificateRequest` | **Sim** | Sim | `$student`, `$schoolclass`, `$schoolterm`, `$selection` | Compila o PDF do atestado via `LaraTeX` dentro do método `build()` e o anexa (`atestado_{codpes}.pdf`). |
| `NotifyInstructorAboutAttendanceRecord` | **Não** | Não | `$schoolclass`, `$instructor`, `$student`, `$month`, `$year`, `$period`, `$link` (URL assinada para `frequencies.show`) | **Síncrono** (roda dentro do processo HTTP ou do cron). Se a `Selection` não estiver `Ativo`, registra `Log::info` e retorna `null`. |
| `NotifyStudentAboutSelfEvaluation` | **Não** | Sim | `$schoolclass`, `$student`, `$instructor`, `$selection`, `$link` (URL assinada para `selfevaluations.create`) | **Síncrono** (não implementa `ShouldQueue`). |
| `NotifyInstructorAboutEvaluation` | **Não** | Sim | `$schoolclass`, `$student`, `$instructor`, `$selection`, `$link` (URL assinada para `instructorevaluations.create`) | **Síncrono** (não implementa `ShouldQueue`). |

### 3.3 Agendador (`app/Console/Kernel.php`)

Quando o comando `php artisan schedule:run` é executado (a cada minuto via Cron), o método `Kernel::schedule()` consulta o banco de dados e monta dinamicamente as tarefas:

1. **Disparo automático de e-mails (`Kernel.php:34-65`):**
   Seleciona todos os `MailTemplate` com `active = true` e `sending_frequency != "Manual"`:
   - `"Única"`: executa `$this->sendEmail($email)` quando `date("d/m/Y") == $email->sending_date` e `date("H:i") == $email->sending_hour`.
   - `"Mensal"`: agenda via `->monthlyOn($email->sending_date, $email->sending_hour)`.
   - `"Inicio do período de avaliação"`: para cada `SchoolTerm` aplicável, calcula `start_date_evaluations + $email->sending_date` dias e executa quando a data e `sending_hour` coincidirem com o minuto atual.
   - `"Final do período de avaliação"`: para cada `SchoolTerm` aplicável, calcula `end_date_evaluations - $email->sending_date` dias e executa quando a data e `sending_hour` coincidirem com o minuto atual.
2. **Fechamento automático das seleções do semestre (`Kernel.php:67-83`):**
   Para cada `SchoolTerm` com `finished_at >= now()`, agenda uma closure para `date("d/m/Y") == $st->finished_at` e `date("H:i") == "23:59"` que busca todas as `Selection` do semestre com `sitatl = "Ativo"` e altera para `"Concluido"`.

---

## 4. Integrações Externas

### 4.1 Replicado USP (`uspdev/replicado` — Sybase)

O acesso ao banco Sybase do Replicado não utiliza uma camada de repositório separada: as queries SQL são executadas via `Uspdev\Replicado\DB::fetchAll($query, $param)` e `Uspdev\Replicado\Pessoa` dentro dos próprios Models e Controllers.

- **Configuração de Log (`AppServiceProvider::register:24-38`):** para evitar erro de permissão em `/tmp/replicado.log` quando web e worker rodam com usuários distintos, o provider força `REPLICADO_PATHLOG` para um caminho absoluto gravável (por padrão `storage_path('logs/replicado.log')`).

#### Mapa de Consultas SQL ao Replicado por Model

| Model / Método | Tabelas Sybase Consultadas | Escrita Colateral no MySQL Local? | Finalidade |
|---|---|---|---|
| `Student::getFromReplicadoByCodpes` (`:115-147`) | `PESSOA`, `EMAILPESSOA` (prioriza `stamtr = 'S'`) | Não | Obter `codpes`, `nompes` (`nompesttd`) e `codema` do aluno. |
| `Student::getFromReplicadoByNompes` (`:149-170`) | `PESSOA`, `EMAILPESSOA` + filtra via `User::getVinculosFromReplicadoByCodpes` | Não | Busca textual por nome (`LIKE %nompes%`) retornando apenas pessoas com vínculo ativo de `Aluno`. |
| `Student::getTelefonesFromReplicado` (`:172-187`) | `TELEFPESSOA` (`residencial` ou `celular`) | Não | Exibir telefones na listagem `/enrollments/showAll`. |
| `Student::getSexo` / `Instructor::getSexo` | `PESSOA` (`sexpes`) | Não | Flexão de gênero em atestados, pronomes (`Prof. Dr.` / `Profa. Dra.`) e mensagens. |
| `Student::getVinculoFromReplicadoAtSchoolTerm` (`:208-231`) | `VINCULOPESSOAUSP` (vigente em `started_at`) | Não | Determinar se o aluno era de `Graduação` (`ALUNOGR`) ou `PósGraduação` (`ALUNOPOS`) no início do semestre. |
| `Course::getCourseFromReplicado` (`:33-90`) | `PROGRAMAGR`, `HABILPROGGR`, `CURSOGR`, `COLEGIADO`, `UNIDADE` (graduação) ou `AGPROGRAMA`, `AREA`, `NOMECURSO`, `CURSO`, `COLEGIADO`, `UNIDADE` (pós) | Não (quem grava é `SelectionController@store`) | Obter `nomcur`, `nomund` e `sglund` do curso do monitor no semestre. |
| `Instructor::getFromReplicadoByCodpes` (`:147-191`) | `PESSOA`, `VINCULOPESSOAUSP` (`tipfnc = 'Docente'`), `EMAILPESSOA` | **Sim:** chama `Department::updateOrCreate` para o `codset` do docente | Obter dados do docente e garantir a existência do seu departamento localmente. |
| `Instructor::getFromReplicadoBySchoolClass` (`:123-145`) | `OCUPTURMA`, `MINISTRANTE` | **Sim** (via `getFromReplicadoByCodpes`) | Listar os docentes ministrantes de uma turma. |
| `Department::getFromReplicadoByInstitute` / `ByNomabvset` / `ByCodset` (`:31-74`) | `SETOR`, `UNIDADE` (`tipset = 'Departamento de Ensino'`) | Não | Obter `codset`, `nomabvset`, `nomset`, `sglund` e `nomund`. |
| `ClassSchedule::getFromReplicadoBySchoolClass` (`:25-38`) | `OCUPTURMA`, `PERIODOHORARIO` | Não | Obter horários (`diasmnocp`, `horent`, `horsai`) de uma turma. |
| `SchoolClass::getDisciplinesFromReplicadoByInstitute` (`:170-183`) | `UNIDADE`, `SETOR`, `PREFIXODISCIP`, `DISCIPGRCODIGO` | Não | Listar códigos de disciplinas (`coddis`) oferecidos pelos departamentos da `UNIDADE`. |
| `SchoolClass::getFromReplicadoBySchoolTerm` (`:275-324`) | `TURMAGR`, `DISCIPLINAGR`, `DISCIPGRCODIGO` (para cada `coddis` da unidade com `codtur LIKE {year}{1\|2}%`) | **Sim:** chama `Department::updateOrCreate` para cada turma | Importar todas as turmas, horários e instrutores do semestre. |
| `SchoolClass::getFromReplicadoOldDB` (`:185-273`) | `TURMAGR`, `DISCIPLINAGR`, `DISCIPGRCODIGO` | **Sim:** chama `Department::updateOrCreate` | Localizar turma histórica (ou sintetizar código `{year}{1\|2}70+` caso o docente não conste no Júpiter naquele semestre) durante importação do banco antigo. |
| `SchoolClass::calcEstimadedEnrollment` (`:327-343`) | `TURMAGR` (`numins + numinscpl + numinsopt + numinsecr + numinsoptlre`) | Não | Exibir o total estimado de matriculados na turma na tela de seleção (`/selections`). |
| `SchoolClass::getDisciplinesFromReplicadoBySchoolTermAndInstructor` (`:156-168`) | `MINISTRANTE` | Não | Verificar na tela de atestados (`/certificates`) se o docente solicitante realmente consta como ministrante da disciplina no Júpiter. |
| `User::getVinculosFromReplicadoByCodpes` (`:90-115`) | `VINCULOPESSOAUSP` | Não | Sincronizar papéis `Aluno` e `Docente` a cada `User->save()`. |

### 4.2 SenhaÚnica USP (`uspdev/senhaunica-socialite`)

- Configurada em `config/senhaunica.php`.
- Registra automaticamente as rotas de OAuth (`/login`, `/callback`, `/logout`, `/loginas`) e o gerenciamento interno do pacote em `/usuarios` (`'userRoutes' => 'usuarios'`).
- A tela customizada do sistema em `GET /users/loginas` (`resources/views/users/loginas.blade.php`) submete um formulário `POST` para a rota nomeada `SenhaunicaLoginAs` do pacote, cujo controle de acesso no pacote utiliza o gate `admin` (alimentado pela variável `SENHAUNICA_ADMINS`).

### 4.3 Pipeline de Relatórios e Certificados (Python + `ismaelw/laratex`)

1. **Geração de Gráficos (`app/Scripts/Python/create_graphs.py`):**
   - Invocado sincronamente por `ReportController@make:31-32` e `ReportController@external:78-79` via `Symfony\Component\Process\Process`:
     ```php
     $p = new Process([env("PYTHON_CMD", "/usr/bin/python3"), base_path()."/app/Scripts/Python/create_graphs.py", $semestreId]);
     $p->run();
     ```
   - O script carrega o `.env` com `load_dotenv()`, abre conexão direta com o MySQL (`mysql+pymysql://{DB_USERNAME}:{DB_PASSWORD}@{DB_HOST}:{DB_PORT}/{DB_DATABASE}`) e gera dois arquivos em `{BASE_PATH}/storage/app/graphs/`:
     - `monitorias_por_departamento.jpg`: gráfico de barras empilhadas de seleções (`sitatl != 'Desligado'`) por departamento (`MAC`, `MAT`, `MAE`, `MAP`) ao longo dos semestres.
     - `monitorias_pie_{year}{period[0]}.jpg`: gráfico de pizza do perfil de cursos dos monitores no semestre (Graduação vs. Pós-Graduação, no IME vs. fora do IME, a partir da tabela `courses`).
2. **Compilação LaTeX (`ismaelw/laratex`):**
   - Configurado em `config/laratex.php` (`'binPath' => '/usr/bin/pdflatex'`, `'tempPath' => 'app/'`).
   - **Relatórios:** renderiza `resources/views/reports/latex.blade.php` (relatório interno completo, incluindo nomes e e-mails dos monitores) ou `resources/views/reports/latex-external.blade.php` (relatório externo sem nomes individuais). Os templates verificam `\Storage::disk("local")->has("graphs/...")` antes de incluir cada figura `\includegraphics`.
   - **Atestados:** renderiza `resources/views/certificates/completed.blade.php` (texto no passado, para `sitatl == "Concluido"`) ou `resources/views/certificates/ongoing.blade.php` (texto no presente, para `sitatl == "Ativo"`), utilizando os cabeçalhos em `storage/app/images/logo_ime_completo.png`, `logo_usp.jpg` e `footer.png`.

---

## 5. Contratos JSON e Endpoints Internos/Externos

### 5.1 Relatório Externo (`GET /reports/external`)
Endpoint voltado a consumo externo sem sessão web (`app/Http/Controllers/ReportController.php:39-88`).

- **Parâmetros de Query String obrigatórios:**
  - `token`: validado por comparação simples (`env("EXTERNAL_REPORT_TOKEN") != $request->get("token")`).
  - `ano`: ano do período letivo (ex.: `2025`).
  - `periodo`: prefixo do período (ex.: `1` ou `2`, consultado via `where("period", "like", $request->get("periodo")."%")`).
- **Formato de Resposta (sempre HTTP 200):**
  - Em caso de erro (token ausente/incorreto, parâmetro faltando ou semestre não encontrado):
    ```json
    {
      "status": false,
      "message": "Mensagem descrevendo o motivo."
    }
    ```
  - Em caso de **sucesso** (`ReportController.php:81-87`):
    ```json
    {
      "status": false,
      "message": "Relatório gerado com sucesso.",
      "report": "<conteúdo do PDF codificado em base64>"
    }
    ```
    > **Peculiaridade de contrato:** no código atual, a chave `"status"` retorna `false` também no sucesso. O consumidor deve verificar a presença da chave `"report"` ou `message == "Relatório gerado com sucesso."`.

### 5.2 Endpoints JSON para Modais e Polling AJAX

| Endpoint | Onde é Consumido | Comportamento no Controller |
|---|---|---|
| `GET /instructors?codpes={codpes}` (com `Accept: application/json`) | Modal de adicionar professor (`public/js/app.js:76`) | `InstructorController@index:25-39`: consulta `Pessoa::obterNome($codpes)` e `Pessoa::vinculos($codpes)` no Replicado. Se possuir vínculo contendo `"Docente"`, retorna o nome em JSON; caso contrário, retorna `""`. |
| `GET /students?codpes={codpes}` ou `?nompes={trecho}` (com `Accept: application/json`) | Modais de indicar aluno e eleger não inscrito (`public/js/app.js:146,164,203,221`) | `StudentController@index:23-41`: retorna objeto `{codpes, nompes, codema}` (busca por `codpes`), array de objetos (busca por `nompes` filtrada por vínculo `Aluno`) ou `""`. |
| `GET /monitor/getimportschoolclassesjob` | Barra de progresso em `schoolclasses/index.blade.php:151` | `MonitorController@getImportSchoolClassesJob:10-17`: retorna o registro `romanzipp\QueueMonitor\Models\Monitor` com maior `id` e maior `progress` para `ProcessGetSchoolClassesFromReplicado`. |
| `GET /monitor/getImportOldDBJob` | Barra de progresso em `olddb/index.blade.php:108` | `MonitorController@getImportOldDBJob:19-26`: retorna o registro `Monitor` mais recente para `ProcessImportOldDB`. |
| `GET /api/user` | API Sanctum (`routes/api.php:17`) | Retorna `$request->user()` quando autenticado via `auth:sanctum`. |

---

## 6. Arquitetura da Suíte de Testes (`ScenarioTestCase` e `ReplicadoStubs`)

A suíte de testes automatizados (`tests/Feature/Scenario/*Test.php`, 21 arquivos) valida os fluxos da aplicação sem depender de conexão externa com o Sybase/Replicado ou com o servidor LaTeX.

1. **Classe Base `tests/Feature/Scenario/ScenarioTestCase.php`:**
   - Usa `RefreshDatabase`.
   - Em `setUp()`: ativa `Storage::fake('local')`, executa `RolesAndPermissionsSeeder`, cria a permissão `admin` (usada pelo `Gate::before` do pacote `uspdev/senhaunica-socialite`), semeia as 3 `Activity` e bolsas padrão (`PEEG`, `PAE`) e instala os dublês do Replicado via `ReplicadoStubs::install()`.
   - Fornece helpers para instanciar rapidamente o grafo de entidades (`seedEnvironment()`, `createOpenTerm()`, `createSchoolClass()`, `createRequisition()`, `createEnrollment()`, `createSelection()`, `createFrequency()`, além de criadores de usuários por papel: `admin()`, `secretaria()`, `docente()`, `aluno()`, `membroComissao()`, `presidente()`).
2. **Dublê do Replicado (`tests/TestHelpers/ReplicadoStubs.php`):**
   - Cria mocks de sobrecarga do Mockery (`Mockery::mock('overload:Uspdev\Replicado\DB')` e `Mockery::mock('overload:Uspdev\Replicado\Pessoa')`).
   - O método `ReplicadoStubs::defaultRoute()` inspeciona a string SQL recebida por `DB::fetchAll`/`DB::fetch` (ex.: `TURMAGR`, `MINISTRANTE`, `PERIODOHORARIO`, `PROGRAMAGR`, `VINCULOPESSOAUSP`, `TELEFPESSOA`, `SETOR`) e devolve arrays compatíveis com o formato esperado pelos Models.
   - Testes específicos podem empilhar respostas customizadas com `ReplicadoStubs::rule($substringSql, $resultado)` ou `ReplicadoStubs::registerPessoa($metodo, $resultado)`.
3. **Mock de LaTeX (`CertificateScenarioTest.php:177-182`):**
   - Nos testes de emissão de certificado, `Ismaelw\LaraTeX\LaraTeX` também é interceptado via `Mockery::mock('overload:Ismaelw\LaraTeX\LaraTeX')` para retornar uma resposta HTTP simulada sem invocar `/usr/bin/pdflatex`.

---

## 7. Limitações Conhecidas de Arquitetura e Integrações

| Componente | Comportamento Atual no Código | Evidência | Impacto e Cuidado Recomendado |
|---|---|---|---|
| **Acoplamento direto ao Replicado em views e loops** | Views como `enrollments/showAll.blade.php:121` (`getTelefonesFromReplicado`), `schoolclasses/index.blade.php:99` (`getPronounTreatment` → `getSexo`), `selections/index.blade.php:47` (`calcEstimadedEnrollment`) e `certificates/index.blade.php:61` (`getDisciplinesFromReplicado...`) executam queries ao Replicado para cada linha renderizada (N+1 externo). | Models e Views citadas | Em semestres com muitas turmas ou inscritos, a latência da página cresce proporcionalmente ao número de linhas e depende da velocidade de resposta do Sybase. |
| **Falha silenciosa do script Python de gráficos** | `create_graphs.py` envolve toda a execução em `try/except`, apenas imprimindo o traceback no stdout sem retornar código de saída `!= 0`. `ReportController` não verifica `$p->isSuccessful()`. | `create_graphs.py:1,77-91`, `ReportController.php:31-36` | Se faltar alguma biblioteca Python ou `BASE_PATH`/`DB_*` estiver incorreto, o PDF do relatório é gerado normalmente, porém **sem os gráficos**. |
| **Token de `/reports/external` não definido** | Se `EXTERNAL_REPORT_TOKEN` não estiver definido no `.env`, `env("EXTERNAL_REPORT_TOKEN")` retorna `null`. Em PHP, uma requisição enviada com `?token=` (string vazia) avalia `null != ""` como `false`, passando pela validação. | `ReportController.php:41-47` | Sempre definir um valor não vazio e forte para `EXTERNAL_REPORT_TOKEN` no `.env` de produção. |
| **Teste de modelo de e-mail para `NotifyInstructorAboutEvaluation`** | Em `MailTemplateController@test:255-264`, o ramo `elseif($mailtemplate->mail_class == "NotifyInstructorAboutEvaluation")` instancia `new NotifyStudentAboutSelfEvaluation(...)` em vez de `NotifyInstructorAboutEvaluation`. | `MailTemplateController.php:255-264` | Ao usar o botão "Testar Modelo" para o e-mail de avaliação do docente, a classe enviada no teste é a de autoavaliação do aluno (no disparo real em `EmailController@triggerInstructorEvaluations`, a classe correta é utilizada). |
| **Mutações de estado via rotas HTTP `GET`** | As rotas `GET frequencies/{frequency}` (`frequencies.update`) e `GET /mailtemplates/activate\|deactivate/{mailtemplate}` alteram estado no banco via requisição `GET`. | `routes/web.php:85,101-102` | Evitar pré-carregamento (prefetch) de links ou múltiplos cliques seguidos nos botões de frequência e ativação de templates. |