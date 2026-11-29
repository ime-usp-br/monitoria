# Plano Mestre de Implementação — Sistema de Monitoria (IME/USP)

**Versão:** 1.0  
**Data:** 29/11/2026  
**Fonte única da verdade:** `docs/CONSOLIDADO_DECISOES.md` (`DEC-01` a `DEC-25`, incluindo `DEC-07B` e `DEC-12B`; `TEC-01` a `TEC-14`).  
**Natureza deste documento:** plano de execução em commits atômicos. Nenhum código de produção foi alterado nesta etapa.

> **Regra de ouro:** em qualquer divergência entre este plano, `TECHNICAL_DOCUMENTATION.md`, `SCENARIO_TESTS_DOCUMENTATION.md`, `E2E_TESTS_DOCUMENTATION.md`, `.kilo/plans/*` ou comentários do código, prevalece integralmente o `docs/CONSOLIDADO_DECISOES.md`.  
> **Nota sobre `DEC-06`:** decisão formalmente **descartada** (artefatos restritos à máquina local, nunca versionados). Não gera commit funcional; a higiene correlata é absorvida por `TEC-01` no `P0-C01`.

---

## 1. Sumário executivo da sequência

| Faixa | Commits | Objetivo |
|---|---|---|
| **P0** | `P0-C01` a `P0-C16` | Bloqueantes: configuração segura, remoção da importação legada, Enums, auditoria, integridade sem cascata, períodos com 3 estados, ordem autorizar→validar→transação→escrever, ciclo de 5 estados da seleção, frequência idempotente, atestado, scheduler e backup completo. |
| **P1** | `P1-C01` a `P1-C11` | Permissões, autonomia da Secretaria, Replicado central, e-mails com outbox, links assinados, relatórios, privacidade, performance, observabilidade, UI/idioma/acessibilidade e qualidade/CI. |
| **P2** | `P2-C01` a `P2-C03` | Faxina de código morto, edital `GET`, tema institucional, isolamento E2E, resíduos `password_resets`/`AWS_*`/`PUSHER_*`/`MEMCACHED_*` e sincronização final documentação↔código. |

Total: **30 commits atômicos**. Cada commit é funcional e testado isoladamente; nenhum commit intermediário deixa o sistema quebrado.

### 1.1 Ordem crítica de dependências

```text
P0-C01 (config)
  └─ P0-C02 (remove importação legada)
P0-C03 (Enums)
  ├─ P0-C04 (auditoria)
  ├─ P0-C05 (schema sem cascata / FKs)
  │    └─ P0-C06 (bloqueios de exclusão)
  └─ P0-C07 (3 estados do período)
       └─ P0-C08 (fim do dia + escopo por período)
            └─ P0-C09 (ordem/transações)
                 └─ P0-C10 (paridade create→store)
                      └─ P0-C11 (confirmação da seleção)
                           └─ P0-C12 (unicidade/preterir/desligar)
                                └─ P0-C13 (frequência)
                                     └─ P0-C14 (atestado)
P0-C15 (scheduler) depende de P0-C07/C08 e C13.
P0-C16 (backup) independente, mas deve entrar antes do primeiro deploy de schema.
```

---

## 2. Linha de base real inspecionada (diagnóstico consolidado)

Esta seção resume achados que serão citados nos commits. Ela foi produzida lendo o repositório, não apenas a documentação.

### 2.1 Configuração, e-mail e importação legada

- `app/Providers/AppServiceProvider.php:69` executa `Mail::alwaysTo(env('MAIL_DEV_TEST'))` em `local/development`, redirecionando **todo** e-mail para uma caixa possivelmente externa.
- `env()` fora de `config/*.php` aparece em `AppServiceProvider.php:28,69,72`, `SchoolClassController.php:86,241`, `Models/SchoolClass.php:277`, `Models/User.php:60`, `Providers/E2eServiceProvider.php:17,25`, `Support/E2e/FakeReplicadoDb.php:302`, `FreezeE2eClock.php:14`, `Console/Commands/CompareClassesCommand.php:94`, `SyncClassInstructorsCommand.php:85`, `E2eSeed.php:41,46`.
- A importação web legada existe em `routes/web.php:86,116-117`, `OldDBController`, `ProcessImportOldDB`, `ImportOldDBRequest`, `resources/views/olddb/index.blade.php`, `MonitorController@getImportOldDBJob`, além de `tests/Feature/Scenario/OldDBImportScenarioTest.php`, `e2e/tests/test_olddb.py` e entradas `CEN-OLDDB-*` em `e2e/coverage.yaml`.

### 2.2 Período letivo, calendário e singleton

- `SchoolTerm` usa `status` string livre `Aberto`/`Fechado` (`app/Models/SchoolTerm.php:206-209`; `SchoolTermController.php:62-73,124-137`; seeders e testes).
- `SchoolTermController@store` usa `SchoolTerm::updateOrCreate(['year','period'], ...)` (`SchoolTermController.php:73`), sobrescrevendo silenciosamente o semestre existente.
- `SchoolTerm::getOpenSchoolTerm()` (`SchoolTerm.php:206`) é usado como singleton em `SelectionController.php:34,101`, `FrequencyController.php:34`, `TutorController.php:26`, `CertificateController.php:37`, `EmailController.php:43,65,128,152`, `SelfEvaluationController.php:38`, `InstructorEvaluationController.php:38-40`, `SchoolClassController.php:44`, `EnrollmentController.php:284`, views `main.blade.php:16` e `parent.blade.php` indiretamente.
- `SchoolTerm::isInEvaluationPeriod()` (`SchoolTerm.php:182-186`) reconstrói data a partir de string `d/m/Y`, resultando em **00:00** do último dia; `end_date_evaluations` só é `endOfDay()` no mutator de escrita, mas a leitura perde a hora. O último dia fica bloqueado na prática.
- A migration original `2022_02_17_183342_create_school_terms_table.php` já tem `unique(year, period)`, mas não há unicidade por estado.
- Buscas de turma sem `school_term_id`: `SchoolClassController@store` (`:106-107`) e `@import` (`:246-247`) procuram apenas `codtur`+`coddis`; `Schedule` etc. dependem do termo apenas indiretamente.

### 2.3 Seleção e frequência

- `SelectionController@store` (`:72-131`) começa apagando frequências, autoavaliação, avaliação e a seleção anterior (`:82-87`), antes de validar autorização de departamento ou janela; cria em `Ativo` (`:93`) e chama `Frequency::createFromSelection()` (`:117,122`).
- Unicidade atual é só aplicacional e compara status `Aberto` (`:108-113`); não há unicidade no banco por aluno/semestre/turma.
- `SelectionController@destroy` (`:173-202`) só bloqueia presença registrada; não distingue **Preterir** (`Aguardando Confirmação`) de **Desligar** (`Ativo`), e apaga fisicamente.
- `selectUnenrolled` (`:246-301`) cria `Enrollment` e `Selection` em `Ativo`, mas **não** grava `selecionado_sem_inscricao=1` nem autor/motivo estruturado; a avaliação da regra fica apenas em `observacoes`.
- `Selection` não tem `confirm_sent_at`, `confirmed_at`, `declined_at`, nem estado `Aguardando Confirmação`/`Recusado` (`app/Models/Selection.php:21-31`; migration `2022_08_26_104549...`).
- `Frequency` (`app/Models/Frequency.php:1-52`) só tem `month`/`registered`, sem `school_term_id`/ano; `FrequencyController@update` (`:173-174`) inverte o booleano (`!$frequency->registered`) em vez de receber o estado desejado; não valida semestre `Em Andamento` nem monitoria `Ativo`; não audita retificação.
- `TutorController@revoke` (`:64-96`) exclui frequências com `month >= mês atual` (inclui o mês corrente) e grava `Desligado`; a regra nova exige apagar apenas meses futuros **não registrados**.

### 2.4 Integridade do banco e exclusões

- Quase todas as FKs usam `onDelete('cascade')`: `school_classes.school_term_id/department_id`, `instructors.department_id`, `requisitions.instructor_id/school_class_id`, `enrollments.student_id/school_class_id`, `school_records.student_id/schoolterm_id`, `selections.student_id/school_class_id/enrollment_id/requisition_id`, `frequencies.student_id/school_class_id`.
- `self_evaluations.selection_id`, `instructor_evaluations.selection_id` e `courses.student_id/schoolterm_id` **não têm FK** (`2022_10_18_104506...`, `2022_10_19_130031...`, `2022_10_27_083107...`), permitindo órfãos.
- `SchoolTermController@destroy`, `RequisitionController@destroy`, `StudentController@destroy`, `InstructorController@destroy` são stubs vazios (`//`), e `SchoolClassController@destroy` (`:220-230`) executa `detach` e `delete` físico sem verificar histórico.
- `users.codpes` não é único; `students` e `instructors` têm `unique(codpes, nompes)` (permite duplicar a pessoa quando o nome muda).

### 2.5 Autorização, permissões e endpoints

- `RolesAndPermissionsSeeder` cria o papel morto `Monitor` (`:113`) e **não** concede `Selecionar monitor`/`Preterir monitor` ao `Presidente de Comissão`; `SelectionController@index` (`:41`) lista para Presidente, mas `Gate::allows('Selecionar monitor')` bloqueia a escrita.
- `MonitorController` (`:10-26`) não tem Gate nem DTO mínimo; `/monitor/getimportschoolclassesjob` e `/monitor/getImportOldDBJob` expõem o model `Monitor` cru.
- `InstructorController@index` (`:34-55`) retorna JSON de docente **antes** do `Gate::allows('visualizar docente')`.
- `SchoolClassController@electedTutors` (`:294-306`) só exige `registrar frequencia`, sem verificar vínculo do docente com a turma.
- `SchoolClassController@update` (`:185-212`) permite ao Docente dono `detach()` de todos os instrutores e reanexar qualquer lista; `@store` (`:99-146`) não valida departamento do criador.
- `EmailController` e `TestMailTemplateRequest` validam apenas `numeric` para ids e `required` para e-mail (sem `exists`/`email`).
- `User::booted()` (`:51-69`) atribui `Administrador` quando o codpes está em `LOG_AS_ADMINISTRATOR`, mas **nunca revoga** ao remover.
- `EnrollmentController@update` (`:181-226`) permite ao aluno alterar `voluntario` mesmo depois de selecionado; somente `TutorController` restringe a Secretaria/Admin.
- `FrequencyController@index` (`:26-32`) exige papel `Docente` e não libera a Secretaria.

### 2.6 Replicado, e-mails e links

- Consultas SQL ao Replicado estão espalhadas em `Student` (`:115-231`), `Instructor` (`:93-191`), `SchoolClass` (`:156-344`), `Department` (`:25-72`), `User` (`:91-116`), `Course` (`:33-91`), sem serviço único, timeout, cache ou DTO de erro.
- `User::syncVinculoRoles()` (`:71-89`) remove `Aluno`/`Docente` quando `getVinculosFromReplicadoByCodpes()` retorna vazio, inclusive em queda do Replicado.
- Não há uso de nome social: `Student::getFromReplicadoByCodpes()` (`:115-147`) e `Instructor::getFromReplicadoByCodpes()` (`:147-191`) leem apenas `nompes`.
- `NotifyInstructorAboutAttendanceRecord`, `NotifyInstructorAboutEvaluation` e `NotifyStudentAboutSelfEvaluation` **não** implementam `ShouldQueue`; os demais implementam.
- Disparos usam apenas `$schoolclass->requisition->instructor` (`EmailController.php:194-201,227,279`; `ScheduledTasks.php:101,111,139`), não todos os docentes da turma.
- Não existe tabela/histórico de envios; `MailTemplateController@test` usa `NotifyStudentAboutSelfEvaluation` no ramo de avaliação do docente (`:263-264`).
- `MailTemplateContext` lê `$student->sexpes` (`:97`) e `$selection->voluntario` (`:119`), atributos inexistentes nesses modelos.
- Links de frequência/avaliação usam `URL::signedRoute` (`FrequencyController`, `ScheduledTasks`, `EmailController`), mas os `store()` públicos de autoavaliação/avaliação **não revalidam assinatura/janela**; não há invalidação pós-envio único nem `throttle` nas rotas públicas.
- `SchoolTerm@download` é `POST` com `path` (`routes/web.php:40`), sem link `GET` estável por semestre.

### 2.7 Relatórios, privacidade e UI

- `reports/latex.blade.php` e `latex-external.blade.php` executam dezenas de queries Eloquent (`whereHas`, `withCount`, `Student::whereHas`) dentro do template LaTeX, sem serviço/cache.
- `create_graphs.py` grava em `storage/app/graphs/` com nomes compartilhados (`monitorias_por_departamento.jpg`) e não trata `courses` vazio.
- `ReportController@external` aceita token na URL (`$request->input('token')`) e usa `period LIKE 'X%'`, contrariando `DEC-15`.
- `enrollments/showAll.blade.php:121` exibe telefones (`getTelefonesFromReplicado`); `certificates/index.blade.php:62`, `selections/enrollments.blade.php:122`, `TutorController.php:112,133`, `certificates/*.blade.php:47` usam `getSexo()`; e-mails aparecem no relatório interno (`latex.blade.php:256,302,349,396`).
- `storage/app/images/ZaraSignature.png` existe e não é usado; nome/cargo da coordenação está fixo em `certificates/completed.blade.php:63-64` e `ongoing.blade.php:63-64`.
- `config/app.php:83,96,109` mantém `locale='en'`, `fallback_locale='en'`, `faker_locale='en_US'`; só existem arquivos `resources/lang/en/*`.
- `resources/views/parent.blade.php` repete `id="menulateral"` (`:12` e `:102`); vários `<label for>` não correspondem ao `id` real (ex.: `users/partials/form.blade.php` usa `for="nome"` com `id="name"`; `schoolterms/partials/form.blade.php` usa `for="end_date_student_registration"` com `id="end_date_enrollments"`); botões só com ícone não têm nome acessível; não há `<main>`/`<nav>` semânticos.
- `max:65536` em `StoreInstructorEvaluationRequest` e `max:512` em `UpdateInstructorEvaluationRequest` divergem; `comments` de autoavaliação não tem limite explícito.

### 2.8 Performance, observabilidade e testes

- Não há paginação no servidor nas listagens (`SelectionController@enrollments`, `TutorController@index`, `EnrollmentController@showAll`, `CertificateController@index`, `UserController@index`); `SelectionController@enrollments` (`:214-241`) faz queries dentro de `sort()`.
- `ProcessGetSchoolClassesFromReplicado` (`:60-69`) faz `detach()` de instrutores (não aditivo), divide por `count($turmas)` sem proteção (`:76`) e não implementa `ShouldBeUnique`.
- `docker-compose.yml` não tem serviço `scheduler`; `docker/entrypoint.sh` só aceita `web|worker`; worker usa `--timeout=120` enquanto jobs declaram `timeout=3600/9999`.
- `config/logging.php` usa `single` e `sentry` sem rotação; não há `correlation_id`; Sentry tem `send_default_pii=false`, mas breadcrumbs SQL habilitados (`config/sentry.php`).
- `database/factories/*` (exceto `UserFactory`) retornam `[]`; `KernelScenarioTest::runCloseTermCallback()` replica a lógica em vez de chamar `ScheduledTasks::closeFinishedTerms()`; `TutorScenarioTest` usa `date('m')` sem congelar relógio e falha em dezembro.
- `FictitiousMonitorSeeder` não tem guarda de ambiente; `Selection`/`SelfEvaluation`/`InstructorEvaluation` usam `\Znck\Eloquent\Traits\BelongsToThrough` em vez do namespace direto; não há Larastan/PHPStan no `composer.json` nem no CI.

---

## 3. Convenções de execução

### 3.1 Status e nomenclatura canônicos

| Domínio | Valores oficiais | Compatibilidade temporária |
|---|---|---|
| Período letivo | `Em Preparação`, `Em Andamento`, `Encerrado` | Migração de dados: `Aberto`→`Em Andamento`; `Fechado`→`Encerrado`. `Em Preparação` é novo. |
| Monitoria (`selections.sitatl`) | `Aguardando Confirmação`, `Recusado`, `Ativo`, `Concluído`, `Desligado` | Migração de dados: `Concluido`→`Concluído`; `Ativo`/`Desligado` preservados. `Selecionado` é aceito como sinônimo de exibição, mas o valor persistido canônico é `Aguardando Confirmação`. |
| Frequência de e-mail | `Única`, `Mensal`, `Inicio do período de avaliação`, `Final do período de avaliação`, `Manual` | Enums/constantes centralizados no `P0-C03`; textos legados não são reescritos. |

> Toda query nova deve usar `SelectionStatus`/`SchoolTermStatus`; é proibido novo literal `"Ativo"`, `"Desligado"`, `"Aberto"` ou `"Concluido"` fora de migrations de dados e testes de compatibilidade.

### 3.2 Comandos de validação usados no plano

- PHPUnit focado: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/...`
- PHPUnit completo: `make test`
- E2E focado: `bash scripts/run_e2e.sh tests/test_arquivo.py`
- E2E completo + matriz: `bash scripts/run_e2e.sh && bash scripts/validate_e2e_coverage.sh`
- Contrato de deploy: `docker compose --env-file .env.example -f docker-compose.yml config -q && bash scripts/check-deploy-contract.sh`
- Análise estática (após `P1-C11`): `vendor/bin/phpstan analyse --memory-limit=1G`

> Os testes PHPUnit rodam com `QUEUE_CONNECTION=sync` por padrão; commits que exigem fila/agendador reais devem declarar teste específico com `Queue::fake()`/`Bus::fake()` ou um teste de integração que use o worker da stack de teste, conforme indicado em cada commit.

### 3.3 Regras de migrations

1. Migrations de dados (`UPDATE`) vêm separadas de migrations de schema quando houver risco de lock.
2. Antes de adicionar FK/unique, verificar duplicatas com query de diagnóstico versionada em `database/diagnostics/` e falhar com mensagem clara.
3. Em MariaDB 10.5, índices únicos parciais não existem: usar coluna gerada `NULL` para “slot”/“vigente” (múltiplos `NULL` são permitidos).
4. Nunca usar `Schema::dropColumn` em colunas legadas funcionais (`schoolterm_id`, `/schoolRecords`) — `DEC-25`.
5. Toda migration deve ter `down()` reversível ou comentário explícito de irreversibilidade, como já ocorre em `2026_11_23_000000_revoke_mail_template_edit_from_secretaria.php`.

### 3.4 Documentação acoplada ao commit (regra obrigatória)

Nenhum commit deste plano pode deixar a documentação para o `P2-C03`. Cada um dos 30 commits (`P0-C01` a `P2-C03`) contém o subitem **`Documentação a atualizar neste commit:`**, que lista os arquivos e seções (`README.md`, `docs/TECHNICAL_DOCUMENTATION.md`, `docs/SCENARIO_TESTS_DOCUMENTATION.md`, `docs/E2E_TESTS_DOCUMENTATION.md`, `docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md`, `docs/SEGREDOS_ROTACAO.md`, `docs/PLANO_SEGURANCA_E_UPGRADE.md` e `e2e/coverage.yaml`) alterados **no mesmo commit do código**:

1. A nota de alvo de Fase 2 (linha iniciada por `> **[Alvo` e contendo `Fase 2 — DEC-XX / TEC-XX]:**`) correspondente é convertida em descrição do comportamento implementado no mesmo commit que o implementa, e o marcador é removido do arquivo.
2. `e2e/coverage.yaml` e os totais de `docs/E2E_TESTS_DOCUMENTATION.md` são atualizados sempre que o commit cria, altera ou remove cenário/rota/tela coberta; quando o commit não afeta E2E, o subitem declara isso explicitamente.
3. `docs/SCENARIO_TESTS_DOCUMENTATION.md` reflete o comportamento e o nome do teste alterado no mesmo commit, sem esperar a consolidação final.
4. O `P2-C03` é apenas **verificação final** (varredura de resíduos e `DocsConsistencyTest`), não uma rodada de atualização documental acumulada.
5. A ausência do subitem ou de qualquer arquivo listado reprova o commit no gate de aceite (§8.2).
6. Este próprio plano descreve o marcador por partes (`` `[Alvo` + espaço + `Fase 2` ``) para não conter o literal que o `DocsConsistencyTest` proíbe; não reintroduza a forma literal em nenhum `.md`.

---

# 4. PRIORIDADE P0 — Bloqueantes

## P0-C01 — Higiene de configuração, fim do desvio de e-mail e validação de config no boot

**Decisões atendidas:** `[TEC-01, TEC-07, TEC-09]` (`DEC-06` descartada; nenhuma ação de incidente).

**Diagnóstico no código atual:**
- `AppServiceProvider.php:69` redireciona todos os e-mails para `MAIL_DEV_TEST` quando `local/development`.
- `env()` fora de `config/` em 10 arquivos listados na seção 2.1, incluindo controllers, models e provider E2E.
- `.env.example:113` expõe `MAIL_DEV_TEST=`; `docker-compose.yml:73` repassa a variável.
- `AppServiceProvider.php:72` usa `env('FORCE_HTTPS')` fora de config; `bootstrap/app.php:16-22` lê `TRUSTED_PROXIES` diretamente.
- `config/certificate.php`, `config/services.php`, `config/laratex.php` já existem, mas faltam `config/replicado.php`, `config/e2e.php` e `config/deploy.php`.

**Mudanças técnicas:**
1. Criar `config/monitoria.php` (ou ampliar `config/services.php`) com: `unidade`, `is_supervisor`, `force_https`, `log_as_administrator`, `e2e.*`, `replicado.pathlog`, `certificate.*`, `report.python_cmd`, `backup.*`.
2. Substituir **todas** as chamadas `env()` de runtime por `config('...')` nos arquivos apontados; manter `env()` somente em `config/*.php`.
3. Remover `Mail::alwaysTo(env('MAIL_DEV_TEST'))`; apagar `MAIL_DEV_TEST` de `.env.example` e `docker-compose.yml`. Testes locais passam a usar Mailpit (`MAIL_HOST=mailpit`, `MAIL_PORT=1025`).
4. `bootstrap/app.php` passa a ler `config('monitoria.trusted_proxies')`; `AppServiceProvider` valida no `boot()` que `APP_ENV=production` exige `APP_DEBUG=false`, `APP_KEY` não vazio, `CERTIFICATE_SECRETARIA_EMAIL` presente para atestados e `EXTERNAL_REPORT_TOKEN` presente quando relatório externo habilitado.
5. Garantir permissões `0600` para `.env` e `0640` para `storage/logs/replicado.log` no entrypoint (já parcial em `docker/entrypoint.sh:96-97`).
6. Remover `MAIL_DEV_TEST` de `docker-compose.e2e.yml`/`test` (não usado).

**Testes do commit:**
- Atualizar `tests/Feature/Scenario/ScenarioTestCase.php:450-460` para `config()` e remover dependência de `MAIL_DEV_TEST`.
- Atualizar `tests/Feature/Security/TrustedProxyAndRateLimitTest.php` se o default de `config('monitoria.trusted_proxies')` mudar.
- Novo `tests/Feature/Security/ConfigurationHygieneTest.php`: (a) nenhum `env(` em `app/`, `routes/`, `resources/views/` (grep programático); (b) `Mail::alwaysTo` não existe; (c) boot em `production` com `APP_DEBUG=true` lança exceção; (d) `MAIL_DEV_TEST` ausente de `.env.example`.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/ConfigurationHygieneTest.php tests/Feature/Security/TrustedProxyAndRateLimitTest.php`

**Documentação a atualizar neste commit:**
- `README.md` — seção "Deploy (dev, homologação e produção)" e trechos de configuração/`.env`: remover `MAIL_DEV_TEST`, documentar Mailpit e as validações de boot.
- `docs/TECHNICAL_DOCUMENTATION.md` §5 e §10: converter a nota de higiene de configuração (`TEC-09`) em descrição do comportamento implementado (`config()` apenas, validação no `boot()`).
- `docs/deploy/README.md` §3.3 e §7: atualizar variáveis de ambiente, remover `MAIL_DEV_TEST` e registrar as falhas de boot em produção.
- `docs/SEGURANCA_DEPLOY.md` — "Variáveis mínimas de produção": documentar `APP_DEBUG=false`, `APP_KEY`, `CERTIFICATE_SECRETARIA_EMAIL` e `EXTERNAL_REPORT_TOKEN` obrigatórios.
- `docs/SEGREDOS_ROTACAO.md` — "Segredos que precisam ser avaliados": remover `MAIL_DEV_TEST` e reforçar `APP_KEY`.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: marcar o desvio global de e-mail como corrigido.
- `e2e/coverage.yaml`: sem novos cenários; confirmar que `MAIL_DEV_TEST` não consta das variáveis E2E.

**Definition of Done:** nenhuma chamada `env()` fora de `config/`; nenhum redirecionamento global de e-mail; configurações críticas falham cedo e com mensagem clara; suíte de segurança verde.

---

## P0-C02 — Remoção integral da importação legada web (CSV do banco antigo)

**Decisões atendidas:** `[DEC-09, TEC-08 parcial, TEC-14 parcial]`.

**Diagnóstico no código atual:**
- Rotas `GET /olddb` e `POST /olddb/import` em `routes/web.php:116-117`.
- `OldDBController` (53 linhas), `ProcessImportOldDB` (job monolítico), `ImportOldDBRequest`, `resources/views/olddb/index.blade.php`.
- `MonitorController@getImportOldDBJob` (`:19-26`) e rota `GET /monitor/getImportOldDBJob` (`routes/web.php:86`).
- Menu `parent.blade.php:85-89` condiciona “Importar DB Antigo” a Administrador.
- Testes: `tests/Feature/Scenario/OldDBImportScenarioTest.php` (6 métodos), `tests/Feature/Scenario/JobScenarioTest.php::test_cen_job_003/004`, `tests/Feature/Security/AuthRoutesTest.php` (`/olddb`), `e2e/tests/test_olddb.py`, `CEN-OLDDB-001..006` e `CEN-JOB-003/004` em `e2e/coverage.yaml`.
- `ProcessImportOldDB` usa `ProcessImportOldDB` no `JobScenarioTest`; a remoção deve ocorrer **antes** de qualquer migration que altere `selections.sitatl`, pois o job grava `Concluido` e frequências diretamente.

**Mudanças técnicas:**
1. Remover `OldDBController`, `ProcessImportOldDB`, `ImportOldDBRequest`, `resources/views/olddb/`, rotas `olddb.*` e `monitor.getImportOldDBJob`.
2. Remover `MonitorController@getImportOldDBJob`; manter apenas `getImportSchoolClassesJob` (que será protegido no `P1-C01`).
3. Remover o item de menu e qualquer referência no `README.md`/docs que descreva o fluxo como ativo; manter uma nota operacional de importação única por script CLI (`DEC-09`).
4. Criar `app/Console/Commands/ImportLegacyCsvCommand.php` **opcional** (fora do fluxo web) com assinatura `monitoria:import-legacy {file} --dry-run`, exigindo backup e ambiente não-produção; não implementar no controller nem expor rota.
5. Remover testes E2E/coverage e ajustar `AuthRoutesTest` (retirar `/olddb`).

**Testes do commit:**
- Excluir `OldDBImportScenarioTest.php` e `e2e/tests/test_olddb.py`; remover `CEN-OLDDB-*` e `CEN-JOB-003/004` de `e2e/coverage.yaml`; ajustar o `summary.total` de 244 para o novo total (documentar no próprio commit).
- Atualizar `JobScenarioTest.php`: manter `test_cen_job_001/002`; remover `003/004` ou substituir por teste do comando CLI (se criado).
- Atualizar `AuthRoutesTest.php` removendo `/olddb`.
- Novo `tests/Feature/Security/LegacyImportRemovedTest.php`: rotas `/olddb` e `/monitor/getImportOldDBJob` retornam 404; `class_exists(ProcessImportOldDB::class)` é falso.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/LegacyImportRemovedTest.php tests/Feature/Scenario/JobScenarioTest.php && bash scripts/validate_e2e_coverage.sh`

**Documentação a atualizar neste commit:**
- `README.md` — "Importação do banco antigo (CSV)": converter em nota de descontinuação (`DEC-09`) e documentar o comando CLI opcional.
- `docs/TECHNICAL_DOCUMENTATION.md` §6.17, §9.2 e §16.14: descrever a remoção de rota/controller/job e a importação apenas por CLI fora do fluxo web.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §18 e §19: substituir `CEN-OLDDB-*` e `CEN-JOB-003/004` por estado descontinuado/removido.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a rastreabilidade e o total de cenários.
- `e2e/coverage.yaml`: remover `CEN-OLDDB-001..006` e `CEN-JOB-003/004`; ajustar `summary.total` ao novo total.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: atualizar qualquer referência à importação legada.

**Definition of Done:** não existe tela, rota, controller, job, request, teste nem link de menu da importação CSV; a suíte e a matriz E2E continuam 100% rastreáveis.

---

## P0-C03 — Fundação de domínio: Enums oficiais de período, monitoria e frequência de envio

**Decisões atendidas:** `[DEC-03, DEC-07B, DEC-19]`.

**Diagnóstico no código atual:**
- Status de período e de monitoria são strings soltas em controllers, models, views, seeders e testes (seção 2.2/2.3).
- `ScheduledTasks::runScheduledEmails()` (`:35-66`) compara strings de frequência (`Única`, `Mensal`, `Inicio do período...`, `Final do período...`).
- `MailTemplateController` e `Store/UpdateMailTemplateRequest` não têm catálogo central de frequências/classes.
- `Requisition::getPriority()` (`:72-77`) usa array literal de prioridades.
- `.kilo/plans/...` já propõe constantes `SELECTED`, `ACTIVE`, `REFUSED`, `CONCLUDED`, `DISMISSED`, mas não há implementação.

**Mudanças técnicas:**
1. Criar `app/Enums/SchoolTermStatus.php` (`EmPreparacao`, `EmAndamento`, `Encerrado`) com `label()`, `values()`, `fromLegacy()`.
2. Criar `app/Enums/SelectionStatus.php` (`AguardandoConfirmacao`, `Recusado`, `Ativo`, `Concluido`, `Desligado`) com `label()`, `isVigente()`, `isFinal()`, `ACTIVE_STATUSES`.
3. Criar `app/Enums/MailSendingFrequency.php` (`Unica`, `Mensal`, `InicioAvaliacao`, `FinalAvaliacao`, `Manual`) com mapeamento para os textos legados.
4. Criar `app/Enums/RequisitionPriority.php` e, se útil, `app/Enums/SelectionOrigin.php` (`Inscricao`, `EleicaoNaoInscrito`, `ImportacaoLegada`).
5. Criar `app/Support/SelectionStatusMachine.php` com transições permitidas (`Aguardando→Ativo`, `Aguardando→Recusado`, `Aguardando→preterido` via delete, `Ativo→Desligado`, `Ativo→Concluído`) e métodos `canPreterir()`, `canDesligar()`, `canReeleger()`.
6. Criar migration de normalização **sem** alterar colunas: `UPDATE school_terms SET status='Em Andamento' WHERE status='Aberto'; UPDATE ...='Encerrado' WHERE status='Fechado'; UPDATE selections SET sitatl='Concluído' WHERE sitatl='Concluido';` com `down()` que reverte apenas os valores.
7. Adicionar casts/accessors nos models (`SchoolTerm::statusEnum`, `Selection::statusEnum`) sem quebrar atributos legados.
8. Substituir literais em **novos** códigos dos commits seguintes; não fazer refactor cosmético amplo neste commit.
9. Atualizar **simultaneamente** `tests/Feature/Scenario/ScenarioTestCase.php` (helpers `createOpenTerm`/`createClosedTerm`/`createSelection` e fixtures de status) com mapeamento limpo dos valores legados: `Aberto`→`Em Andamento`, `Fechado`→`Encerrado`, `Em Preparação` como estado novo e `Concluido`→`Concluído`; o mapeamento deve aceitar os dois vocabulários durante a transição para que nenhum teste intermediário entre `P0-C03` e `P0-C11` quebre.

**Testes do commit:**
- Novo `tests/Unit/EnumsTest.php`: valores, labels, `fromLegacy`, `isVigente`, transições proibidas.
- Novo `tests/Feature/Scenario/StatusMigrationTest.php`: `migrate` transforma `Aberto/Fechado/Concluido`; `down` reverte.
- Atualizar fixtures de `ScenarioTestCase` para usar Enums quando criarem termos/status, sem alterar ainda as expectativas de negócio.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Unit/EnumsTest.php tests/Feature/Scenario/StatusMigrationTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §3.1, §4.2, §4.14, §11.2 e §16.1/§16.5: converter as notas de alvo de Fase 2 (`DEC-03/DEC-07B`) em descrição dos Enums e do mapeamento legado.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §1.2 e §2: registrar os status canônicos e a atualização simultânea de `ScenarioTestCase`.
- `docs/TECHNICAL_DOCUMENTATION.md` §16: atualizar a fundação de testes para Enums.
- `e2e/coverage.yaml`: sem novos cenários; revisar descrições que usem `Aberto`/`Fechado`/`Concluido`.

**Definition of Done:** Enums são a única fonte de estados; a migration normaliza dados legados; nenhuma regra de negócio nova depende de string solta.

---

## P0-C04 — Trilha de auditoria imutável (`audit_logs`) e serviço de registro

**Decisões atendidas:** `[DEC-05, DEC-19]`.

**Diagnóstico no código atual:**
- Não existe tabela, model ou serviço de auditoria.
- Ações críticas hoje não deixam rastro: `SelectionController@store/destroy/selectUnenrolled`, `TutorController@revoke`, `FrequencyController@update`, `SchoolTermController@store/update`, `UserController@update`, exclusões de `SchoolClassController@destroy`, downloads de histórico/relatório.
- `Log` é usado apenas para falhas técnicas (`ReportController`, `CspReportController`, `NotifyInstructorAboutAttendanceRecord`), não para negócio.

**Mudanças técnicas:**
1. Migration `create_audit_logs_table`: `id`, `actor_id` nullable FK users (restrict), `actor_codpes` string, `action` string index, `entity_type` string, `entity_id` unsignedBigInteger nullable, `before` json nullable, `after` json nullable, `ip` string nullable, `user_agent` string nullable, `created_at` timestamp index; **sem `updated_at`**.
2. Model `AuditLog` com `$timestamps=false`, `created_at` manual, `$guarded=[]`; sobrescrever `save()`/`delete()` para lançar exceção após criação (imutabilidade aplicacional) e criar `AuditLog::record(...)`.
3. Criar `app/Services/AuditLogger.php` com métodos: `selectionCreated`, `selectionConfirmed`, `selectionRefused`, `selectionPreterided`, `selectionDismissed`, `frequencyChanged`, `schoolTermCreated/Updated`, `requisitionChanged`, `rolesChanged`, `emptyRecordDeleted`, `historyDownloaded`, `reportDownloaded`.
4. Registrar `before/after` apenas com campos relevantes (sem senha/token/PII desnecessária).
5. Criar policy/gate `visualizar auditoria` para Admin/Secretaria (não expor rota pública neste commit; a tela pode vir no `P1-C09`).
6. Adicionar testes de imutabilidade no model e de escrita transacional.

**Testes do commit:**
- Novo `tests/Feature/Scenario/AuditLogScenarioTest.php`: criação gera linha; `update`/`delete` lançam exceção; `before/after` corretos; `actor_codpes` correto; rollback de transação não deixa log órfão.
- Novo `tests/Unit/AuditLogTest.php`.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/AuditLogScenarioTest.php tests/Unit/AuditLogTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §4.23 e §5.1: converter a nota de alvo de Fase 2 (`DEC-05`) da trilha de auditoria em schema/serviço implementados.
- `docs/TECHNICAL_DOCUMENTATION.md` §15: registrar o Gate `visualizar auditoria` (Admin/Secretaria).
- `docs/SEGURANCA_DEPLOY.md` — "Monitoramento e resposta": documentar auditoria imutável e retenção.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: registrar a trilha de auditoria para ações críticas.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §23: mapear `AuditLogScenarioTest`/`AuditLogTest`.
- `e2e/coverage.yaml`: sem novos cenários de UI; declarar que a auditoria é verificada por PHPUnit.

**Definition of Done:** a tabela é somente leitura na aplicação; o serviço é a única porta de escrita; todos os fluxos seguintes usam `AuditLogger` dentro de transação.

---

## P0-C05 — Integridade referencial sem efeito dominó, FKs de avaliações/cursos

**Decisões atendidas:** `[DEC-05, TEC-02]`.

**Diagnóstico no código atual:**
- FKs `onDelete('cascade')` listadas na seção 2.4; `self_evaluations`, `instructor_evaluations` e `courses` sem FK.
- `courses` sem unique `(student_id, schoolterm_id)`, permitindo duplicatas; `SelectionController@store` usa `Course::updateOrCreate` (`:98`), mas concorrência pode duplicar.
- `self_evaluations`/`instructor_evaluations` sem unique `selection_id`, permitindo duas avaliações por monitoria.

**Mudanças técnicas:**
1. Migration `harden_referential_integrity`:
   - `school_classes.school_term_id/department_id`: drop cascade → `restrictOnDelete()`.
   - `instructors.department_id`: `restrict`.
   - `requisitions.instructor_id/school_class_id`: `restrict`.
   - `enrollments.student_id/school_class_id`: `restrict`.
   - `school_records.student_id/schoolterm_id`: `restrict`.
   - `selections.student_id/school_class_id/enrollment_id/requisition_id`: `restrict`.
   - `frequencies.student_id/school_class_id`: `restrict`.
   - Adicionar `self_evaluations.selection_id` FK `restrict` + unique.
   - Adicionar `instructor_evaluations.selection_id` FK `restrict` + unique.
   - Adicionar `courses.student_id/schoolterm_id` FK `restrict` + unique `(student_id, schoolterm_id)`.
   - `model_has_scholarships.scholarship_id` mantém cascade apenas do catálogo de bolsas (não é histórico acadêmico); documentar.
2. Antes das FKs, rodar diagnóstico de órfãos e falhar com relatório em `database/diagnostics/orphans.sql` se houver registros.
3. `down()` recria os cascades originais (documentando que é apenas rollback de desenvolvimento).
4. Adicionar `Selection::booted()` para impedir criação de seleção sem `school_term_id` depois do `P0-C11`; neste commit apenas preparar `Course`/avaliações.

**Testes do commit:**
- Novo `tests/Feature/Scenario/ReferentialIntegrityTest.php`: exclusão de `school_term`/`school_class`/`student` com histórico lança `QueryException`; avaliação duplicada falha; curso duplicado falha; `down` recria cascades (teste de migration em banco limpo).
- Atualizar `ScenarioTestCase` se algum `tearDown` dependia de cascade.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/ReferentialIntegrityTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §4.4–§4.21: converter as notas de alvo de Fase 2 (`DEC-05`) em FKs `restrict` e unique de avaliações/cursos.
- `docs/TECHNICAL_DOCUMENTATION.md` §4.22: documentar a exceção de cascade do catálogo de bolsas.
- `docs/deploy/README.md` §7: incluir o diagnóstico de órfãos antes das FKs e o rollback de desenvolvimento.
- `docs/SEGURANCA_DEPLOY.md` — "Migrações": registrar diagnóstico prévio e irreversibilidade do `down()`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §23: mapear `ReferentialIntegrityTest`.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §9.2/§9.11: atualizar integridade referencial.
- `e2e/coverage.yaml`: sem alteração de cenários E2E.

**Definition of Done:** nenhuma FK de histórico apaga em cascata; avaliações/cursos têm vínculo formal; duplicatas são impossíveis no banco.

---

## P0-C06 — Bloqueio de exclusões com histórico, confirmação de cadastros vazios e auditoria

**Decisões atendidas:** `[DEC-05, TEC-02]`.

**Diagnóstico no código atual:**
- `SchoolClassController@destroy` (`:220-230`) executa `detach()` de instrutores/horários e `delete()` físico, sem verificar histórico.
- `SchoolTermController@destroy`, `RequisitionController@destroy`, `StudentController@destroy`, `InstructorController@destroy` são stubs vazios; a rota `DELETE` existe por `Route::resource`.
- `SelectionController@destroy` apaga seleção/frequências sem auditoria e sem distinguir estados.
- Não há modal de confirmação padronizado para impacto de exclusão (apenas `data-confirm` genérico em algumas views).

**Mudanças técnicas:**
1. Criar `app/Services/DeletionGuard.php` com `canDelete(Model): array` retornando `allowed`, `reason`, `dependencies`:
   - `SchoolTerm`: bloqueia se houver `schoolclasses`, `selections`, `schoolrecords`, `courses`.
   - `SchoolClass`: bloqueia se houver `enrollments`, `selections`, `requisitions`, `frequencies`.
   - `Student`: bloqueia se houver `enrollments`, `selections`, `frequencies`, `courses`, `schoolrecords`, `recommendations`.
   - `Instructor`: bloqueia se houver `requisitions`, `selections` via requisição.
   - `Requisition`: bloqueia se houver `selections` (qualquer estado) ou `recommendations`; permite excluir solicitação vazia com auditoria.
   - `Selection`: permitir apenas `Aguardando Confirmação` sem frequência/avaliação (Preterir); `Ativo`/`Concluído`/`Desligado` sempre bloqueado para delete físico.
2. Implementar `destroy()` reais em `SchoolTermController`, `RequisitionController`, `SchoolClassController`, `StudentController`, `InstructorController`, sempre: `Gate` → `DeletionGuard` → `DB::transaction` → `AuditLogger::emptyRecordDeleted` → `delete`.
3. Adicionar modal Blade reutilizável `resources/views/partials/deleteConfirm.blade.php` que mostre o resumo do que será removido (entidade, nome/identificador e dependências) e confirme por **botão explícito** (“Excluir cadastro vazio”), sem exigir digitação manual da palavra `EXCLUIR`; o modal deve deixar claro que só cadastros vazios podem ser excluídos.
4. Atualizar views de índice para exibir botão de exclusão apenas quando `DeletionGuard::canDelete` permitir; mensagem clara quando bloqueado.
5. `SelectionController@destroy` passa a delegar ao `SelectionStatusMachine` (Preterir somente Aguardando) e ao `AuditLogger`.

**Testes do commit:**
- Atualizar `SchoolClassScenarioTest::test_cen_schoolclass_007_destroy_desanexa_pivos_e_exclui_a_turma` para o novo comportamento (turma com histórico bloqueada; turma vazia excluída com auditoria).
- Atualizar `SchoolTermScenarioTest::test_cen_schoolterm_016_deletar_periodo_eh_stub_vazio` para bloqueio/efeito real.
- Atualizar `RequisitionScenarioTest::test_cen_requisition_017_destroy_eh_stub_vazio`.
- Atualizar `SelectionScenarioTest::test_cen_selection_012` (Preterir só Aguardando).
- Novo `tests/Feature/Scenario/DeletionGuardScenarioTest.php` cobrindo cada entidade, cadastro vazio e histórico; incluir assert de que o modal `deleteConfirm.blade.php` exibe o resumo do que será removido e confirma por botão, sem campo de digitação de `EXCLUIR`.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/DeletionGuardScenarioTest.php tests/Feature/Scenario/SchoolClassScenarioTest.php tests/Feature/Scenario/SchoolTermScenarioTest.php tests/Feature/Scenario/RequisitionScenarioTest.php tests/Feature/Scenario/SelectionScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §5.1 e §6.1–§6.8: descrever `DeletionGuard`, os `destroy()` reais e o modal de confirmação por botão (sem digitar `EXCLUIR`).
- `docs/TECHNICAL_DOCUMENTATION.md` §7.1/§7.3: refletir bloqueio por histórico e exclusão de cadastro vazio auditada.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §2, §3, §5 e §8: ajustar `CEN-SCHOOLTERM-016`, `CEN-SCHOOLCLASS-007`, `CEN-REQUISITION-017` e `CEN-SELECTION-012`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a rastreabilidade dos cenários alterados.
- `e2e/coverage.yaml`: atualizar os nodeids dos cenários de exclusão.

**Definition of Done:** nenhum histórico é apagado por `DELETE`; cadastros vazios só saem com confirmação explícita e log; a UI informa o motivo do bloqueio.

---

## P0-C07 — Períodos letivos com 3 estados, sem sobrescrita e com no máximo 1 “Em Preparação” e 1 “Em Andamento”

**Decisões atendidas:** `[DEC-07, DEC-07B, DEC-19]`.

**Diagnóstico no código atual:**
- `SchoolTermController@store` (`:54-76`) usa `updateOrCreate(['year','period'], ...)` (`:73`).
- Regra atual só impede mais de um `Aberto` (`:62-69`); não existe `Em Preparação` nem transição formal.
- Formulário `schoolterms/partials/form.blade.php:37-50` só oferece `Aberto`/`Fechado`.
- `SchoolClass::isSchoolTermOpen()` (`:131-137`) e `SchoolClass::whereInOpenSchoolTerm()` (`:107-112`) dependem de `Aberto`.
- `SchoolTermScenarioTest::test_cen_schoolterm_004_ano_periodo_duplicado_atualiza_em_vez_de_duplicar` codifica o bug.

**Mudanças técnicas:**
1. Migration `school_terms_three_states`: adicionar coluna gerada `status_slot` (`Em Preparação`→1, `Em Andamento`→2, `Encerrado`→NULL) e unique `(status_slot)`; backfill via migration de dados do `P0-C03`. Antes do unique, rodar reconciliação que detecta dois `Em Andamento` legados e exige decisão manual (não apagar automaticamente).
2. Criar `app/Services/SchoolTermService.php` com `create(array)`, `update(SchoolTerm, array)`, `transition(SchoolTerm, SchoolTermStatus)`, `assertSingleState`.
3. `store()` deixa de usar `updateOrCreate`: se já existe `(year, period)`, flash de erro e redirect, sem alterar dados; criação sempre via `SchoolTermService`.
4. `update()` valida transições permitidas (`Em Preparação→Em Andamento→Encerrado`; reabertura somente Admin com auditoria e justificativa) e impede dois no mesmo slot.
5. `StoreSchoolTermRequest`/`UpdateSchoolTermRequest`: `status` passa a `in:Em Preparação,Em Andamento,Encerrado`; `public_notice` opcional no update; validação de datas coerente por estado.
6. Views: seletor de 3 estados, aviso de estado, exibição do semestre ativo no cabeçalho, filtro por `periodoId`.
7. Atualizar `SchoolTermSeeder`, `FictitiousMonitorSeeder`, `E2eSeed`, `ScenarioTestCase::createOpenTerm/createClosedTerm` e todos os testes que usam `Aberto/Fechado`; a atualização de `tests/Feature/Scenario/ScenarioTestCase.php` entra **neste mesmo commit**, com um helper de mapeamento legado→novo (`Aberto`→`Em Andamento`, `Fechado`→`Encerrado`, `Aberto`/`Em Andamento` aceitos na leitura) e sem deixar fixtures em estado híbrido que quebrem commits intermediários.

**Testes do commit:**
- Reescrever `SchoolTermScenarioTest::test_cen_schoolterm_004` para “duplicado é rejeitado, não atualizado”.
- Atualizar `001/002/005/009/010/011` para os 3 estados e slots.
- Novo `tests/Feature/Scenario/SchoolTermStateMachineTest.php`: 1 preparação + 1 andamento simultâneos; segundo preparação bloqueado; segundo andamento bloqueado; encerrado livre; reabertura auditada.
- Novo `tests/Feature/Security/SchoolTermOverwriteTest.php`: payload duplicado não altera o registro original.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/SchoolTermScenarioTest.php tests/Feature/Scenario/SchoolTermStateMachineTest.php tests/Feature/Security/SchoolTermOverwriteTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §3.1, §4.2, §6.1 e §7.1: converter as notas de alvo de Fase 2 (`DEC-07B`) em 3 estados, slots e proibição de sobrescrita.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §2: atualizar `CEN-SCHOOLTERM-004/009/010/011` e registrar o mapeamento de `ScenarioTestCase`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a rastreabilidade dos cenários de período.
- `e2e/coverage.yaml`: atualizar os nodeids de `CEN-SCHOOLTERM-*` afetados.

**Definition of Done:** `(year, period)` nunca é sobrescrito; os 3 estados existem; no máximo 1 preparação e 1 andamento; formulários/seeders/testes alinhados.

---

## P0-C08 — Janelas inclusivas até 23:59:59 e fim das consultas globais de `SchoolClass`

**Decisões atendidas:** `[DEC-07, DEC-07B, TEC-10]`.

**Diagnóstico no código atual:**
- `SchoolTerm::isInEvaluationPeriod()` (`:182-186`) perde a hora do último dia; `isRequisitionPeriod`/`isEnrollmentPeriod` estáticas (`:164-180`) comparam timestamps corretos, mas as versões de instância e views dependem do getter `d/m/Y`.
- `SchoolClassController@store` (`:106-107`) e `@import` (`:246-247`) buscam turma só por `codtur`+`coddis`, podendo reaproveitar turma de outro período.
- `SchoolClass::whereInEnrollmentPeriod`/`whereInRequisitionPeriod` (`:91-105`) não filtram `school_term_id`.
- `Student::getSelectionFromOpenSchoolTerm` (`:80-87`), `Enrollment::hasOtherSelectionInOpenSchoolTerm` (`:51-60`) e `SelectionController::store` (`:108-110`) usam o singleton `status=Aberto`.
- `resources/views/main.blade.php:16`, `instructors/...`, `certificates/index` etc. chamam `getOpenSchoolTerm()`.

**Mudanças técnicas:**
1. Criar `app/Support/CalendarWindow.php` com `endOfDayInclusive(string $date)`, `isOpen($start,$end)`, `timezone()` e usar `Carbon::parse(..., 'America/Sao_Paulo')->endOfDay()` em todas as comparações.
2. Corrigir `SchoolTerm::isInEvaluationPeriod()`, `isRequisitionPeriod()`, `isEnrollmentPeriod()`, `getSchoolTermIn*Period()` para usar o helper e `now()` no fuso.
3. Criar `app/Services/SchoolTermLocator.php` com `currentFor(SchoolTermStatus)` e `forStage(string $stage, ?int $periodoId)`, sem singleton implícito; memoizar por request.
4. Substituir todos os usos de `getOpenSchoolTerm()` por `SchoolTermLocator` com a etapa correta:
   - turmas/solicitações/inscrições/seleção/confirmação: `Em Preparação` (fallback `Em Andamento` para reposições);
   - frequência/desligamento/avaliações: `Em Andamento`;
   - atestado de conclusão/relatórios: `Encerrado`/`periodoId`.
5. Adicionar `whereBelongsTo($schoolTerm)` em **todas** as buscas de `SchoolClass` por `codtur`/`coddis` (`store`, `import`, `search`, `electedTutors`, `getFromReplicadoOldDB` já recebe termo).
6. Views: exibir o semestre selecionado e a hora final (`23:59:59`) nas telas de janela.
7. `FrequencyController`/`EmailController` deixam de usar `getLatest()` como fallback silencioso; exigem `periodoId` ou etapa clara.

**Testes do commit:**
- Atualizar `SchoolTermScenarioTest::test_cen_schoolterm_020/021/022` para último dia inclusivo (00:00, 12:00, 23:59:59) e fuso.
- Atualizar `SchoolClassScenarioTest::test_cen_schoolclass_013` e `SelectionScenarioTest::test_cen_selection_001`.
- Novo `tests/Feature/Scenario/CalendarBoundaryTest.php`: avaliação/solicitação/inscrição abertas às 23:59:59 de `America/Sao_Paulo` e fechadas às 00:00:00 do dia seguinte.
- Novo `tests/Feature/Scenario/SchoolClassTermScopeTest.php`: mesma `codtur` em dois semestres não colide.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/CalendarBoundaryTest.php tests/Feature/Scenario/SchoolClassTermScopeTest.php tests/Feature/Scenario/SchoolTermScenarioTest.php tests/Feature/Scenario/SchoolClassScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §3.1, §7 e §8: converter as notas de alvo de Fase 2 (`DEC-07/DEC-07B`) em janelas inclusivas até 23:59:59 e `SchoolTermLocator`.
- `docs/TECHNICAL_DOCUMENTATION.md` §6.2: documentar o escopo de toda busca de `SchoolClass` por `school_term_id`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §2, §3 e §8: atualizar `CEN-SCHOOLTERM-020/021/022`, `CEN-SCHOOLCLASS-013` e `CEN-SELECTION-001`.
- `e2e/coverage.yaml`: atualizar os nodeids dos cenários de fronteira/escopo.

**Definition of Done:** o último dia é inclusivo até 23:59:59; toda busca de turma é escopada ao período; nenhum fluxo novo usa o singleton; testes de fronteira verdes.

---

## P0-C09 — Ordem canônica `autorizar → validar → transação → escrever` e comparação por `department_id`

**Decisões atendidas:** `[TEC-02, DEC-04]`.

**Diagnóstico no código atual:**
- `SelectionController@store` apaga dados (`:82-87`) antes de checar permissão de departamento (`:115-128`).
- `SelectionController` compara models com `==` (`:120,191,290`): `$inscricao->schoolclass->department == $docente->department`.
- `RequisitionController@store` (`:85-122`) cria antes de validar `isInstructor`/janela (que só existem no `create`, `:58-77`).
- `EnrollmentController@store` (`:101-133`) cria inscrições sem validar `max_enrollments`, histórico ou duplicidade.
- `SchoolClassController@store` (`:99-146`) grava turma antes de validar departamento do docente.
- `UserController@update` (`:97-120`) faz `detach()` de papéis antes de validar o gerenciamento de Admin; `update` não está em transação.
- `SchoolRecordController@store/update` (`:60-111`) grava arquivo sem transação com o registro.
- `TutorController@revoke` (`:64-96`) apaga frequências antes de atualizar a seleção, sem transação.

**Mudanças técnicas:**
1. Padronizar em todos os `store/update/destroy` críticos:
   ```php
   $this->authorize(...);            // ou Gate::allows
   $validated = $request->validated();
   $preconditions = $service->assert(...); // antes de qualquer escrita
   DB::transaction(function () use (...) { ... });
   ```
2. Criar `app/Services/DepartmentScope.php` com `sameDepartment(?Department $a, ?Department $b): bool` comparando `id` inteiro e `instructorDepartment(User)`.
3. Substituir todas as comparações `==` de models por `DepartmentScope::sameDepartment`/`department_id`.
4. Envolver em `DB::transaction`: `SelectionController@store/destroy/selectUnenrolled`, `RequisitionController@store/update`, `EnrollmentController@store/update/destroy`, `SchoolClassController@store/update/destroy/import`, `UserController@update`, `TutorController@revoke/turnInto*`, `SchoolTermController@store/update`, `CertificateController@make`.
5. `SelectionController@store` move todo o bloco de escrita/limpeza para depois de autorização e pré-condições; no `P0-C12` esse bloco será removido/substituído.
6. `SchoolClassController@update` só permite `detach` de instrutores para Secretaria/Admin (regra completa no `P1-C01`), mas neste commit já move a autorização para antes do `detach`.

**Testes do commit:**
- Novo `tests/Feature/Security/WriteOrderTest.php`: usuário sem permissão não altera nenhum registro (comparar banco antes/depois); falha em pré-condição não deixa escrita parcial; `department_id` de outro departamento bloqueia.
- Atualizar `SelectionScenarioTest::test_cen_selection_008`, `AuthorizationMatrixTest` e `RequisitionScenarioTest` para refletir a ordem.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/WriteOrderTest.php tests/Feature/Scenario/SelectionScenarioTest.php tests/Feature/Security/AuthorizationMatrixTest.php tests/Feature/Scenario/RequisitionScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §5.1, §6.4, §6.6, §6.8, §6.10 e §7.2–§7.4: descrever a ordem canônica autorizar→validar→transação→escrever.
- `docs/TECHNICAL_DOCUMENTATION.md` §15: registrar a comparação por `department_id`/`DepartmentScope`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §5, §7, §8 e §23: atualizar cenários afetados e mapear `WriteOrderTest`.
- `e2e/coverage.yaml`: atualizar nodeids dos fluxos cuja ordem de escrita mudou.

**Definition of Done:** nenhum endpoint escreve antes de autorizar/validar; operações multi-tabela são atômicas; departamentos comparados por id; testes provam ausência de efeitos colaterais em 403/erro.

---

## P0-C10 — Paridade `create()`→`store()`: docente/janela e limite por disciplina/histórico

**Decisões atendidas:** `[TEC-03, DEC-04]`.

**Diagnóstico no código atual:**
- `RequisitionController@create` (`:67-76`) exige `isInstructor` e janela; `store` (`:85-122`) não repete nada.
- `EnrollmentController@create` (`:83-88`) verifica `max_enrollments` por `coddis`; `store` (`:101-133`) não verifica; `update` (`:181-226`) também não.
- `EnrollmentController@store` não exige histórico escolar; `EnrollmentController@index` (`:46-48`) redireciona se não houver, mas o POST pode ser chamado direto.
- `selectUnenrolled` verifica histórico (`:263-266`), mas `store` normal não.
- Não existe dispensa excepcional de histórico pela Secretaria com justificativa.
- `StoreEnrollmentRequest` não tem regra de existência/escopo da turma.

**Mudanças técnicas:**
1. Criar `app/Services/EnrollmentEligibility.php`:
   - `assertWithinMaxDisciplines(Student $student, SchoolTerm $term, int $max)` contando `coddis` distintos (não turmas).
   - `assertHasSchoolRecord(Student $student, SchoolTerm $term, bool $waiver, ?string $reason)`.
   - `waiver` só aceito se `Gate::allows('dispensar histórico escolar')` (nova permissão Secretaria/Admin) e `reason` preenchido; gravar em auditoria.
2. `EnrollmentController@store` e `@update` chamam o serviço **antes** de criar/atualizar; `store` respeita `max_enrollments` do termo de inscrição.
3. `RequisitionController@store` valida `isInstructor(Auth::user()->codpes)` e `schoolclass->isRequisitionPeriod()` antes de `Requisition::create`.
4. `StoreEnrollmentRequest`/`StoreRequisitionRequest`: `school_class_id` com `exists:school_classes,id`; `RequisitionController@store` valida que a turma pertence ao período de solicitação.
5. Secretaria recebe campo “Dispensa de histórico” com justificativa apenas na tela de seleção/inscrição administrativa.
6. Views: exibir “Histórico obrigatório” e “Limite de X disciplinas” antes do envio.

**Testes do commit:**
- Atualizar `EnrollmentScenarioTest` (novo teste de `store` bloqueando limite/histórico), `RequisitionScenarioTest` (store bloqueando docente não-instrutor/janela fechada).
- Novo `tests/Feature/Scenario/EnrollmentEligibilityTest.php`: limite por `coddis`, histórico obrigatório, dispensa só Secretaria com motivo/auditoria, duplicidade de inscrição.
- Novo `tests/Feature/Security/StoreValidationParityTest.php`: `store` rejeita exatamente o que `create` rejeita.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/EnrollmentEligibilityTest.php tests/Feature/Security/StoreValidationParityTest.php tests/Feature/Scenario/EnrollmentScenarioTest.php tests/Feature/Scenario/RequisitionScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §6.4, §6.6, §7.6 e §14: converter a nota de alvo de Fase 2 (`TEC-03`) em paridade `create()`→`store()`.
- `docs/TECHNICAL_DOCUMENTATION.md` §15: documentar a dispensa de histórico restrita à Secretaria com auditoria.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §5 e §7: atualizar os cenários de solicitação/inscrição.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.3: refletir os limites de disciplina/histórico nas jornadas.
- `e2e/coverage.yaml`: atualizar nodeids de inscrição/solicitação.

**Definition of Done:** não é possível burlar `create()` chamando `store()`; limite/histórico/janela/vínculo são validados no servidor; dispensa é excepcional, auditada e restrita.

---

## P0-C11 — Novo ciclo da seleção: colunas de confirmação, eleição pendente e endpoints do aluno

**Decisões atendidas:** `[DEC-03, DEC-04, DEC-19]`.

**Diagnóstico no código atual:**
- `SelectionController@store` (`:93`) grava `Ativo` e cria frequências (`:117,122`); `selectUnenrolled` (`:282,299`) faz o mesmo.
- `Selection` não tem `confirm_sent_at`, `confirmed_at`, `declined_at`; `$fillable` (`:21-31`) só tem os campos antigos.
- Não existem rotas/views de confirmação/recusa; `.kilo/plans/...` descreve o desenho, mas não está implementado.
- `CertificateController` e `FrequencyController` tratam `Ativo` como único estado vigente; não há `Aguardando Confirmação`.
- `SelectionScenarioTest::test_cen_selection_004/005/009/015` esperam `Ativo` + frequências imediatas.

**Mudanças técnicas:**
1. Migration `add_confirmation_columns_to_selections`: `confirm_sent_at`, `confirmed_at`, `declined_at` (timestamps nullable); `school_term_id` denormalizado; `vigente` gerado (`Aguardando Confirmação`/`Ativo`→1, senão NULL); unique `(student_id, school_term_id, vigente)` e `(student_id, school_class_id, vigente)` — a turma pode ter **vários** monitores, mas o mesmo aluno não pode ter duas monitorias vigentes na mesma turma; backfill `school_term_id` via `schoolclass.school_term_id`.
2. `Selection`: `$fillable`, casts, `statusEnum`, `isOverdueConfirmation()` (`confirm_sent_at + 3 dias`), `ACTIVE_STATUSES`, constantes.
3. `SelectionController@store`/`selectUnenrolled`: gravar `Aguardando Confirmação`; **não** criar frequências; `school_term_id` obrigatório; `selecionado_sem_inscricao` correto (regra completa no `P0-C12`).
4. Criar `SelectionConfirmationService` com `confirm(Selection, User)`, `decline(Selection, User)`, `sendBatch(Collection, User)`; `confirm` grava `Ativo`+`confirmed_at` e chama `Frequency::createFromSelection()`; `decline` grava `Recusado`+`declined_at` e libera vaga.
5. Rotas novas (autenticadas e/ou assinadas): `GET/POST /selections/{selection}/confirm`, `POST /selections/{selection}/decline`, `GET /emails/selectionConfirmations`, `POST /emails/triggerSelectionConfirmations`.
6. Novo mailable `NotifyStudentAboutSelectionConfirmation` (`ShouldQueue`, `afterCommit`), template `NotifyStudentAboutSelectionConfirmation`, view `selections/confirm.blade.php`, item em `emails/index.blade.php`.
7. `main.blade.php`: bloco “Vagas aguardando sua confirmação” para o aluno autenticado; `selections/enrollments.blade.php` e `selections/index.blade.php` exibem o novo status.
8. `Frequency::createFromSelection` só é chamado na confirmação/secretaria.
9. Resolver a solicitação docente correta: `SchoolClass` hoje usa `hasOne('requisition')`, o que não representa turmas com mais de uma solicitação docente. Antes de gravar a seleção, resolver explicitamente a `requisition_id` da turma para o docente/departamento/prioridade vigentes (`DEC-04`), sem tratar o `hasOne` como “a única solicitação”; cobrir com turma de 2+ docentes no teste.
10. Atualizar **simultaneamente** `tests/Feature/Scenario/ScenarioTestCase.php` para o novo vocabulário (`Aguardando Confirmação` ao eleger, zero frequências, `Concluído` em vez de `Concluido`), mantendo leitura compatível de `Ativo`/`Desligado` legados e sem quebrar os testes ainda não migrados de `P0-C11`/`P0-C12`.

**Testes do commit:**
- Atualizar `SelectionScenarioTest` (004/005/009/010/015): eleição cria `Aguardando Confirmação` e **zero** frequências; confirmação cria frequências.
- Novo `tests/Feature/Scenario/SelectionConfirmationScenarioTest.php`: disparo em lote grava `confirm_sent_at`; aluno dono confirma → `Ativo`+frequências; aluno errado → 403; recusa → `Recusado` e aluno liberado; link inválido → 403; pendente não aparece em atestado/avaliação.
- Atualizar `CertificateScenarioTest::envWithSelections()` para usar alunos/períodos distintos ou estados válidos (não criar 3 seleções do mesmo aluno/turma).
- Atualizar `E2eSeed`/manifesto e E2E de seleção (`test_selections.py`) para o novo status e confirmação.
- Novo caso de regressão: turma com duas solicitações docentes grava a `requisition_id` correta ao eleger/confirmar (`DEC-04`).
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/SelectionConfirmationScenarioTest.php tests/Feature/Scenario/SelectionScenarioTest.php tests/Feature/Scenario/CertificateScenarioTest.php && bash scripts/run_e2e.sh tests/test_selections.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §4.14, §6.8/§6.8.1, §7.2/§7.3 e §11.1/§11.2: converter as notas de alvo de Fase 2 (`DEC-03/DEC-04`) no ciclo de 5 estados, colunas de confirmação e serviços/rotas.
- `docs/TECHNICAL_DOCUMENTATION.md` §4.8 e §6.8: documentar a resolução da solicitação docente correta quando a turma tem mais de uma (`hasOne('requisition')` não é suficiente).
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §8 e §11: atualizar `CEN-SELECTION-004/005/009/010/015` e o mapeamento de `ScenarioTestCase`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11 e §12.1: incluir confirmação/recusa do aluno.
- `e2e/coverage.yaml`: atualizar nodeids de seleção e o total, se novos cenários forem adicionados.

**Definition of Done:** eleição nasce pendente e sem frequência; confirmação/recusa são atômicas, autenticadas e auditadas; aluno vê e opera a própria vaga; banco impede duas monitorias vigentes.

---

## P0-C12 — Unicidade, “Preterir” vs. “Desligar”, reeleição não destrutiva, alertas e eleição sem inscrição

**Decisões atendidas:** `[DEC-03, DEC-04, TEC-02]`.

**Diagnóstico no código atual:**
- `SelectionController@store` (`:82-87`) apaga a seleção anterior e dependentes; `:108-113` só bloqueia outra turma com `status=Aberto`; `destroy` (`:173-202`) apaga física e só bloqueia presença.
- `TutorController@revoke` (`:64-96`) é o único “desligar”, sem impedir `Preterir` em `Ativo`.
- `selectUnenrolled` (`:246-301`) cria em `Ativo`, não grava `selecionado_sem_inscricao=1`, autor/motivo; `observacoes` é texto livre.
- `selections` não tem unique de vigência; `e2e`/testes criam múltiplas seleções do mesmo aluno/turma.
- `selections/enrollments.blade.php` mostra “Preterir Monitor” para qualquer seleção não desligada e “Eleger Monitor Novamente” para desligado, sem modal nem bloqueio de `Ativo`.
- Não há alerta quando se elege acima de `requested_number` ou antes do fim das inscrições.
- `Student::hasSelectionInOpenSchoolTerm()` (`:75-87`) e `Enrollment::hasOtherSelectionInOpenSchoolTerm()` (`:51-60`) não ignoram `Recusado`.

**Mudanças técnicas:**
1. Usar `SelectionStatusMachine`:
   - `preterir(Selection)`: somente `Aguardando Confirmação`; exige modal com confirmação textual; `DB::transaction` → `AuditLogger::selectionPreterided` → `delete` (sem histórico, pois não há frequência/avaliação).
   - `desligar(Selection, motivo, dataFim)`: somente `Ativo`; grava `Desligado`, `motdes`, `dtafimvin`; apaga apenas frequências de meses **futuros e não registradas**; preserva avaliações/passadas; audita.
   - `reeleger`: após `Desligado`, cria **novo** registro; nunca reutiliza/apaga o antigo.
2. `store`/`selectUnenrolled` bloqueiam se aluno tiver `Aguardando Confirmação`/`Ativo` no mesmo semestre; se `Aguardando`, mensagem orienta “Preterir”; se `Ativo`, orienta “Desligar”.
3. Gravar `codpescad` (autor) e `selecionado_sem_inscricao=1`, `motivo_eleicao` e `origem` em `selectUnenrolled`; autor/motivo em colunas próprias, mantendo `observacoes` para texto livre.
4. Adicionar alerta visual (não bloqueante) quando: (a) seleção antes de `end_date_enrollments`; (b) total de vigentes na turma > `requested_number`.
5. Ajustar guards de aluno para ignorar `Recusado` (`Student`, `Enrollment`, `SelectionController`).
6. Views: “Preterir” apenas em `Aguardando`; “Desligar” em `Ativo` (link para `tutors.revoke`); “Eleger” em `Recusado`/sem seleção; modal de confirmação; exibir status e alerta.
7. Unique do `P0-C11` garante a regra no banco; tratar `QueryException` de unique com mensagem amigável (concorrência).
8. Não depender de `SchoolClass::requisition` (`hasOne`) em turmas com mais de uma solicitação docente: ao preterir/desligar/reeleger, resolver e preservar a `requisition_id` correta da monitoria (docente/departamento/prioridade vigentes, `DEC-04`) e exibir o docente vinculado na tela sem assumir uma única requisição.

**Testes do commit:**
- Reescrever `SelectionScenarioTest::test_cen_selection_004` para “não apaga seleção ativa; bloqueia re-seleção”.
- Atualizar `test_cen_selection_011/012/013` para Preterir só Aguardando e Desligar para Ativo.
- Atualizar `TutorScenarioTest::test_cen_tutor_007` para apagar somente meses futuros não registrados (mês corrente preservado).
- Novo `tests/Feature/Scenario/SelectionLifecycleTest.php`: Preterir Aguardando; bloquear Preterir Ativo; Desligar preserva histórico; reeleição pós-desligamento cria novo registro; unique no banco; alerta de `requested_number`; alerta de inscrições abertas; não inscrito grava flag/autor/motivo e aparece na frequência; turma com 2+ solicitações docentes mantém a `requisition_id` correta em preterição/desligamento/reeleição (`DEC-04`).
- Atualizar E2E `test_selections.py` e `test_tutors.py`; regravar manifesto.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/SelectionLifecycleTest.php tests/Feature/Scenario/SelectionScenarioTest.php tests/Feature/Scenario/TutorScenarioTest.php && bash scripts/run_e2e.sh tests/test_selections.py tests/test_tutors.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §6.8.1, §7.3 e §7.7: converter as notas de alvo de Fase 2 (`DEC-03/DEC-04`) em Preterir×Desligar, reeleição não destrutiva e unicidade.
- `docs/TECHNICAL_DOCUMENTATION.md` §4.8/§4.14: documentar reeleição com múltiplas solicitações docentes e preservação da `requisition_id`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §8 e §10: atualizar `CEN-SELECTION-004/011/012/013` e `CEN-TUTOR-007`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar as jornadas de seleção/desligamento.
- `e2e/coverage.yaml`: atualizar nodeids de `test_selections.py`/`test_tutors.py`.

**Definition of Done:** não existe exclusão destrutiva de monitoria; estados definem a ação permitida; unicidade é garantida no banco; não inscrito é exceção formal e visível; alertas informativos funcionam.

---

## P0-C13 — Frequência mensal com ano/semestre, `PATCH` idempotente e retificação retroativa auditável

**Decisões atendidas:** `[DEC-07, TEC-02, DEC-19]`.

**Diagnóstico no código atual:**
- `Frequency` (`:1-52`) não tem `school_term_id`/ano; `createFromSelection` (`:32-51`) deriva meses do `period`.
- `FrequencyController@update` (`:153-178`) valida `sitatl == Ativo`, mês ≥20 e **inverte** `registered` (`:173`), sem receber estado desejado.
- `confirm` (`:126-144`) exibe botão “Confirmar registro/desmarcação” sem informar o estado alvo.
- Não há validação de semestre `Em Andamento`; um período `Encerrado` ainda pode aceitar PATCH.
- Não há auditoria de retificação.
- `FrequencyController@index` não libera Secretaria.

**Mudanças técnicas:**
1. Migration `add_school_term_to_frequencies`: `school_term_id` nullable → backfill via `school_classes.school_term_id` → NOT NULL + FK `restrict`; manter unique `(student_id, school_class_id, month)`.
2. `Frequency::createFromSelection` associa `school_term_id`; `FrequencyService::assertEditable(Frequency, User)`:
   - monitoria `Ativo`;
   - `schoolterm.status === Em Andamento`;
   - mês válido para o semestre (3–6 ou 8–11);
   - liberação a partir do dia 20;
   - retroativo permitido enquanto `Em Andamento`.
3. `FrequencyController@update(UpdateFrequencyRequest)`: request exige `registered` boolean; usa `$frequency->registered = $request->boolean('registered')` (idempotente); grava `AuditLogger::frequencyChanged` com `before/after`; Secretaria/Admin autorizados via Gate `registrar frequencia` + `AuditLogger`.
4. `confirm.blade.php` envia `registered` alvo (0/1) explícito; `show.blade.php` usa `PATCH` com `@csrf`/`@method`.
5. `FrequencyController@index` libera Secretaria (Gate `registrar frequencia`) e lista semestre `Em Andamento`; Docente vê apenas turmas atuais (`P1-C02` refina).
6. Views: exibir ano/semestre, status da monitoria, motivo de bloqueio e aviso de retificação.

**Testes do commit:**
- Atualizar `FrequencyScenarioTest` 006/010/012 para `PATCH` com `registered=1/0` e idempotência; 007/008/009 para semestre/estado; novo teste para Secretaria.
- Novo `tests/Feature/Scenario/FrequencyRetroactiveTest.php`: retroativo permitido em `Em Andamento`, bloqueado em `Encerrado`; audit log com antes/depois; PATCH repetido não alterna.
- Atualizar E2E `test_frequencies.py` para o payload explícito e confirmação.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/FrequencyScenarioTest.php tests/Feature/Scenario/FrequencyRetroactiveTest.php && bash scripts/run_e2e.sh tests/test_frequencies.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §4.15, §6.9, §7.5 e §15: converter as notas de alvo de Fase 2 (`DEC-07/TEC-02`) em frequência com `school_term_id` e `PATCH` idempotente.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §9: atualizar `CEN-FREQUENCY-006/007/008/009/010/012`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4 e §12.3: atualizar o fluxo de frequência e links assinados.
- `e2e/coverage.yaml`: atualizar nodeids de `test_frequencies.py`.

**Definition of Done:** frequência é idempotente, vinculada ao semestre/turma corretos, editável só em `Em Andamento`/`Ativo`, retificação registrada na auditoria; Secretaria e docentes atuais funcionam.

---

## P0-C14 — Atestado de Monitoria: nome único, elegibilidade, protocolo, `POST`, escape LaTeX e config de coordenação

**Decisões atendidas:** `[DEC-01, DEC-02, DEC-16 parcial, TEC-04, TEC-05, TEC-10]`.

**Diagnóstico no código atual:**
- `CertificateController@make` (`:67-112`) é `GET` (`routes/web.php:109`), usa “Certificado” em mensagens (`:109`), não grava protocolo e não valida frequência mínima.
- `CERTIFICATE_SECRETARIA_EMAIL` vazio: `:104-107` simplesmente não envia e ainda exibe sucesso (`:109`).
- `completed/ongoing.blade.php` interpola `nompes`, `nomdis`, `coddis`, `period` e `instructor->getPronounTreatment()` sem escape (`TEC-04`), usa `getSexo()` (`:47`) e nome/cargo fixos (`:63-64`).
- `config/certificate.php` só tem `secretaria_email`.
- `resources/views/certificates/index.blade.php` usa “Emitir Atestado”; `main.blade.php`/menu usam “Emitir Atestado”.
- `laratex.php` não configura `-no-shell-escape`.
- Não há tabela de solicitação/protocolo; `NotifyCertificateRequest` é o único registro (e-mail em fila).
- `storage/app/images/ZaraSignature.png` é resíduo.

**Mudanças técnicas:**
1. Criar `certificate_requests`: `id`, `selection_id` FK restrict, `requested_by_user_id`, `requested_codpes`, `school_term_id`, `requested_at`, `email_message_id`/`outbox_id` nullable, `status` (`pendente`, `enviado`, `erro`), `protocol` unique (`YYYYMMDD-<id>` ou UUID curto), timestamps.
2. `CertificateService`:
   - `assertEligible(Selection)`: `sitatl===Ativo` → vínculo em andamento; `sitatl===Concluído` + ≥1 frequência `registered=true` → conclusão; `Desligado/Recusado/Aguardando` → erro claro com motivo.
   - `request(Selection, User)`: valida elegibilidade, exige `config('certificate.secretaria_email')` não vazio (falha com erro, sem sucesso falso), cria protocolo, despacha mailable e registra outbox; `AuditLogger::certificateRequested`.
3. Rotas: `POST /certificates/{selection}/request` (aluno dono/Secretaria), `POST /certificates/{selection}/generate` (Secretaria/Admin gera PDF) e remover `GET /certificates/make`; `@csrf`.
4. `CertificateController`: `index` por `periodoId`/status; `request` e `generate`; `make` vira alias privado.
5. Blade: renomear para “Solicitar Atestado” (aluno) e “Gerar Atestado” (Secretaria); mensagens “Atestado de Monitoria”; exibir protocolo.
6. `LatexEscaper` service + `SafeLatexValue` rule para `coddis`/`nomdis` allowlist (`^[A-Za-z0-9 .\-]+$`); aplicar em todos os pontos; configurar `pdflatex` com `-no-shell-escape` e `openout_any=p`, `openin_any=p` via `LATEX_*`/`config/laratex.php`.
7. `config/certificate.php`: `coordination_name`, `coordination_role`, `secretaria_email`, `min_frequencies`; views usam config; remover `ZaraSignature.png`.
8. Atualizar `FictitiousMonitorSeeder` para o template “Atestado” e protocolo de exemplo.

**Testes do commit:**
- Atualizar `CertificateScenarioTest` (nomes, `POST`, protocolo, falha sem e-mail, sem frequência em concluído, estados inelegíveis, dono).
- Novo `tests/Feature/Scenario/CertificateProtocolTest.php`: protocolo único, auditoria, outbox; `CERTIFICATE_SECRETARIA_EMAIL` vazio → 422/erro claro; aluno não baixa PDF direto.
- Novo `tests/Unit/LatexEscaperTest.php` e `tests/Feature/Security/LatexInjectionTest.php`: payloads `\input`, `\write18`, `%`, `&` neutralizados/allowlist.
- Atualizar E2E `test_certificates.py` para “Solicitar Atestado”/protocolo.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/CertificateScenarioTest.php tests/Feature/Scenario/CertificateProtocolTest.php tests/Feature/Security/LatexInjectionTest.php && bash scripts/run_e2e.sh tests/test_certificates.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §6.11, §7.1, §11.1 e §12: converter as notas de alvo de Fase 2 (`DEC-02/TEC-04/TEC-05/TEC-10`) em Atestado, protocolo, `POST` e escape LaTeX.
- `docs/TECHNICAL_DOCUMENTATION.md` §4.23: registrar `certificate_requests` e auditoria.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §11: atualizar `CEN-CERTIFICATE-*`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §12.2: atualizar a geração/validação de PDF do atestado.
- `docs/deploy/README.md` §3.3: documentar `CERTIFICATE_SECRETARIA_EMAIL`, coordenação e `-no-shell-escape`.
- `docs/SEGREDOS_ROTACAO.md`: revisar o segredo de e-mail do atestado.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7.1: marcar SEC-01/SEC-04 (LaTeX/injection) como mitigados.
- `e2e/coverage.yaml`: atualizar nodeids de `test_certificates.py`.

**Definition of Done:** só existe “Atestado de Monitoria”; elegibilidade e protocolo são reais; e-mail vazio falha explicitamente; LaTeX é escapado; coordenação é configurável; nenhum `GET` mutante.

---

## P0-C15 — Serviço `scheduler` no Docker, catch-up idempotente e `RUN_MIGRATIONS=false` em produção

**Decisões atendidas:** `[DEC-07, DEC-08, DEC-20 parcial]`.

**Diagnóstico no código atual:**
- `docker-compose.yml` só tem `app`, `worker` e `web`; `docker/entrypoint.sh` aceita `web|worker` (`:170-183`).
- `ScheduledTasks::register` (`:22-31`) agenda `closeFinishedTerms` a cada minuto, sem `withoutOverlapping`/`onOneServer`.
- `closeFinishedTerms` (`:70-88`) busca `finished_at >= now()`; se o servidor estava fora no horário, o semestre nunca fecha (não há catch-up).
- `Queue`/`Schedule` não têm lock compartilhado; `CACHE_DRIVER=file` em servidor único, mas o worker e o scheduler podem rodar em containers diferentes.
- `RUN_MIGRATIONS` default no `.env.example:73` é `true`; `docker-compose.yml:63` já usa `false`, mas `README`/`docs/deploy` ainda tratam como alvo.
- Não há serviço `scheduler` nem healthcheck específico.

**Mudanças técnicas:**
1. `SchoolTermClosureService`:
   - `closeFinishedTerms(?Carbon $now = null)`: busca `status='Em Andamento' AND finished_at <= now()` (catch-up) + também o dia exato; para cada termo, em transação com `lockForUpdate`, converte `Selection` `Ativo`→`Concluído`, grava `finished_at`/auditoria.
   - `runCatchUp()` idempotente: não reprocessa termo já `Encerrado`.
2. `ScheduledTasks::register`: `->withoutOverlapping(10)->onOneServer()->name(...)`; lock via cache (`Cache::lock('scheduler:close-terms', 300)`).
3. `docker-compose.yml`: novo serviço `scheduler` (mesma imagem `runtime`, `CONTAINER_ROLE=scheduler`, sem rede `web`, volume storage, `stop_grace_period`), com `php artisan schedule:work`.
4. `docker/entrypoint.sh`: aceitar `scheduler`; executar `wait_for_web_ready`, `php artisan schedule:work`; não migrar.
5. `RUN_MIGRATIONS=false` como default documentado para produção; `.env.example` separar dev/homolog/prod; `README` e `docs/deploy/README.md` atualizados **neste commit** (o `P2-C03` apenas confere a consistência final).
6. Atualizar **neste mesmo commit** `scripts/check-deploy-contract.sh` para exigir o serviço `scheduler`, `CONTAINER_ROLE=scheduler`, `RUN_MIGRATIONS=false` em produção e `stop_grace_period` coerente; validar com `bash scripts/check-deploy-contract.sh`.
7. Adicionar healthcheck do scheduler via arquivo heartbeat (`storage/framework/scheduler.last-run`) e comando `monitoria:health`.
8. `Makefile`: alvo `scheduler-logs`/`scheduler-status` se útil.

**Testes do commit:**
- Atualizar `KernelScenarioTest`: substituir `runCloseTermCallback()` manual por chamada real a `ScheduledTasks::closeFinishedTerms()`/`SchoolTermClosureService`.
- Novo `tests/Feature/Scenario/SchedulerCatchUpTest.php`: termo vencido há dias é encerrado no próximo run; termo já encerrado não é reprocessado; lock impede execução duplicada; seleções `Desligado` intactas; auditoria gerada.
- Novo `tests/Feature/Deploy/ComposeSchedulerTest.php` (ou shell): `docker compose config` contém serviço `scheduler`; entrypoint aceita role; `RUN_MIGRATIONS` default false em prod; `scripts/check-deploy-contract.sh` falha quando `scheduler`/`CONTAINER_ROLE=scheduler` é removido e passa com a configuração nova.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/KernelScenarioTest.php tests/Feature/Scenario/SchedulerCatchUpTest.php tests/Feature/Deploy/ComposeSchedulerTest.php && docker compose --env-file .env.example -f docker-compose.yml config -q && bash scripts/check-deploy-contract.sh`

**Documentação a atualizar neste commit:**
- `README.md` — "Deploy" e "Comandos Artisan": remover “scheduler entra na Fase 2”, documentar o serviço `scheduler`, catch-up e `RUN_MIGRATIONS=false`.
- `docs/TECHNICAL_DOCUMENTATION.md` §8, §9 e §16.16: converter as notas de alvo de Fase 2 (`DEC-07/DEC-20`) em scheduler/catch-up reais.
- `docs/deploy/README.md` §1, §3.3, §7 e §12: documentar `scheduler`, heartbeat, healthcheck e `RUN_MIGRATIONS=false`.
- `docs/SEGURANCA_DEPLOY.md` — "Migrações" e "Monitoramento e resposta": atualizar política de migração e scheduler.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §9.11: atualizar os containers finais.
- `docs/E2E_TESTS_DOCUMENTATION.md` §4.2/§5.2: converter as notas de alvo de Fase 2 (`DEC-21`) sobre `worker`/`scheduler`.
- `e2e/coverage.yaml`: atualizar nodeids de `CEN-KERNEL-005/006`.

**Definition of Done:** semestre vencido é fechado mesmo após indisponibilidade; nenhuma execução duplicada; scheduler existe no compose/entrypoint; produção não migra no boot.

---

## P0-C16 — Backup completo (banco + `storage/app` + `.env`), verificação e restauração

**Decisões atendidas:** `[DEC-10, TEC-01]`.

**Diagnóstico no código atual:**
- `scripts/backup-db.sh` cobre apenas o banco (`mysqldump`/`pg_dump`) e checksum; não inclui `storage/app` (PDFs de histórico e editais) nem `.env`.
- `scripts/restore-db.sh` restaura apenas banco; não valida PDFs após restore.
- `README`/`docs/deploy` descrevem backup completo como alvo, mas não há script.
- `BACKUP_DIR`/`BACKUP_RETENTION_DAYS` já existem em `.env.example:180-183`.
- `.env` real não deve ser versionado; o backup precisa de cópia segura/criptografada fora do servidor.

**Mudanças técnicas:**
1. Criar `scripts/backup-full.sh`: orquestra `backup-db.sh`, `tar.gz` de `storage/app` (excluindo `graphs` temporários se desejado), cópia de `.env` (se existir) e `manifest.json` com versão, commit, data, tamanhos e SHA-256 de cada artefato; `umask 077`; saída `${BACKUP_DIR}/<projeto>-<env>-<timestamp>/`.
2. Criar `scripts/restore-full.sh`: valida checksums, restaura banco via `restore-db.sh`, extrai `storage/app` e `.env` para destino seguro, abre um PDF de teste e executa `php artisan monitoria:health`.
3. `scripts/backup-db.sh`: manter compatível; adicionar `--only-db` e não imprimir senha.
4. `scripts/healthcheck.sh`: estender para validar banco/fila/storage no modo `--deep` (ou novo `monitoria:health`).
5. `docker-compose.yml`/`Makefile`: alvos `backup-full`/`restore-full`; documentar que o backup deve ser copiado para storage externo do IME.
6. `README`/`docs/deploy`: passos de teste semestral de restauração e RTO/RPO (4–8 h/24 h).

**Testes do commit:**
- Novo `tests/Feature/Deploy/BackupScriptTest.php` (shell/unit): executa `backup-full.sh` em ambiente fake com banco sqlite? Se inviável, teste de integração shell no CI: cria `storage/app/test.pdf`, roda com `BACKUP_DRY_RUN=1`, valida manifest/checksums; `restore-full.sh` em diretório temporário valida arquivo.
- Novo `scripts/tests/test_backup_full.sh` (se o projeto adotar shell tests) ou teste PHPUnit de composição de comando.
- Atualizar `scripts/check-deploy-contract.sh` para exigir `BACKUP_DIR`/`BACKUP_RETENTION_DAYS` e documentação.
- Comando: `bash scripts/tests/test_backup_full.sh && docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Deploy/BackupScriptTest.php`

**Documentação a atualizar neste commit:**
- `README.md` — "Deploy": documentar `backup-full`/`restore-full`, retenção e RTO/RPO.
- `docs/deploy/README.md` §8 e §12: converter a nota de alvo de Fase 2 (`DEC-10`) em backup completo e teste de restauração.
- `docs/SEGURANCA_DEPLOY.md` — "Backup e continuidade": documentar banco + `storage/app` + `.env`, checksums e cópia externa.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §9.11/§9.12: atualizar backup/restauração.
- `e2e/coverage.yaml`: sem alteração de cenários E2E.

**Definition of Done:** um único comando produz backup verificável de banco+arquivos+`.env`; restore valida checksums e abre PDF; o teste semestral é documentado; RTO/RPO explícitos.

---

# 5. PRIORIDADE P1 — Permissões, autonomia, integrações, privacidade, performance e qualidade

## P1-C01 — Matriz única de permissões, remoção do papel `Monitor` e proteção de endpoints internos

**Decisões atendidas:** `[DEC-11, TEC-08]`.

**Diagnóstico no código atual:**
- `RolesAndPermissionsSeeder` cria `Monitor` sem permissões (`:113`); `Presidente de Comissão` não recebe `Selecionar monitor`/`Preterir monitor` (`:115-124`); `Vice` só tem `visualizar todos inscritos`; `Membro` recebe seleção/preterição sem policy de departamento.
- `SelectionController@index` (`:41`) lista para Presidente, mas o `store` falha no Gate por falta de permissão.
- `UserController@index/edit/update` usa `editar usuario`; a checagem de Admin é parcial (`:106-113`) e não há auditoria de papéis.
- `User::booted()` (`:51-69`) só atribui `Administrador`; não revoga quando o codpes sai de `LOG_AS_ADMINISTRATOR`.
- `MonitorController` (`:10-26`) sem Gate/DTO; `routes/web.php:85-86` expõe `/monitor/*` a qualquer autenticado.
- `InstructorController@index` (`:34-55`) retorna JSON antes de `Gate::allows('visualizar docente')`.
- `SchoolClassController@electedTutors` (`:294-306`) só exige `registrar frequencia`; não valida vínculo do docente com a turma.
- `SchoolClassController@update` (`:185-212`) permite Docente `detach` de instrutores; `@store` não valida departamento.
- `FrequencyController@index` (`:26-32`) não libera Secretaria; `authorizeFrequency` (`:180-199`) não considera Secretaria/Admin.
- `EnrollmentController@update` (`:181-226`) permite aluno alterar `voluntario` após seleção.
- Form Requests de disparo/relatório/teste usam `numeric`/`required` sem `exists`/`email` (`TriggerSelectionsRequest`, `TriggerAttendanceRecordsRequest`, `TriggerSelfEvaluationsRequest`, `TriggerInstructorEvaluationsRequest`, `MakeReportRequest`, `TestMailTemplateRequest`).

**Mudanças técnicas:**
1. Criar `config/permissions.php` (ou `app/Support/PermissionMatrix.php`) como fonte única: papéis × permissões × escopo (`global`, `departamento`, `proprio`). `RolesAndPermissionsSeeder` passa a iterar essa matriz.
2. Remover o papel `Monitor` do seeder e de qualquer `Role::firstOrCreate`; adicionar migration de limpeza que remove `model_has_roles`/`roles` do papel morto.
3. Conceder ao Presidente `Selecionar monitor`/`Preterir monitor`/`visualizar todos inscritos`/relatórios/avaliações; Vice mantém visão global sem selecionar; Membro seleciona apenas no próprio departamento.
4. Criar `DepartmentScope`/`SelectionAuthorization` para validar `schoolclass.department_id === instructor.department_id` em `store`, `destroy` e `selectUnenrolled`.
5. Secretaria/Admin:
   - acesso efetivo à tela de frequência (`FrequencyController@index`, `confirm`, `update`);
   - exclusividade para alterar `voluntario` após seleção; aluno só antes de `Aguardando/Ativo`;
   - papel Admin continua exclusivo do Administrador.
6. `User::syncAdministratorRole()`: adiciona/remove `Administrador` conforme `LOG_AS_ADMINISTRATOR`, com auditoria; não remover em falha de Replicado.
7. `MonitorController`: Gate `visualizar monitor de fila` (Admin/Secretaria) antes de consultar; resposta DTO `{id,name,progress,status,failed}` sem `data`/stack.
8. `InstructorController@index` JSON: Gate antes de qualquer retorno; retornar apenas `codpes`,`nompes`.
9. `electedTutors`: `SchoolClass::findOrFail` + `isInstructor(Auth::user()->codpes)` ou Gate global; 403/404 coerentes.
10. `SchoolClassPolicy@update`: Docente não pode alterar `instrutores` nem criar/editar turma fora do próprio departamento; Secretaria/Admin mantêm.
11. `UserController@update`: envolver em transação; validar papéis com `exists`; auditar `rolesChanged`.
12. Requests: `exists` para ids de turma/frequência/seleção/relatório, `email` para teste, `exists` para `mailtemplate_id`; respostas JSON padronizadas (422/403/404).

**Testes do commit:**
- Novo `tests/Feature/Security/PermissionMatrixTest.php`: matriz completa (todas as combinações relevantes) e ausência do papel `Monitor`.
- Novo `tests/Feature/Security/InternalEndpointsSecurityTest.php`: `/monitor/*` 403 para aluno/docente, 200 e DTO mínimo para Secretaria; `/instructors?codpes=` 403 antes de consultar; `electedTutors` de turma alheia 403.
- Atualizar `AuthorizationMatrixTest`, `SelectionScenarioTest::test_cen_selection_002/003/008/013`, `FrequencyScenarioTest::test_cen_frequency_002`, `SchoolClassScenarioTest`, `UserScenarioTest` (LOG_AS_ADMINISTRATOR revogação), `EmailControllerScenarioTest`/`MailTemplateScenarioTest` (validação de ids/e-mail).
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/PermissionMatrixTest.php tests/Feature/Security/InternalEndpointsSecurityTest.php tests/Feature/Security/AuthorizationMatrixTest.php tests/Feature/Scenario/UserScenarioTest.php tests/Feature/Scenario/SelectionScenarioTest.php tests/Feature/Scenario/FrequencyScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §2.1–§2.3, §6.19 e §15: converter as notas de alvo de Fase 2 (`DEC-11`) em matriz única de permissões e remoção do papel `Monitor`.
- `docs/TECHNICAL_DOCUMENTATION.md` §6.3/§6.16: documentar Gate antes de JSON e DTO mínimo.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §8, §9, §10 e §16: atualizar `CEN-USER-009` e cenários de autorização.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar jornadas de permissão.
- `e2e/coverage.yaml`: atualizar nodeids e descrição dos cenários de permissão.

**Definition of Done:** menu, seeder, policies e controllers obedecem à mesma matriz; `Monitor` não existe; endpoints internos exigem Gate e retornam DTO mínimo; Docente não altera instrutores/cria turma fora do departamento; Secretaria frequenta com auditoria.

---

## P1-C02 — Autonomia da Secretaria para editar/transferir/excluir solicitações e sincronizar frequência com os docentes atuais

**Decisões atendidas:** `[DEC-12B, DEC-11, DEC-05]`.

**Diagnóstico no código atual:**
- `RequisitionController@index` (`:27-51`) exige `Docente` e lista apenas turmas do docente; Secretaria/Admin não têm tela de gestão.
- `edit`/`update` (`:141-211`) usam `$this->authorize('update', $requisition)`; `RequisitionPolicy@update` (`:12-21`) só permite Admin ou docente dono; Secretaria não edita.
- `destroy` (`:219-222`) é stub; não há transferência de docente responsável.
- `FrequencyController@index` (`:46-50`) filtra por `whereHas("requisition.instructor")`; após troca de carga didática, o novo docente não vê a frequência e recebe “Você não ministra esta disciplina” no `show` (`:89-94`).
- `EmailController` e `ScheduledTasks` usam `requisition.instructor` para destinatários (ver `P1-C04`).
- Não há auditoria de edição/exclusão de solicitação.

**Mudanças técnicas:**
1. Criar `RequisitionManagementService` com `update`, `transferInstructor`, `delete`:
   - autorização Secretaria/Admin (Gate `editar solicitação de monitor` + `gerenciar solicitação`);
   - edição de `requested_number`, `priority`, `activities`, `recommendations`, `scholarships`, `comments`;
   - transferência altera `instructor_id` para docente do mesmo departamento/curso, mantendo vínculo com a turma;
   - exclusão permitida apenas sem `selections` (qualquer estado); se houver monitoria, bloquear e orientar `Preterir`/`Desligar`;
   - tudo em `DB::transaction` + `AuditLogger`.
2. `RequisitionController@index`: Secretaria/Admin veem todas as solicitações do período selecionado; Docente vê apenas as próprias; Membro vê o próprio departamento.
3. Views `requisitions/index.blade.php` e `edit.blade.php`: coluna “Gerenciar” para Secretaria/Admin, modal de transferência e exclusão com impacto.
4. `FrequencyController@index`: trocar `whereHas('requisition.instructor')` por `whereHas('schoolclass.instructors', fn($q) => $q->where('codpes', Auth::user()->codpes))`.
5. `FrequencyController@show/authorizeFrequency`: manter `isInstructor`, que já consulta `schoolclass->instructors` (`SchoolClass.php:147-154`); garantir que a lista de docentes seja a atual, não a da requisição.
6. `SchoolClassController@update`: Secretaria/Admin podem alterar instrutores; sincronização do Replicado é aditiva (`P1-C08`).
7. E-mails de frequência/avaliação passam a usar todos os docentes da turma no `P1-C04`; neste commit, corrigir apenas a autorização/listagem.

**Testes do commit:**
- Atualizar `RequisitionScenarioTest` com cenários de Secretaria editando/transferindo/excluindo; Docente não transfere; exclusão bloqueada com seleção.
- Atualizar `FrequencyScenarioTest::test_cen_frequency_001/004` para docente novo após troca de instrutor.
- Novo `tests/Feature/Scenario/SecretaryRequisitionManagementTest.php`: transferência, edição, exclusão vazia, auditoria e preservação de histórico.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/SecretaryRequisitionManagementTest.php tests/Feature/Scenario/RequisitionScenarioTest.php tests/Feature/Scenario/FrequencyScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §6.4, §6.9, §7.3 e §15: converter as notas de alvo de Fase 2 (`DEC-12B/DEC-05`) em autonomia da Secretaria e sincronização com docentes atuais.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §5 e §9: atualizar `CEN-REQUISITION-*` e `CEN-FREQUENCY-001/004`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a jornada de gestão de solicitações.
- `e2e/coverage.yaml`: atualizar nodeids de solicitação/frequência.

**Definition of Done:** Secretaria/Admin resolvem troca de docente pela interface, com auditoria; exclusão de solicitação com histórico é bloqueada; frequência funciona para todos os docentes atuais da turma, sem erro “Você não ministra esta disciplina”.

---

## P1-C03 — Adaptador central do Replicado, cache curto, tolerância a quedas, vínculo mais recente, nome social e `codpes` único

**Decisões atendidas:** `[DEC-12, DEC-19, TEC-10]`.

**Diagnóstico no código atual:**
- SQL do Replicado espalhado em `Student` (`:115-231`), `Instructor` (`:93-191`), `SchoolClass` (`:156-344`), `Department` (`:25-72`), `User` (`:91-116`), `Course` (`:33-91`); sem timeout/cache/DTO.
- `User::syncVinculoRoles()` (`:71-89`) remove papéis quando a consulta volta vazia; uma queda do Replicado pode rebaixar todos.
- `getVinculosFromReplicadoByCodpes` (`:91-116`) considera apenas vínculos sem `dtafimvin` e não escolhe o mais recente/ativo; não trata matrícula restabelecida, pós-graduação e ex-aluno docente de forma explícita.
- `Student::getFromReplicadoByCodpes`/`Instructor::...` usam `nompes` (civil), sem priorizar nome social.
- `users.codpes` não é único; `students`/`instructors` têm `unique(codpes, nompes)`, duplicando ao mudar nome.
- `MainController@index` (`:14-23`) cria `Student`/`Instructor` por `codpes` sem `updateOrCreate` de nome.
- `Student::getSexo`/`Instructor::getSexo` fazem SQL direto e são usados em atestados/views (serão removidos no `P1-C07`).

**Mudanças técnicas:**
1. Criar `app/Services/Replicado/ReplicadoService.php` e DTOs (`PessoaData`, `VinculoData`, `TurmaData`), com:
   - `timeout` configurável (`REPLICADO_TIMEOUT`, default 5s) e retry curto;
   - `Cache::remember` por 5–15 min para listagens/atests;
   - `try/catch` retornando `ReplicadoResult` (`ok`, `unavailable`, `not_found`) sem `die()`/`exit`.
2. Migrar todas as consultas de `Student`/`Instructor`/`SchoolClass`/`Department`/`Course`/`User` para o serviço; manter métodos públicos dos models como fachada para não quebrar chamadas.
3. `User::syncVinculoRoles()`:
   - se `unavailable`, manter papéis e registrar warning;
   - se `ok`, escolher o vínculo **mais recente/ativo** (graduação, pós-graduação, servidor docente, matrícula restabelecida);
   - nunca remover papel por resultado vazio quando a consulta falhou.
4. Adicionar `nome_social` (`nome_social` nullable) em `students`, `instructors` e `users`; preencher via Replicado; criar accessor `nome_exibicao` (`nome_social ?: nompes/name`) e substituir exibições em telas/listas/e-mails/atestados.
5. `codpes` único:
   - migration de deduplicação (mesclar registros por `codpes`, mantendo o mais recente e migrando FKs);
   - unique em `users.codpes`, `students.codpes`, `instructors.codpes`;
   - `MainController` e jobs usam `updateOrCreate(['codpes'], ['nompes'=>..., 'nome_social'=>..., 'codema'=>...])`.
6. Criar `tests/TestHelpers/ReplicadoStubs` com modos `ok`, `unavailable`, `not_found`, `vinculo_recente`, `nome_social`; manter `FakeReplicadoDb` para E2E (`P2-C02`).
7. `config/services.php`/`config/replicado.php` com host/porta/timeout/cache; remover SQL direto dos models.

**Testes do commit:**
- Atualizar `ReplicadoScenarioTest` para o adaptador e os novos modos.
- Novo `tests/Feature/Scenario/ReplicadoResilienceTest.php`: queda não remove papéis; vínculo mais recente vence; nome social prevalece; ex-aluno docente atualiza papel.
- Novo `tests/Feature/Scenario/UniqueCodpesTest.php`: criar pessoa com mesmo codpes e nome novo atualiza o registro, não duplica; unique no banco.
- Atualizar `UserScenarioTest`, `StudentSchoolRecordScenarioTest`, `InstructorScenarioTest`, `MainController` (login cria/atualiza).
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/ReplicadoResilienceTest.php tests/Feature/Scenario/UniqueCodpesTest.php tests/Feature/Scenario/ReplicadoScenarioTest.php tests/Feature/Scenario/UserScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §13, §2.3, §4.1/§4.5/§4.10: converter as notas de alvo de Fase 2 (`DEC-12/TEC-09/TEC-12`) no adaptador do Replicado, vínculo recente, nome social e `codpes` único.
- `docs/deploy/README.md` §3.3: documentar `REPLICADO_TIMEOUT`/cache e tolerância a quedas.
- `docs/SEGURANCA_DEPLOY.md` — "Monitoramento e resposta": documentar fallback do Replicado sem revogar papéis.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §22: atualizar os cenários de Replicado.
- `e2e/coverage.yaml`: atualizar descrição dos cenários que dependem do Replicado fake.

**Definition of Done:** uma única porta de acesso ao Replicado; indisponibilidade não revoga papéis; vínculo recente e nome social corretos; `codpes` único em users/students/instructors; nenhuma duplicação por mudança de nome.

---

## P1-C04 — Caixa de saída de e-mails, fila em lote, envio a todos os docentes da turma e validação de modelos

**Decisões atendidas:** `[DEC-13, TEC-05, TEC-10]`.

**Diagnóstico no código atual:**
- `NotifyInstructorAboutAttendanceRecord`, `NotifyInstructorAboutEvaluation` e `NotifyStudentAboutSelfEvaluation` não implementam `ShouldQueue`; os demais sim.
- Não existe tabela/tela de histórico de envios; `MailTemplateController` só dispara e retorna flash.
- Disparos usam `requisition.instructor` (`EmailController.php:194-201,227,279`; `ScheduledTasks.php:101,111,139`), não todos os docentes atuais da turma.
- `MailTemplateController@test` (`:255-264`) usa `NotifyStudentAboutSelfEvaluation` no ramo `NotifyInstructorAboutEvaluation`.
- `MailTemplateContext` lê `$student->sexpes` (`:97`) e `$selection->voluntario` (`:119`), atributos inexistentes.
- `activate`/`deactivate` são `GET` (`routes/web.php:112-113`; `mailtemplates/index.blade.php` links).
- Unicidade de modelo ativo só é checada para `Manual` no controller (`:135-141,176-182`); não há regra geral por `mail_class`+frequência.
- Placeholders não são validados no salvamento; `MailTemplateSyntax` só valida em runtime/render.
- Agendamento mensal dia 31 não é ajustado para meses curtos (`ScheduledTasks.php:42-45`).

**Mudanças técnicas:**
1. Implementar `ShouldQueue` + `afterCommit` nos três mailables restantes; definir `$tries`, `$backoff` e `$timeout` em cada um.
2. Criar `mail_outbox`:
   - `id`, `mail_class`, `template_id`, `recipient_email`, `recipient_type/id`, `subject`, `status` (`pendente`,`enviado`,`erro`), `error`, `message_id`, `sent_at`, `attempts`, timestamps;
   - `MailOutboxService::record/queue/send` e listener de `MessageSent`/`MessageFailed` para atualizar status.
3. Criar tela `emails/outbox.blade.php` (Secretaria/Admin) com filtros por status/tipo/período, reenvio apenas de `erro` e modal de confirmação com total de destinatários.
4. Todos os disparos usam `schoolclass->instructors` (docentes atuais) e somente seleções `Ativo` para frequência/avaliação; falha de um destinatário não interrompe o lote.
5. `MailTemplateController@test` corrige a classe no ramo de avaliação do docente; usa `MailTemplateContext` com atributos válidos.
6. `MailTemplateContext`: remover `$student->sexpes` e `$selection->voluntario`; derivar `voluntario` de `$selection->enrollment`, `sexo` só se o template pedir e via accessor seguro (`P1-C07` remove a consulta de sexo).
7. `activate`/`deactivate`: rotas `PATCH /mailtemplates/{mailtemplate}/activate|deactivate`; views usam formulário `@csrf @method('PATCH')`; manter redirecionamento.
8. Validação de modelo:
   - `Store/UpdateMailTemplateRequest` validam placeholders contra catálogo `MailTemplateCatalog` por `mail_class` (regex `{{\s*\$?[\w.>]+\s*}}`/`{!! !!}`);
   - unique de ativo por `mail_class`+`sending_frequency` (não apenas Manual);
   - `sending_date` mensal: se dia > último dia do mês, ajustar no envio (não no cadastro) e documentar.
9. `ScheduledTasks::sendEmail` usa `MailOutboxService` e envia a todos os docentes atuais; `NotifyInstructorAboutAttendanceRecord` valida monitoria `Ativo` (já faz) e não envia para `Desligado/Recusado/Aguardando`.
10. `NotifyInstructorAboutSelectAssistant`/`NotifySelectStudent` passam a ser disparados apenas para `Ativo` (pós-confirmação), conforme `P0-C11`.

**Testes do commit:**
- Atualizar `EmailControllerScenarioTest` para múltiplos docentes e `Ativo`; `MailTemplateScenarioTest` para placeholders/unique/`PATCH`; `KernelScenarioTest` para dia 31.
- Novo `tests/Feature/Scenario/MailOutboxScenarioTest.php`: status `enviado/erro`, reenvio só de falhas, sem duplicar, DTO mínimo.
- Novo `tests/Feature/Scenario/MailRecipientsTest.php`: todos os docentes da turma recebem; turma sem `Ativo` não recebe; falha isolada não interrompe lote.
- Atualizar E2E `test_emails.py`/`test_mailtemplates.py` para `PATCH` e outbox.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/MailOutboxScenarioTest.php tests/Feature/Scenario/MailRecipientsTest.php tests/Feature/Scenario/EmailControllerScenarioTest.php tests/Feature/Scenario/MailTemplateScenarioTest.php && bash scripts/run_e2e.sh tests/test_emails.py tests/test_mailtemplates.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §11, §6.12, §6.15 e §8: converter as notas de alvo de Fase 2 (`DEC-13`) em outbox, fila em lote e envio a todos os docentes.
- `docs/TECHNICAL_DOCUMENTATION.md` §14: registrar validação de placeholders/unique de modelos.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §14 e §15: atualizar `CEN-MAILTEMPLATE-*`/`CEN-EMAIL-*`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §12.1: atualizar o fluxo de e-mail/outbox.
- `docs/deploy/README.md` §3.3: documentar fila/outbox e limites de envio.
- `e2e/coverage.yaml`: atualizar nodeids de `test_emails.py`/`test_mailtemplates.py`.

**Definition of Done:** todos os mailables são enfileirados; todo envio tem histórico e reenvio seletivo; todos os docentes atuais recebem; modelos inválidos/duplicados são rejeitados; `activate/deactivate` são mutações `PATCH`; agendamento de dia 31 é seguro.

---

## P1-C05 — Links assinados temporários, uso único na avaliação, `throttle` e proteção contra open redirect

**Decisões atendidas:** `[DEC-14, TEC-05]`.

**Diagnóstico no código atual:**
- `frequencies.show/confirm/update` são assinados, mas sem `throttle` (`routes/web.php:42-44`).
- `selfevaluations.create/store` e `instructorevaluations.create/store` são públicos (`routes/web.php:46-49`), mas o `store` **não** verifica assinatura, janela ou estado; confia em `selection_hash` (`SelfEvaluationController.php:109-121`; `InstructorEvaluationController.php:111-123`).
- `create` valida assinatura/janela, mas `store` pode ser chamado direto.
- Após submissão, o link público continua abrindo o formulário (`create` não verifica avaliação existente).
- `redirect` do login SenhaÚnica não é validado como caminho interno (não há middleware/rule no projeto).
- `throttle` existe em `/csp-report`, `/reports/external`, `/students` e no grupo autenticado, mas não nas rotas públicas de avaliação/frequência.

**Mudanças técnicas:**
1. Migrar todos os links públicos para `URL::temporarySignedRoute` com expiração:
   - frequência: fim do mês/ciclo (ex.: último dia do mês às 23:59:59);
   - autoavaliação/avaliação do docente: `end_date_evaluations` do termo.
2. Aplicar `throttle:public-evaluation` (ex.: 10/min por IP+selection) e `throttle:public-frequency` (ex.: 20/min) nas rotas públicas.
3. `store` de ambas as avaliações:
   - exigir `hasValidSignature()` quando sem login;
   - validar `schoolterm->isInEvaluationPeriod()` e `selection->sitatl === Ativo`;
   - validar que `selection_hash` corresponde ao payload assinado (não apenas `Hash::check` do array atual, que muda);
   - usar `DB::transaction` + `AuditLogger`.
4. Uso único:
   - adicionar `evaluation_token`/`submitted_at` (ou usar `self_evaluations.created_at`/`instructor_evaluations.created_at`);
   - `create` público redireciona com aviso se já existe avaliação; edição posterior somente com login do titular/docente.
5. `SafeRedirect`:
   - criar `app/Rules/InternalRedirect.php` e middleware/aplicar no callback SenhaÚnica: aceitar apenas `redirect` relativo (`/...`), rejeitar `//`, `http(s)://`, `\`, `javascript:`.
   - testar `redirect=/users` (ok), `redirect=https://evil` (bloqueado), `redirect=//evil` (bloqueado), `redirect=/%2F%2Fevil` (bloqueado).
6. Ajustar `SelfEvaluationController@create/InstructorEvaluationController@create` para `temporarySignedRoute` e mensagem de expiração.
7. `confirm.blade.php`/`show.blade.php` usam URLs temporárias; `EmailController`/`ScheduledTasks` geram com expiração.

**Testes do commit:**
- Atualizar `SelfEvaluationScenarioTest`, `InstructorEvaluationScenarioTest`, `FrequencyScenarioTest` para URLs temporárias e `store` sem assinatura (403).
- Novo `tests/Feature/Security/PublicLinkSecurityTest.php`: assinatura expirada, janela fechada, status inelegível, uso único, throttle 429, open redirect.
- Atualizar E2E `test_evaluations.py`/`test_frequencies.py` para os links temporários.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/PublicLinkSecurityTest.php tests/Feature/Scenario/SelfEvaluationScenarioTest.php tests/Feature/Scenario/InstructorEvaluationScenarioTest.php tests/Feature/Scenario/FrequencyScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §11.3, §6.13, §6.14 e §15: converter as notas de alvo de Fase 2 (`DEC-14/TEC-05`) em links temporários, uso único, `throttle` e redirect interno.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §9, §12 e §13: atualizar os cenários de avaliação/frequência.
- `docs/E2E_TESTS_DOCUMENTATION.md` §12.3: atualizar links assinados.
- `docs/SEGURANCA_DEPLOY.md` — "Modelo": documentar expiração/uso único/`throttle`.
- `e2e/coverage.yaml`: atualizar nodeids de `test_evaluations.py`/`test_frequencies.py`.

**Definition of Done:** links expiram, são revalidados no `store`, não podem ser reutilizados após submissão e têm `throttle`; login não redireciona para fora do sistema.

---

## P1-C06 — Serviço de relatórios, cache de PDF por semestre, isolamento de gráficos Python e contrato `/reports/external`

**Decisões atendidas:** `[DEC-15, DEC-19, TEC-10, TEC-12]`.

**Diagnóstico no código atual:**
- `reports/latex.blade.php` e `latex-external.blade.php` executam queries Eloquent dentro do LaTeX (ex.: `$schoolterm->schoolclasses()->whereHas(...)`, `App\Models\Selection::...`, `Student::whereHas`).
- `ReportController@make` (`:26-48`) e `external` (`:50-116`) chamam `generateGraphs` sem cache/lock; `create_graphs.py` grava em `storage/app/graphs/` compartilhado.
- `create_graphs.py` não trata `courses` vazio; nomes de arquivos podem colidir (`monitorias_por_departamento.jpg`, `monitorias_pie_...`).
- `external` aceita token na URL (`:52`) e usa `where('period','like',...)` (`:84-86`); retorna `status:true` no sucesso (correto), mas não valida `ano`/`periodo` estritamente.
- Não há invalidação de cache ao alterar monitoria/curso.

**Mudanças técnicas:**
1. Criar `ReportService` com DTO `ReportData` (totais por departamento, monitores, cursos, alunos) e métodos `forTerm(SchoolTerm)`; extrair **todas** as queries das duas views.
2. Views `latex.blade.php`/`latex-external.blade.php` passam a receber apenas `$data` (arrays/objetos simples) e usar `@foreach`/variáveis; nenhuma chamada Eloquent/DB no template.
3. Criar `ReportPdfCache`:
   - chave `report:{term_id}:{hash}`; hash de `updated_at` de `school_terms`, `school_classes`, `selections`, `courses` do termo;
   - `Cache::lock("report:pdf:$termId", 120)` para evitar geração concorrente;
   - armazenar PDF em `storage/app/reports/{term_id}.pdf` + `.sha256`; invalidar em `Selection`/`Course`/`SchoolClass` saved/deleted via observer.
4. `ReportController@make` entrega cache se válido; caso contrário gera com lock e salva.
5. Isolar Python:
   - `ReportGraphService` cria diretório temporário único (`storage/app/graphs/{run_id}`), passa `--output-dir` ao script, copia/renomeia para o diretório do termo e limpa em `finally`;
   - `create_graphs.py`: se `courses` vazio, gerar legenda “Sem dados” em vez de `groupby`/pie vazio; nomes com `st_id`; `--output-dir` validado; sem shell.
6. `/reports/external`:
   - validação estrita `ano` (`integer`, 1900–2100), `periodo` (`in:1,2`), `SchoolTerm::where(['year'=>$ano,'period'=>$periodo])`;
   - transição para **somente** `Authorization: Bearer` quando feature flag `REPORT_EXTERNAL_BEARER_ONLY=true`; token na URL só durante janela de compatibilidade e com log de depreciação;
   - respostas 401/422/404/500 com `status:false` e mensagem, sem stack.
7. `MakeReportRequest`: `periodoId` com `exists:school_terms,id`.

**Testes do commit:**
- Atualizar `ReportScenarioTest`/`ReportGenerationTest`/E2E `test_reports.py` para cache/lock, validação estrita e Bearer.
- Novo `tests/Feature/Scenario/ReportServiceTest.php`: dados iguais aos da view anterior; consultas fora do template (assert que a view não chama DB é difícil; testar que `ReportService` é a única fonte e que render com dados não dispara query via `DB::listen`).
- Novo `tests/Feature/Scenario/ReportCacheTest.php`: segundo download não roda Python; alteração em `Selection` invalida; lock impede concorrência (simular com `Cache::lock`).
- Novo `tests/Unit/CreateGraphsTest.php`/shell: `courses` vazio não quebra; arquivos isolados.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/ReportServiceTest.php tests/Feature/Scenario/ReportCacheTest.php tests/Feature/Security/ReportGenerationTest.php tests/Feature/Scenario/ReportScenarioTest.php && bash scripts/run_e2e.sh tests/test_reports.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §12, §6.18, §5.2 e §14: converter as notas de alvo de Fase 2 (`DEC-15/DEC-23`) em `ReportService`, cache/lock e contrato Bearer.
- `docs/deploy/README.md` §3.3: documentar `REPORT_EXTERNAL_BEARER_ONLY` e `periodoId`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §17: atualizar `CEN-REPORT-*`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a jornada de relatórios.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: registrar a mitigação do token na URL.
- `e2e/coverage.yaml`: atualizar nodeids de `test_reports.py`.

**Definition of Done:** views LaTeX sem queries; PDF cacheado com lock e invalidação; Python isolado e tolerante a `courses` vazio; `/reports/external` estrito e migrando para Bearer.

---

## P1-C07 — Privacidade, minimização nas telas, coordenação configurável, aviso LGPD e cabeçalhos

**Decisões atendidas:** `[DEC-16, DEC-17, TEC-06, TEC-10]`.

**Diagnóstico no código atual:**
- `EnrollmentController@showAll` (`:273-300`) lista todos os alunos de todos os departamentos; não filtra Membro.
- `enrollments/showAll.blade.php:121` exibe telefone (`getTelefonesFromReplicado`).
- `getSexo()` usado em `certificates/index.blade.php:62`, `selections/enrollments.blade.php:122`, `TutorController.php:112,133`, `certificates/*.blade.php:47`; consulta `sexpes` em `Student.php:189-206` e `Instructor.php:93-110`.
- `reports/latex.blade.php:256,302,349,396` expõe e-mails na listagem nominal impressa.
- `ZaraSignature.png` sem uso; coordenação fixa em `completed/ongoing.blade.php:63-64`.
- Não há página/rodapé de Aviso de Privacidade; não há aviso nos 5 campos de texto livre.
- `SecurityHeaders` (`:17-43`) não define `Permissions-Policy` nem `Cache-Control: no-store`.
- `CspReportController@buildUrl` (`:56-81`) reinclui `user:pass@` na URL.
- `bootstrap/app.php:12-22` usa `TRUSTED_PROXIES` default amplo (`10/8`, `172.16/12`, `192.168/16`); `docs` exige restringir ao NPM.
- `config/certificate.php` não tem coordenação.

**Mudanças técnicas:**
1. `EnrollmentController@showAll`: se `Membro Comissão` (e não Presidente/Vice/Secretaria/Admin), filtrar `enrollments` por `schoolclass.department_id` do instrutor do usuário; Presidente/Vice/Secretaria/Admin continuam globais.
2. `SchoolRecordController@download`: Membro só baixa histórico de aluno inscrito em disciplina do próprio departamento.
3. Remover telefone de `showAll.blade.php` e `Student::getTelefonesFromReplicado` (ou deixar método morto? remover uso e método).
4. Remover `getSexo`/`sexpes` de models, `MailTemplateContext`, views e mensagens; adotar redação neutra (“monitor(a)”, “aluno(a)-monitor(a)” ou “pessoa monitora”).
5. Adicionar aviso “Evite inserir dados médicos ou informações pessoais sensíveis” nos 5 campos livres: `enrollments.observacoes`, `requisitions.comments`, `self_evaluations.comments`, `self_evaluations.secondary_activity`, `instructor_evaluations.comments`.
6. Remover e-mails da listagem impressa em `latex.blade.php` (manter nome/curso); `latex-external` conforme contrato externo.
7. Remover `storage/app/images/ZaraSignature.png`; `config/certificate.php` ganha `coordination_name`/`coordination_role`; views usam config.
8. Criar `resources/views/privacy.blade.php` e rota `GET /privacidade`; rodapé/inscrição com link; texto cobre finalidade, acesso, cookies essenciais, retenção (`DEC-05`), retificação via Júpiter/Secretaria e canal `monitoria@ime.usp.br`.
9. `CspReportController`: não montar `user:pass@`; manter apenas scheme/host/port/path.
10. `SecurityHeaders`: `Permissions-Policy: camera=(), microphone=(), geolocation=()`; `Cache-Control: no-store` em respostas autenticadas com dados pessoais e em `/certificates`, `/enrollments`, `/users`, `/reports`.
11. `bootstrap/app.php`: default `TRUSTED_PROXIES` restrito ao loopback; produção deve definir IP/CIDR do NPM; documentar **neste commit** em `docs/deploy/README.md`/`docs/SEGURANCA_DEPLOY.md` (o `P2-C03` apenas confere).

**Testes do commit:**
- Atualizar `CspReportTest` (sem userinfo) e `SecurityHeadersTest` (`Permissions-Policy`, `no-store`).
- Novo `tests/Feature/Security/PrivacyMinimizationTest.php`: Membro vê apenas próprio departamento; telefone/e-mail não aparecem; aviso presente; `getSexo`/`sexpes` não é chamado (mock).
- Atualizar `EnrollmentScenarioTest::test_cen_enrollment_015/016`.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/PrivacyMinimizationTest.php tests/Feature/Security/SecurityHeadersTest.php tests/Feature/Security/CspReportTest.php tests/Feature/Scenario/EnrollmentScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §5.2, §6.6, §6.11, §6.16, §11 e §15: converter as notas de alvo de Fase 2 (`DEC-11/DEC-16`) em minimização, remoção de telefone/sexo/e-mail, coordenação configurável e aviso LGPD.
- `docs/deploy/README.md` §5 e `docs/SEGURANCA_DEPLOY.md` — "Proxy reverso"/"Variáveis mínimas": documentar `TRUSTED_PROXIES` restrito ao NPM e cabeçalhos.
- `docs/SEGREDOS_ROTACAO.md`: revisar dados pessoais em logs/URLs.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: marcar SEC-03 (exposição de dados) como mitigado.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §4, §7 e §11: atualizar cenários de privacidade.
- `e2e/coverage.yaml`: atualizar nodeids de privacidade.

**Definition of Done:** Membro só vê o próprio departamento; telefone/sexo/e-mails removidos onde exigido; aviso LGPD publicado; coordenação configurável; cabeçalhos e proxy endurecidos.

---

## P1-C08 — Performance, índices, fim de N+1, paginação com busca no servidor e importação aditiva

**Decisões atendidas:** `[DEC-18, TEC-10, TEC-12]`.

**Diagnóstico no código atual:**
- Sem paginação no servidor: `SelectionController@enrollments` (`:212-243`), `TutorController@index` (`:38-59`), `EnrollmentController@showAll` (`:296-299`), `CertificateController@index` (`:49-55`), `UserController@index` (`:28-33`), `InstructorController@index` (`:57-61`).
- N+1: `SelectionController@enrollments` chama `hasSelectionInOpenSchoolTerm`, `recommendations()`, `schoolclass->requisition` dentro de `sort` (`:221-241`); `SchoolTerm::getTutorsCourses` (`:151-162`) faz `courses()` por tutor; views de frequência/tutores fazem `frequencies()->where(...)->exists()` por célula (`frequencies/index.blade.php:50-51`, `tutors/index.blade.php:130-131`).
- `SchoolTerm::getOpenSchoolTerm()` chamado repetidamente em uma request.
- `ProcessGetSchoolClassesFromReplicado`:
  - não é `ShouldBeUnique`;
  - `$schoolclass->instructors()->detach()` (`:60-69`) remove vínculos manuais;
  - `$n*80/$t` (`:76`) divide por zero quando `$turmas` vazio;
  - `SchoolClassController@import` (`:241-264`) alterna síncrono/fila por env, mas o padrão normativo é sempre fila.
- `docker/php/php.ini` tem `memory_limit=256M`, mas não há pool PHP-FPM versionado/dimensionado.

**Mudanças técnicas:**
1. Migration de índices:
   - `courses(student_id, schoolterm_id)`, `courses(schoolterm_id)`;
   - `self_evaluations(selection_id)`, `instructor_evaluations(selection_id)`;
   - pivôs `instructor_school_class(school_class_id, instructor_id)`, `class_schedule_school_class(school_class_id, class_schedule_id)`;
   - `users(codpes)`, `users(name)`;
   - `queue_monitor(name)` e `queue_monitor(progress)`;
   - `frequencies(school_term_id, month, registered)`, `frequencies(school_class_id, student_id, month)`.
2. Criar `CurrentTermResolver` memoizado por request (`once()`/container singleton), substituindo múltiplas chamadas em controllers/views.
3. Eliminar N+1:
   - `SelectionController@enrollments`: `with(['student','schoolclass.requisition.recommendations','selection'])`, `withCount`, ordenar em SQL (não em `sort()`);
   - `TutorController@index`: `with('student','schoolclass.schoolterm','enrollment')`, `withCount` de frequências;
   - views de frequência/tutores: `with(['student.frequencies' => fn($q)=>whereIn(...)])` ou map pré-calculado no controller.
4. Paginação + busca no servidor:
   - criar `app/Http/Requests/Search*Request` com `q`, `periodoId`, `page`, `per_page` (máx. 100);
   - controllers retornam `LengthAwarePaginator`; views exibem `links()` e campo de busca;
   - aplica a inscritos, monitores, turmas, frequências, atestados, usuários e docentes.
5. `docker/php-fpm/www.conf` versionado (pool `www`, `pm=dynamic`, `pm.max_children` configurável) e `Dockerfile` copia; documentar dimensionamento no `docs/deploy`.
6. Importação de turmas:
   - `SchoolClassController@import` sempre `ProcessGetSchoolClassesFromReplicado::dispatch($schoolTerm)` (remover branch síncrona);
   - job `implements ShouldBeUnique` (`uniqueId` por `school_term_id`), `$tries=1`, `$timeout=3600`;
   - instrutores: `syncWithoutDetaching`/`attach` apenas dos que faltam, sem `detach`; preservar vínculos manuais;
   - `$t=count($turmas)`; se 0, `queueProgress(100)` e retorno; divisão protegida;
   - `failed()` grava erro claro acessível na tela (`queue_monitor`/`failed_jobs`), sem “0% travado”.
7. `IS_SUPERVISOR_CONFIG` deixa de decidir síncrono/fila; pode permanecer apenas para telemetria.

**Testes do commit:**
- Novo `tests/Feature/Scenario/QueryBudgetTest.php` com `DB::listen`/`DB::enableQueryLog` para listagens principais (limite de queries).
- Novo `tests/Feature/Scenario/PaginationSearchTest.php`: busca no servidor encontra registros fora da página 1; filtros combinados.
- Atualizar `SchoolClassScenarioTest::test_cen_schoolclass_008/009` (sempre fila) e `JobScenarioTest::test_cen_job_001/002` (unique, aditivo, zero turmas).
- Novo `tests/Feature/Scenario/ImportAdditiveTest.php`: docente manual preservado; turma vazia não divide por zero; erro visível.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Scenario/QueryBudgetTest.php tests/Feature/Scenario/PaginationSearchTest.php tests/Feature/Scenario/ImportAdditiveTest.php tests/Feature/Scenario/SchoolClassScenarioTest.php tests/Feature/Scenario/JobScenarioTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §5.2, §9.1 e §16.2/§16.5: converter as notas de alvo de Fase 2 (`DEC-18`) em paginação, índices e importação aditiva.
- `README.md` — "Importação de turmas pela tela": converter a nota de alvo de Fase 2 (`DEC-18/TEC-09`) em importação sempre em fila.
- `docs/deploy/README.md` §1 e §3.3: documentar dimensionamento do PHP-FPM e índices.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §3 e §19: atualizar `CEN-SCHOOLCLASS-008/009` e `CEN-JOB-001/002`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §5.2: converter a nota `IS_SUPERVISOR_CONFIG`.
- `e2e/coverage.yaml`: atualizar nodeids de importação/turmas.

**Definition of Done:** listagens grandes paginadas com busca/filtro no servidor; N+1 eliminado; índices presentes; PHP-FPM versionado; importação sempre em fila, única, aditiva e com erro explícito.

---

## P1-C09 — Observabilidade leve, alertas automáticos, timeouts de fila e rotação de logs

**Decisões atendidas:** `[DEC-20]`.

**Diagnóstico no código atual:**
- Não há alerta para 500, `failed_jobs` ou falha do scheduler.
- `docker/entrypoint.sh:178-181` inicia worker com `--tries=3 --timeout=120`, mas jobs declaram `timeout=3600` (`ProcessGetSchoolClassesFromReplicado`) e `9999` (`ProcessImportOldDB`).
- `docker-compose.yml` usa `stop_grace_period: 60s` no worker; pode matar relatório/importação.
- `config/logging.php` usa `single`/`sentry` sem rotação; não há `correlation_id`.
- `config/sentry.php` tem `send_default_pii=false`, mas `breadcrumbs.sql_queries=true`; pode vazar SQL.
- `scripts/healthcheck.sh` só testa `/up` HTTP.
- `queue_monitor` existe (romanzipp), mas sem alerta nem tela de reprocessamento.

**Mudanças técnicas:**
1. Criar `app/Services/HealthCheckService` e comando `monitoria:health` com checks: banco (`SELECT 1`), fila (jobs pendentes/idade), storage (escrita/leitura), scheduler heartbeat, `failed_jobs` recentes.
2. Alertas:
   - canal de log `alerts` + mailable `NotifyTechnicalAlert` para `TECH_ALERT_EMAIL`;
   - listener para `JobFailed`/`MessageFailed` e handler de exceções 500;
   - scheduler envia heartbeat diário; se ausente > 26h, comando de alerta/cron.
3. Sentry:
   - `send_default_pii=false` mantido;
   - `breadcrumbs.sql_bindings=false` e `breadcrumbs.sql_queries=false` em produção (ou scrub);
   - `before_send` remove `request.data`, cookies, authorization.
4. Fila:
   - worker `--timeout` compatível com job (>=3600) e `--tries=1` para importações longas;
   - `retry_after` do `database` > timeout;
   - `backoff` progressivo nos mailables/jobs;
   - `stop_grace_period: 90s` no worker e scheduler;
   - tela/comando `queue:retry all` documentado.
5. Logs:
   - canal `daily` com `days=60` (30–90) para produção; `stderr` continua;
   - middleware `CorrelationId` gera `X-Request-Id`/`correlation_id` por request/job e injeta no contexto;
   - proibir PII em logs (`AuditLogger` já separa; revisar `Log::` existentes).
6. `docs/deploy/README.md`: guia rápido de diagnóstico (banco, fila, scheduler, disco, Sentry).

**Testes do commit:**
- Novo `tests/Feature/Deploy/HealthCheckTest.php`: banco/fila/storage ok e falhas; `monitoria:health` retorna código correto.
- Novo `tests/Feature/Security/LoggingPrivacyTest.php`: correlation_id presente; Sentry sem PII/SQL; log de 500 sem payload sensível.
- Atualizar `SecurityHeadersTest` se `X-Request-Id` for exposto.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Deploy/HealthCheckTest.php tests/Feature/Security/LoggingPrivacyTest.php`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §8, §9 e §10: documentar `monitoria:health`, alertas, timeouts/backoff e heartbeat.
- `docs/TECHNICAL_DOCUMENTATION.md` §5.2: documentar `correlation_id`, logs `daily` e Sentry sem SQL/PII.
- `docs/deploy/README.md` §12: guia rápido de diagnóstico.
- `docs/SEGURANCA_DEPLOY.md` — "Monitoramento e resposta"/"Rotação de segredos": atualizar alertas e Sentry.
- `docs/SEGREDOS_ROTACAO.md`: revisar DSN do Sentry e e-mail de alerta.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §7: registrar a remoção de breadcrumbs SQL/PII.
- `e2e/coverage.yaml`: sem alteração de cenários E2E.

**Definition of Done:** falhas 500/`failed_jobs`/scheduler geram alerta; timeouts/backoff/grace alinhados; health real; logs rotacionados com correlação e sem PII.

---

## P1-C10 — Idioma `pt_BR`, formulários alinhados ao servidor e acessibilidade WCAG AA

**Decisões atendidas:** `[DEC-22, TEC-10, TEC-11]`.

**Diagnóstico no código atual:**
- `config/app.php:83,96,109` em inglês; `resources/lang/en/*` apenas.
- IDs duplicados/`label for` errados: `parent.blade.php:12,102` (`menulateral`), `users/partials/form.blade.php` (`for="nome"`/`id="name"`), `schoolterms/partials/form.blade.php` (`for="end_date_student_registration"`/`id="end_date_enrollments"`), `selections/modals/...` (`type="sunmit"`).
- Botões só de ícone sem `aria-label`/`title` acessível; tabelas sem `<thead>/<th scope>`; modais sem `role="dialog"`/`aria-modal`; alertas sem `role="alert"`/`aria-live`.
- `users/partials/form.blade.php` exibe “* Campo obrigatório” genérico, não a mensagem real de `$errors`.
- Limite de upload/comentários não é exibido; `StoreInstructorEvaluationRequest` `max:65536` vs `Update...` `max:512`; autoavaliação sem `max`.
- Sem trava contra duplo clique; sem aviso de saída de formulário longo; sem “Salvo com sucesso” em todas as mutações.
- `employees` de polling AJAX não tratam erro/timeout.
- Não há páginas 403/404/500 em português.
- `resources/views/reports/index.blade.php` e modais de busca de turma não têm `periodoId` em todos os fluxos (`TEC-10`).

**Mudanças técnicas:**
1. `config/app.php`: `locale='pt_BR'`, `fallback_locale='pt_BR'`, `faker_locale='pt_BR'`; criar `resources/lang/pt_BR/{auth,pagination,passwords,validation,attributes}.php`.
2. Tema/layout: garantir `<html lang="pt-BR">`; adicionar `<main>` em `parent.blade.php`, `<nav aria-label="Menu principal">`, `skip-link`.
3. Corrigir todos os IDs duplicados e `label for` dos formulários; adicionar `aria-describedby` para erros; exibir `$errors->first('campo')` real no form de usuários e nos demais.
4. Tabelas: `<thead>`, `<th scope="col">`, `caption`/`aria-label`; modais com `role="dialog" aria-modal="true" aria-labelledby`; foco preso/retornado.
5. Botões de ícone com `aria-label`/texto visível; contraste AA no menu/foco; `:focus-visible`.
6. Formulários:
   - exibir “PDF até 1 MB”, “dd/mm/aaaa”, `maxlength` de comentários;
   - unificar `comments` em 512/1000 conforme decisão de produto (documentar no request/config);
   - trava contra duplo submit (`data-submitting`);
   - `beforeunload` em formulários longos sujos;
   - confirmação “Salvo com sucesso” em create/update/delete;
   - `periodoId` no modal de busca de turmas;
   - “Marcar Todos” com escopo local;
   - polling AJAX com tratamento de erro/timeout e mensagem.
7. Páginas de erro `resources/views/errors/{403,404,419,429,500,503}.blade.php` em português, mantendo layout.
8. Acessibilidade do datepicker/datatables: labels, foco, teclado.

**Testes do commit:**
- Novo `tests/Feature/UI/LocaleTest.php`: `app()->getLocale()==='pt_BR'`; `lang` no HTML; traduções carregadas.
- Novo `tests/Feature/UI/AccessibilityStaticTest.php`: sem IDs duplicados nas views principais (parser), labels associados, todo `<table>` com `<thead>`, botões de ícone com nome acessível, modais com role.
- Novo `tests/Feature/UI/FormFeedbackTest.php`: erro real exibido; “Salvo com sucesso”; duplo submit; limite visível.
- Atualizar `e2e/tests/test_ui_legacy.py` e adicionar `e2e/tests/test_accessibility.py` (Playwright + axe se disponível, ou asserts de roles/labels).
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/UI/LocaleTest.php tests/Feature/UI/AccessibilityStaticTest.php tests/Feature/UI/FormFeedbackTest.php && bash scripts/run_e2e.sh tests/test_ui_legacy.py tests/test_accessibility.py`

**Documentação a atualizar neste commit:**
- `README.md` — requisitos/uso: indicar interface `pt_BR` e acessibilidade WCAG AA.
- `docs/TECHNICAL_DOCUMENTATION.md` §5.2 e §14: converter as notas de alvo de Fase 2 (`DEC-22/TEC-11`) em locale, formulários e limites.
- `docs/deploy/README.md` §3.3: documentar `APP_LOCALE=pt_BR`.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §1.1 e §16: atualizar convenções e cenários de UI.
- `docs/E2E_TESTS_DOCUMENTATION.md` §10: documentar seletores/labels acessíveis.
- `e2e/coverage.yaml`: adicionar/atualizar nodeids de acessibilidade.

**Definition of Done:** sistema monolíngue `pt_BR`; formulários sem IDs duplicados e com feedback real; limites visíveis; confirmação/trava; WCAG AA nos fluxos principais; erros em português.

---

## P1-C11 — Qualidade, paridade de CI, Larastan/PHPStan e atualização da suíte

**Decisões atendidas:** `[DEC-21, TEC-13]`.

**Diagnóstico no código atual:**
- `database/factories/{Activity,ClassSchedule,Department,Enrollment,Frequency,Instructor,Recommendation,Requisition,SchoolRecord,SchoolTerm,Selection,Student}Factory.php` têm `definition(){ return []; }`.
- `TutorScenarioTest` usa `date('m')`/`date('d/m/Y')` sem `Carbon::setTestNow`; em dezembro `min(12, mês+1)` e `max(1, mês-1)` distorcem a contagem.
- `KernelScenarioTest::runCloseTermCallback()` (`:151-163`) replica a lógica em vez de chamar `ScheduledTasks::closeFinishedTerms()`.
- `FictitiousMonitorSeeder` pode rodar em produção.
- `Selection`/`SelfEvaluation`/`InstructorEvaluation` usam `\Znck\Eloquent\Traits\BelongsToThrough` (`Selection.php:19`, `SelfEvaluation.php:14`, `InstructorEvaluation.php:13`).
- `composer.json` não tem `larastan/larastan`/`phpstan`; `.github/workflows/ci.yml` não roda análise estática.
- Testes P0 usam `Queue::fake`/`Bus::fake` e não exercitam worker/agendador reais; não há teste de acessibilidade automatizado.
- `tests/Feature/ExampleTest.php`/`tests/Unit/ExampleTest.php` são tautológicos.

**Mudanças técnicas:**
1. Preencher factories com dados válidos e `states` (ex.: `Selection::factory()->active()`, `SchoolTerm::factory()->ongoing()`), reutilizando `ScenarioTestCase` quando possível.
2. `TutorScenarioTest`: `Carbon::setTestNow('2026-12-15 12:00:00')`; usar `now()->month`; `addMonthNoOverflow`/`subMonthNoOverflow` e testar dezembro explicitamente.
3. `KernelScenarioTest`: chamar `app(ScheduledTasks::class)->closeFinishedTerms()`/`SchoolTermClosureService`; remover `runCloseTermCallback`.
4. `FictitiousMonitorSeeder`: `if (!app()->environment(['local','testing'])) { $this->command->warn(...); return; }`.
5. Trocar `\Znck\Eloquent\Traits\BelongsToThrough` pelo namespace direto (`Staudenmeir\BelongsToThrough\...` conforme versão do pacote) em `Selection`, `SelfEvaluation`, `InstructorEvaluation`.
6. Adicionar `larastan/larastan` ao `require-dev`; criar `phpstan.neon` nível 5 com baseline (`phpstan-baseline.neon`) e paths `app/`; CI roda `vendor/bin/phpstan analyse --memory-limit=1G`.
7. CI: adicionar job de PHPStan, `composer audit`, `npm audit` (já existe), `bash scripts/validate_e2e_coverage.sh`; manter Node digest fixo (já em `Dockerfile`, mas o CI usa `node:22-alpine` sem digest — corrigir).
8. Testes P0 reais:
   - `tests/Feature/Integration/QueueWorkerTest.php` usando `QUEUE_CONNECTION=database` em banco de teste e `queue:work --once` para um mailable;
   - `tests/Feature/Integration/SchedulerTest.php` executando `schedule:run` com `Carbon::setTestNow`;
   - teste de acessibilidade básico (Playwright) no CI.
9. Remover `ExampleTest` tautológicos ou substituir por smoke tests reais; remover `skip` em fluxos P0.

**Testes do commit:**
- Atualizar `TutorScenarioTest` (dezembro), `KernelScenarioTest` (método real), `FictitiousMonitorSeeder` (teste de guarda), `JobScenarioTest` (fila real onde aplicável).
- Novo `tests/Feature/Scenario/FactoryIntegrityTest.php`: cada factory cria registro válido; estados.
- Novo `tests/Feature/Integration/QueueWorkerTest.php`, `SchedulerTest.php`.
- Novo `tests/Feature/UI/AccessibilityTest.php` (Playwright) e ajuste no CI.
- Comando: `make test && vendor/bin/phpstan analyse --memory-limit=1G && bash scripts/run_e2e.sh && bash scripts/validate_e2e_coverage.sh`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §16.17 e §5.2: documentar PHPStan/Larastan, factories e testes reais de fila/agendador.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §1.2, §1.3 e §23: atualizar factories, relógio congelado e rastreabilidade.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4 e §12: incluir teste de acessibilidade e fila/agendador reais.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §4, §8 e §9: atualizar baseline de testes e análise estática.
- `README.md` — "Testes E2E": documentar a validação de CI/PHPStan.
- `e2e/coverage.yaml`: atualizar nodeids de acessibilidade/novos testes.

**Definition of Done:** factories reais; relógio congelado e dezembro coberto; Kernel testa o serviço real; seeder protegido; namespace direto; PHPStan com baseline no CI; fila/agendador reais nos testes P0; acessibilidade automatizada.

---

# 6. PRIORIDADE P2 — Limpeza, edital compartilhável, isolamento E2E e sincronização final

## P2-C01 — Faxina de controllers/rotas stubs, `/api/user`, broadcast morto e link `GET` compartilhável do Edital

**Decisões atendidas:** `[DEC-23, TEC-14 parcial]`.

**Diagnóstico no código atual:**
- Sem rotas ativas, mas com arquivos/requests/policies mortos: `ActivityController`, `DepartmentController`, `RecommendationController` (todos com métodos `//`), `StoreActivityRequest`, `UpdateActivityRequest`, `StoreDepartmentRequest`, `UpdateDepartmentRequest`, `StoreRecommendationRequest`, `UpdateRecommendationRequest`, `StoreStudentRequest`, `UpdateStudentRequest`, `StoreInstructorRequest`, `UpdateInstructorRequest`, `StoreFrequencyRequest`, `UpdateSelectionRequest`.
- `StudentController@create/store/edit/update/destroy` e `InstructorController@create/store/edit/update/destroy` são stubs; `UserController@create/store/show/destroy` também.
- 4 Policies não registradas em `AuthServiceProvider`: `FrequencyPolicy`, `RecommendationPolicy`, `StudentPolicy`, `SelectionPolicy` (as outras 6 são usadas).
- `routes/api.php` expõe `GET /api/user` com Sanctum; `routes/channels.php` e `BroadcastServiceProvider` registram canal sem uso.
- Edital: `POST /schoolterms/download` (`routes/web.php:40`) recebe `path` e `DownloadPublicNoticeRequest` valida existência; views `main.blade.php:18-27` e `schoolterms/index.blade.php:57-70` enviam formulário.
- Testes de stubs: `StudentSchoolRecordScenarioTest::test_cen_student_004/006`, `InstructorScenarioTest::test_cen_instructor_006`, `UserScenarioTest::test_cen_user_007`, `SchoolTermScenarioTest::test_cen_schoolterm_016` (ajustado no `P0-C06`), `RequisitionScenarioTest::test_cen_requisition_017`.
- `TECHNICAL_DOCUMENTATION` já aponta `/api/user`/broadcast como alvo `DEC-23`.

**Mudanças técnicas:**
1. Remover controllers/requests/policies/métodos stubs listados; remover imports e referências em `routes/web.php`.
2. Remover `routes/api.php` ou deixar arquivo vazio sem rota `/api/user`; ajustar `bootstrap/app.php` se o grupo API ficar sem rotas.
3. Remover `routes/channels.php`, `BroadcastServiceProvider` e `BROADCAST_DRIVER`/Pusher (se não houver outro uso) — coordenar com `P2-C03` para `.env.example`/compose.
4. Criar link público estável do Edital:
   - `GET /schoolterms/{schoolterm}/edital` → `SchoolTermController@publicNotice`, `findOrFail`, valida `public_notice_file_path`, `Storage::download(..., 'edital_monitoria_<ano>_<periodo>.pdf')`;
   - remover `POST /schoolterms/download` e `DownloadPublicNoticeRequest`/`StorageFileExists` se não usados;
   - views usam `route('schoolterms.publicNotice', $st)` diretamente (sem formulário).
5. Padronizar JSON interno restante com DTO mínimo (`StudentController@index`, `InstructorController@index`, `MonitorController`) — sem model cru/stack.
6. Atualizar testes que validavam stubs para 404/ausência de rota/classe; atualizar E2E/coverage removendo cenários de stubs e ajustando edital.
7. Remover `tests/Feature/ExampleTest.php`/`Unit/ExampleTest.php` se ainda existirem após `P1-C11`.

**Testes do commit:**
- Atualizar `StudentSchoolRecordScenarioTest` (remover 004/006 ou transformar em 404), `InstructorScenarioTest` (006), `UserScenarioTest` (007), `SchoolTermScenarioTest` (download do edital via GET), `AuthRoutesTest`.
- Novo `tests/Feature/Security/DeadCodeRemovedTest.php`: classes/rotas ausentes; `/api/user` 404; canal de broadcast não registrado.
- Novo `tests/Feature/Scenario/PublicNoticeLinkTest.php`: GET por id baixa PDF; id inexistente 404; path adulterado não é aceito; link compartilhável funciona sem sessão.
- Atualizar E2E `test_schoolterms.py`/`test_ui_legacy.py`/`coverage.yaml`.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Security/DeadCodeRemovedTest.php tests/Feature/Scenario/PublicNoticeLinkTest.php tests/Feature/Scenario/SchoolTermScenarioTest.php && bash scripts/run_e2e.sh tests/test_schoolterms.py`

**Documentação a atualizar neste commit:**
- `docs/TECHNICAL_DOCUMENTATION.md` §5 (mapa de rotas), §6.18, §6.19, §6.20 e §16.14: converter as notas de alvo de Fase 2 (`DEC-23/TEC-14`) na faxina de stubs e Edital `GET`.
- `README.md`: atualizar referências ao edital e remover qualquer menção a `/api/user`/broadcast/stubs.
- `docs/SCENARIO_TESTS_DOCUMENTATION.md` §4, §5, §16, §18 e §19: atualizar cenários de stubs e edital.
- `docs/E2E_TESTS_DOCUMENTATION.md` §11.4: atualizar a rastreabilidade.
- `e2e/coverage.yaml`: remover cenários de stubs e atualizar nodeids do edital.

**Definition of Done:** sem controllers/rotas/requests/policies/testes de stubs; `/api/user` e broadcast removidos; Edital é `GET` direto, estável e compartilhável por semestre.

---

## P2-C02 — Repositório institucional do tema (`ime-usp-br`) e isolamento do suporte E2E fora de produção

**Decisões atendidas:** `[DEC-24, TEC-13 parcial]`.

**Diagnóstico no código atual:**
- `composer.json` aponta `"url": "https://github.com/ayrtonnotrya/laravel-usp-theme.git"` em `repositories`, com `dev-master#bbbd...`.
- `composer.lock` fixa a origem pessoal.
- `app/Providers/E2eServiceProvider.php` é auto-carregado em qualquer ambiente; lança exceção apenas se `E2E_MODE` estiver ativo fora de testing.
- `app/Console/Commands/E2eSeed.php` é descoberto em produção (comando disponível), embora tenha guarda de execução.
- `app/Http/Middleware/FreezeE2eClock.php` é adicionado condicionalmente em `bootstrap/app.php` se `E2E_FROZEN_NOW` existir.
- `app/Support/E2e/FakeReplicadoDb.php` contém simulador no runtime.
- `docker-compose.e2e.yml` usa `E2E_MODE`, `E2E_REPLICADO_FIXTURE`; `e2e/coverage.yaml` documenta a suíte.
- `Dockerfile`/`composer.json` não distinguem pacote de teste de runtime além de `vendor-dev`.

**Mudanças técnicas:**
1. **Antes de editar o `composer.json`**, verificar que `https://github.com/ime-usp-br/laravel-usp-theme.git` já existe, está acessível e tem a tag/commit que será travado (`git ls-remote`/`composer show`). O suporte E2E deste commit é isolado e **não depende** do sucesso dessa migração: se o repositório institucional ainda não estiver disponível, executar o isolamento E2E integralmente e manter a URL atual do tema, registrando o bloqueio no próprio commit (não usar URL pessoal como fallback novo). Quando acessível, espelhar/transferir o fork e atualizar `composer.json`/`composer.lock` para commit/tag travados na organização institucional; documentar no `README` e `docs/deploy`.
2. Mover `E2eSeed`, `FakeReplicadoDb`, `FreezeE2eClock` e `E2eServiceProvider` para `tests/Support/E2e/` (ou `app/Support/E2e` com autoload excluído do runtime), garantindo que:
   - `composer.json` `autoload-dev` cobre `Tests\` e os arquivos E2E;
   - `E2eServiceProvider` só é registrado em `bootstrap/app.php`/provider quando `app()->environment('testing')` **e** `E2E_MODE=true`;
   - `FreezeE2eClock` só é anexado no mesmo bloco;
   - `E2eSeed` só é registrado como comando em testing (via `withCommands` condicional ou `AppServiceProvider`).
3. `docker-compose.e2e.yml`/`docker/e2e/*` apontam para os novos caminhos; `Dockerfile` de teste copia `tests/`.
4. Garantir que o runtime de produção não tenha classe `FakeReplicadoDb` carregável (ou que o autoload não a carregue).
5. Manter a suíte E2E em **Chromium** (já é o padrão do Playwright; explicitar `--browser chromium`/`browserName` no `e2e/Dockerfile`/config).
6. Atualizar `docs/E2E_TESTS_DOCUMENTATION.md`/`README`.

**Testes do commit:**
- Novo `tests/Feature/Deploy/E2eIsolationTest.php`: em `APP_ENV=production`, `class_exists(E2eSeed::class)`/`FakeReplicadoDb::class` é falso (ou comando não registrado); `app('router')->getMiddleware()` não contém `FreezeE2eClock`; em `testing`, funciona.
- Atualizar `e2e/conftest.py`/`support/`/`docker-compose.e2e.yml` e rodar a suíte completa.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Deploy/E2eIsolationTest.php && bash scripts/run_e2e.sh && bash scripts/validate_e2e_coverage.sh`

**Documentação a atualizar neste commit:**
- `README.md` — stack/dependências: documentar o repositório institucional do tema (quando acessível) e o suporte E2E isolado.
- `docs/deploy/README.md` §3.3 e §10: atualizar origem/versão do `laravel-usp-theme`.
- `docs/E2E_TESTS_DOCUMENTATION.md` §4, §5 e §9: documentar o isolamento do suporte E2E e os caminhos movidos.
- `docs/TECHNICAL_DOCUMENTATION.md` §5.2 e §16: registrar que `E2eSeed`/`FakeReplicadoDb`/`FreezeE2eClock` não são carregados em produção.
- `docs/PLANO_SEGURANCA_E_UPGRADE.md` §3.3/§9.11: atualizar dependência do tema.
- `e2e/coverage.yaml`: atualizar caminhos/nodeids apenas se a movimentação alterar o identificador.

**Definition of Done:** com o repositório institucional acessível e verificado, o tema aponta para `ime-usp-br` com versão travada (se ainda não existir, o bloqueio fica registrado e o isolamento E2E é concluído independentemente); nenhum simulador E2E é carregado em produção; suíte E2E continua verde em Chromium.

---

## P2-C03 — Limpeza de resíduos (`password_resets`, `.env.example`) e revisão final documentação ↔ código

**Decisões atendidas:** `[DEC-25, TEC-14, DEC-17 parcial, TEC-06 parcial]`.

**Diagnóstico no código atual:**
- `password_resets` existe em `database/migrations/2014_10_12_100000_create_password_resets_table.php` e é referenciada em `config/auth.php:92`, sem uso no Laravel 13.
- `.env.example` e `docker-compose.yml` mantêm `MEMCACHED_HOST`, `AWS_*`, `PUSHER_*`, `MIX_PUSHER_*` sem uso real (seção 2.1 e greps).
- `config/services.php` mantém `mailgun/postmark/ses`; `config/filesystems.php` pode manter S3; `config/broadcasting.php` mantém Pusher.
- `e2e/coverage.yaml` já foi ajustado em cada commit que mudou cenário/rota/tela; neste commit final apenas se confere o total e a executabilidade de todos os nodeids.
- As notas de alvo de Fase 2 devem ter sido convertidas em descrição do comportamento implementado **nos commits que as implementaram**; este commit verifica programaticamente que nenhuma restou em arquivo `.md`.
- `README.md` não pode mais conter promessas de Fase 2 (`scheduler`, `RUN_MIGRATIONS`, `DEC-10`, importação); qualquer resíduo reprova o `DocsConsistencyTest`.

**Mudanças técnicas:**
1. Migration `drop_unused_password_resets_table` (`Schema::dropIfExists('password_resets')`); remover/ajustar `config/auth.php` para `password_reset_tokens` se o broker for mantido, ou remover o bloco `passwords` se não houver fluxo (documentar).
2. Remover de `.env.example`, `docker-compose.yml`, `docker-compose.e2e.yml` e `docker-compose.test.yml`:
   - `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT`;
   - `PUSHER_APP_ID`, `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`, `PUSHER_APP_CLUSTER`, `MIX_PUSHER_APP_KEY`, `MIX_PUSHER_APP_CLUSTER`;
   - `MEMCACHED_HOST`.
3. Remover `config/broadcasting.php`/Pusher config se o broadcast foi removido no `P2-C01`; remover `mailgun/postmark/ses` de `config/services.php` se não usados; remover `s3` de `config/filesystems.php` se não usado (`DEC-17`: dados só na infraestrutura USP).
4. Manter `schoolterm_id` e `/schoolRecords` (nomes legados funcionais) e documentar explicitamente (`DEC-25`).
5. Manter E2E somente Chromium; remover qualquer configuração Firefox/WebKit.
6. Varredura **final de verificação** (sem acumular atualização documental): conferir que cada commit já deixou sua documentação em dia e corrigir apenas resíduos pontuais encontrados pelo grep:
   - `README.md`: propósito `DEC-01`, stack com `scheduler`, backup completo, importação removida, estado 3+5, permissões;
   - `docs/TECHNICAL_DOCUMENTATION.md`: Enums, endpoints, outbox, cache, privacidade e E2E já descritos como implementados;
   - `docs/SCENARIO_TESTS_DOCUMENTATION.md`/`docs/E2E_TESTS_DOCUMENTATION.md` e `e2e/coverage.yaml`: novos cenários/status e totais finais;
   - `docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md`, `docs/SEGREDOS_ROTACAO.md`, `docs/PLANO_SEGURANCA_E_UPGRADE.md`: scheduler, `RUN_MIGRATIONS=false`, backup, proxy, Sentry e rotação;
   - garantir que não há referência a `/students/test` (rota inexistente), `/api/user`, `/olddb`, importação web, `Monitor` role, `Aberto/Fechado`, `Certificado`.
7. Adicionar `tests/Feature/Docs/DecisionCoverageTest.php` que lê `docs/CONSOLIDADO_DECISOES.md` e `docs/PLANO_IMPLEMENTACAO.md`/`e2e/coverage.yaml` e falha se algum `DEC-*`/`TEC-*` aplicável não estiver mapeado (exceto `DEC-06`).
8. Implementar `tests/Feature/Docs/DocsConsistencyTest.php` para verificar **programaticamente** que não restou nenhuma ocorrência do marcador formado por `[Alvo`, um espaço e `Fase 2` em **nenhum arquivo `.md` do repositório** (varredura recursiva a partir da raiz, ignorando `vendor/` e `node_modules/`), além de rejeitar os termos proibidos do item 6.
9. Atualizar `scripts/check-deploy-contract.sh` para rejeitar variáveis residuais e exigir `scheduler`/`RUN_MIGRATIONS` default.

**Testes do commit:**
- Novo `tests/Feature/Docs/DecisionCoverageTest.php` e `tests/Feature/Docs/DocsConsistencyTest.php`; este último falha se encontrar o marcador formado por `[Alvo`, um espaço e `Fase 2` em qualquer `.md` do repositório e valida os termos proibidos.
- Atualizar `scripts/validate_e2e_coverage.sh` para o novo total e garantir todos os nodeids executáveis.
- Atualizar `CspReportTest`/`AuthRoutesTest`/`LegacyImportRemovedTest` se algo mudar.
- Comando: `docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpunit tests/Feature/Docs/DecisionCoverageTest.php tests/Feature/Docs/DocsConsistencyTest.php && bash scripts/validate_e2e_coverage.sh && docker compose --env-file .env.example -f docker-compose.yml config -q && bash scripts/check-deploy-contract.sh`

**Documentação a atualizar neste commit:**
- `README.md`, `docs/TECHNICAL_DOCUMENTATION.md`, `docs/SCENARIO_TESTS_DOCUMENTATION.md`, `docs/E2E_TESTS_DOCUMENTATION.md`, `docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md`, `docs/SEGREDOS_ROTACAO.md`, `docs/PLANO_SEGURANCA_E_UPGRADE.md` e `e2e/coverage.yaml`: **verificação final** de consistência (não acumular atualização); corrigir apenas resíduos apontados pelo grep, pois cada commit já documentou seu comportamento.
- `docs/TECHNICAL_DOCUMENTATION.md` §4.22 e §16: confirmar que `password_resets` e variáveis residuais não aparecem.
- `docs/deploy/README.md` §3.3 e `docs/SEGREDOS_ROTACAO.md`: confirmar que `AWS_*`, `PUSHER_*` e `MEMCACHED_*` não aparecem.
- `e2e/coverage.yaml`: confirmar o total final e a ausência de cenários removidos.

**Definition of Done:** resíduos removidos; legados funcionais documentados; documentação e `e2e/coverage.yaml` já sincronizados commit a commit e conferidos aqui; `DocsConsistencyTest` confirma que não há o marcador formado por `[Alvo`, um espaço e `Fase 2` em nenhum `.md`; o teste de cobertura de decisões passa; contrato de deploy válido.

---

# 7. Matriz de Cobertura Total

> `DEC-06` é a única decisão do Grupo 1 **descartada**; aparece na matriz como “não aplicável”, sem commit funcional, conforme o próprio consolidado. As demais 26 decisões aplicáveis (`DEC-01` a `DEC-25`, incluindo `DEC-07B` e `DEC-12B`, exceto `DEC-06`) e as 14 decisões técnicas (`TEC-01` a `TEC-14`) estão alocadas.
>
> **Documentação:** cada commit atualiza os arquivos/seções exigidos no subitem `Documentação a atualizar neste commit:` (§3.4). As menções a `P2-C03` nesta matriz referem-se apenas à **verificação final**, não ao acúmulo de atualizações documentais.

## 7.1 Grupo 1 — `DEC-*`

| ID | Tema | Commit(s) que implementam |
|---|---|---|
| `DEC-01` | Propósito acadêmico (não financeiro) e terminologia | `P0-C14` (Atestado de Monitoria, declaração de bolsa), docs em cada commit (§3.4), `P2-C03` (verificação) |
| `DEC-02` | Atestado, elegibilidade e protocolo/USP ASSINA | `P0-C14`, `P1-C04` (outbox), docs em cada commit (§3.4), `P2-C03` (verificação) |
| `DEC-03` | Ciclo de 5 estados, confirmação, Preterir vs. Desligar, reeleição | `P0-C03`, `P0-C11`, `P0-C12` |
| `DEC-04` | Unicidade, janela, cotas/prioridade, limite por disciplina, histórico, eleição sem inscrição | `P0-C09`, `P0-C10`, `P0-C12` |
| `DEC-05` | Preservação histórica, sem cascata, auditoria, retenção | `P0-C04`, `P0-C05`, `P0-C06`, `P0-C12` |
| `DEC-06` | Artefatos locais de desenvolvimento | **Descartada / não aplicável** (higiene correlata em `P0-C01` via `TEC-01`) |
| `DEC-07` | Calendário até 23:59:59, frequência com ano/semestre, scheduler/catch-up | `P0-C07`, `P0-C08`, `P0-C13`, `P0-C15` |
| `DEC-07B` | 3 estados do Período Letivo e semestres sobrepostos | `P0-C03`, `P0-C07`, `P0-C08` |
| `DEC-08` | Reconciliação e migrations explícitas (`RUN_MIGRATIONS=false`) | `P0-C15`, docs em cada commit (§3.4), `P2-C03` (verificação) |
| `DEC-09` | Descontinuar importação legada web | `P0-C02` |
| `DEC-10` | Backup completo, restauração testada, RTO/RPO | `P0-C16` |
| `DEC-11` | Matriz de papéis/permissões e segregação | `P1-C01`, `P1-C02`, `P1-C07` |
| `DEC-12` | Replicado central, quedas, vínculo recente, nome social, `codpes` único | `P1-C03` |
| `DEC-12B` | Autonomia da Secretaria em solicitações e sincronização de frequência | `P1-C02`, `P1-C04` |
| `DEC-13` | Fila de e-mails, histórico, todos os docentes, validação de modelos | `P1-C04`, `P0-C11` (confirmação) |
| `DEC-14` | Links assinados temporários, uso único, `throttle` | `P1-C05` |
| `DEC-15` | Relatórios, cache de PDF, contrato externo | `P1-C06` |
| `DEC-16` | Privacidade/minimização, coordenação configurável | `P0-C14`, `P1-C07` |
| `DEC-17` | Transparência LGPD, canal, infraestrutura USP | `P1-C07`, docs em cada commit (§3.4), `P2-C03` (verificação) |
| `DEC-18` | Performance, paginação com busca, importação em fila/aditiva, MariaDB | `P1-C08`, docs em cada commit (§3.4), `P2-C03` (verificação) |
| `DEC-19` | Serviços nos 5 fluxos e estados padronizados | `P0-C03`, `P0-C04`, `P0-C11`, `P0-C13`, `P1-C03`, `P1-C06` |
| `DEC-20` | Alertas, fila/timeouts, saúde, rotação de logs | `P0-C15`, `P1-C09` |
| `DEC-21` | Testes, fila/agendador reais, Larastan, acessibilidade | `P1-C11` |
| `DEC-22` | `pt_BR`, formulários, feedback, WCAG AA | `P1-C10` |
| `DEC-23` | Faxina de código morto, DTO mínimo, Edital `GET` | `P2-C01` |
| `DEC-24` | Tema institucional `ime-usp-br` e isolamento E2E | `P2-C02` |
| `DEC-25` | Nomes legados, resíduos de config, Chromium, docs no Git | `P2-C03` |

## 7.2 Grupo 2 — `TEC-*`

| ID | Tema | Commit(s) que implementam |
|---|---|---|
| `TEC-01` | Higiene de artefatos, permissões `0600/0640` | `P0-C01`, `P0-C16` |
| `TEC-02` | Ordem autorizar→validar→transação→escrever, `department_id`, PATCH idempotente | `P0-C05`, `P0-C06`, `P0-C09`, `P0-C12`, `P0-C13` |
| `TEC-03` | Paridade `create()`/`store()` | `P0-C10` |
| `TEC-04` | Escape LaTeX, allowlist, `-no-shell-escape` | `P0-C14` |
| `TEC-05` | Fim de mutações `GET`, redirect interno | `P0-C14` (certificados), `P1-C04` (templates), `P1-C05` (redirect/links) |
| `TEC-06` | Proxy, banco, cabeçalhos HTTP, digest Node | `P1-C07` (headers/proxy), `P1-C11` (Node digest no CI), docs em cada commit (§3.4), `P2-C03` (verificação) |
| `TEC-07` | Fim do desvio de e-mail para conta pessoal | `P0-C01` |
| `TEC-08` | Proteção de endpoints JSON/internos e monitor de fila | `P1-C01`, `P2-C01` (DTO mínimo) |
| `TEC-09` | `env()` só em `config/`, validação no boot | `P0-C01` |
| `TEC-10` | 8 bugs técnicos pontuais | `P0-C08` (`school_term_id` em buscas), `P0-C14` (falha de e-mail/LaTeX), `P1-C02` (frequência), `P1-C04` (classe de e-mail/contexto/unique/dia 31), `P1-C06` (gráficos/contrato), `P1-C08` (`ShouldBeUnique`/divisão por zero), `P1-C10` (`periodoId`/formulários) |
| `TEC-11` | HTML, locale `pt_BR`, acessibilidade AA | `P1-C10` |
| `TEC-12` | Índices e fim de N+1 | `P1-C06` (relatórios), `P1-C08` (índices/with/withCount/memoização) |
| `TEC-13` | Higiene de testes/seeders, dezembro, Kernel real, namespace direto | `P1-C11`, `P2-C02` (isolamento E2E) |
| `TEC-14` | Correções factuais na documentação | `P0-C02` (parcial), `P2-C01` (parcial), `P2-C03` (verificação final) |

## 7.3 Cobertura dos blocos obrigatórios

| Bloco do alicerce | Commits que o compõem | Coberto? |
|---|---|---|
| P0.1 | `P0-C01`, `P0-C02` | Sim |
| P0.2 | `P0-C03`, `P0-C04` | Sim |
| P0.3 | `P0-C05`, `P0-C06` | Sim |
| P0.4 | `P0-C07`, `P0-C08` | Sim |
| P0.5 | `P0-C09`, `P0-C10` | Sim |
| P0.6 | `P0-C11`, `P0-C12` | Sim |
| P0.7 | `P0-C13` | Sim |
| P0.8 | `P0-C14` | Sim |
| P0.9 | `P0-C15`, `P0-C16` | Sim |
| P1.1 | `P1-C01` | Sim |
| P1.2 | `P1-C02` | Sim |
| P1.3 | `P1-C03` | Sim |
| P1.4 | `P1-C04` | Sim |
| P1.5 | `P1-C05` | Sim |
| P1.6 | `P1-C06` | Sim |
| P1.7 | `P1-C07` | Sim |
| P1.8 | `P1-C08` | Sim |
| P1.9 | `P1-C09` | Sim |
| P1.10 | `P1-C10` | Sim |
| P1.11 | `P1-C11` | Sim |
| P2.1 | `P2-C01` | Sim |
| P2.2 | `P2-C02` | Sim |
| P2.3 | `P2-C03` | Sim |

---

# 8. Estratégia de testes por camada e comandos de aceite

## 8.1 Pirâmide adotada

1. **Unit** (`tests/Unit`): Enums, máquinas de estado, escape LaTeX, regras de redirect, cálculos de mês/ano, helpers de status.
2. **Feature/Scenario** (`tests/Feature/Scenario`): contratos HTTP/controller/model com `RefreshDatabase`, Replicado stub, Storage fake, Mail fake; cobrem autorização, transações, migrações de dados e auditoria.
3. **Security** (`tests/Feature/Security`): matriz de permissões, endpoints internos, headers, CSP, proxy, links assinados, privacidade, injection.
4. **Integration** (`tests/Feature/Integration`, novo no `P1-C11`): fila `database` real e `schedule:run` real.
5. **E2E Playwright/Chromium** (`e2e/tests`): jornadas P0/P1/P2 com manifesto determinístico, Mailpit e Replicado fake/ASE.

## 8.2 Gate de aceite por commit

Um commit só é considerado concluído quando:

1. O comando específico do commit passa.
2. `make test` passa (ou, em commits P0 iniciais, todo o subconjunto de testes afetado + testes novos).
3. `bash scripts/validate_e2e_coverage.sh` passa quando o commit altera status/rotas/telas cobertas por E2E.
4. `docker compose --env-file .env.example -f docker-compose.yml config -q` passa quando o commit altera compose/env.
5. `vendor/bin/phpstan analyse --memory-limit=1G` passa a partir do `P1-C11`.
6. O subitem **`Documentação a atualizar neste commit:`** foi cumprido integralmente: cada arquivo/seção listado foi alterado no mesmo commit, com as notas de alvo de Fase 2 correspondentes convertidas em comportamento implementado e `e2e/coverage.yaml` atualizado quando aplicável.
7. Nenhum teste novo usa `skip`/`markTestSkipped` em fluxo P0; exceções devem ser justificadas no próprio teste e aprovadas no commit.

## 8.3 Gate final (após `P2-C03`)

```bash
make test
vendor/bin/phpstan analyse --memory-limit=1G
bash scripts/run_e2e.sh
bash scripts/validate_e2e_coverage.sh
docker compose --env-file .env.example -f docker-compose.yml config -q
bash scripts/check-deploy-contract.sh
```

Além disso:

- `docker compose -f docker-compose.test.yml run --rm test php artisan migrate:fresh --seed` funciona.
- `docker compose -f docker-compose.e2e.yml up -d --build --wait db senhaunica mailpit app web seed` sobe sem erro.
- O backup completo e o restore de ensaio abrem um PDF de histórico e um edital.
- Um semestre vencido é encerrado pelo `scheduler` após reinício (catch-up).
- Um aluno consegue: inscrever-se → ser eleito → confirmar → ter frequência → solicitar Atestado → protocolo registrado.
- Um aluno recusado libera a vaga; um monitor ativo só sai por Desligamento com histórico preservado.

---

# 9. Riscos, migrações e cuidados operacionais

| Risco | Mitigação no plano |
|---|---|
| Migração de status `Aberto/Fechado` e `Concluido` afeta dados de produção | `P0-C03` faz backfill reversível; `P0-C07` valida em homologação; backup obrigatório (`P0-C16`) antes do deploy. |
| FKs `restrict` podem bloquear rotinas de limpeza antigas | `P0-C05` roda diagnóstico de órfãos; `P0-C06` cria `DeletionGuard` e telas de impacto; nenhuma exclusão em cascata. |
| Unique de vigência em `selections` pode falhar com dados legados duplicados | `P0-C11` inclui query de diagnóstico e script de reconciliação manual (mesclar/decidir) antes de criar o índice; a aplicação trata `QueryException` com mensagem amigável. |
| Unicidade de `codpes` pode exigir mesclar pessoas duplicadas | `P1-C03` deduplica por codpes com migração de FKs e relatório de decisões; ensaio em homologação obrigatório. |
| Cache de PDF pode servir relatório desatualizado | `P1-C06` invalida por hash de `updated_at` de seleções/cursos/turmas e expõe botão “forçar regeneração” para Admin. |
| Filas longas (`import`, relatórios) podem ser mortas no deploy | `P0-C15`/`P1-C09` alinham `timeout`, `tries`, `backoff` e `stop_grace_period`; importação é `ShouldBeUnique` e idempotente. |
| Migração para `ime-usp-br` pode quebrar `composer install` se o repositório ainda não existir | `P2-C02` verifica a acessibilidade **antes** de editar o `composer.json`; se indisponível, não troca a URL e conclui apenas o isolamento E2E, registrando o bloqueio (não usar URL pessoal como fallback novo). |
| E2E depende de Replicado fake/ASE e Mailpit | `P2-C02` mantém o fake isolado em testing; o CI usa o mesmo `docker-compose.e2e.yml`; nenhuma credencial real. |
| Documentação divergente após 30 commits | A regra §3.4 exige o subitem `Documentação a atualizar neste commit:` em todos os commits; o `P2-C03` apenas confere com `DecisionCoverageTest`/`DocsConsistencyTest` (incluindo ausência do marcador formado por `[Alvo`, um espaço e `Fase 2` em `.md`) e valida o `coverage.yaml`. |
| `DEC-06` descartada | Nenhum código de “incidente” é criado; apenas higiene `TEC-01` (`P0-C01`). A matriz registra a dispensa. |

## 9.1 Janela de deploy recomendada

1. **Antes de qualquer deploy P0:** executar `scripts/backup-full.sh` e ensaiar `migrate` em cópia de homologação (`DEC-08`).
2. **Ordem de merge:** `P0-C01`→`P0-C02`→`P0-C03`→`P0-C04`→`P0-C05`→`P0-C06`→`P0-C07`→`P0-C08`→`P0-C09`→`P0-C10`→`P0-C11`→`P0-C12`→`P0-C13`→`P0-C14`→`P0-C15`→`P0-C16`.
3. **P1/P2** podem ser agrupados em releases menores, mas cada commit mantém seu próprio teste/comando.
4. **Produção:** `RUN_MIGRATIONS=false`, migrations explícitas com trava única, `scheduler` ativo, worker com `stop_grace_period` ampliado, Sentry sem PII, backup diário copiado para fora do servidor.

---

# 10. Definition of Done global do plano

O plano é considerado executado quando:

1. Todos os 30 commits foram aplicados na ordem de dependência e cada um passou seu comando de validação.
2. A matriz da seção 7 permanece verdadeira: todo `DEC-*` aplicável e todo `TEC-*` tem código/teste correspondente.
3. Não existem mais `Aberto/Fechado`, `Concluido`, `Monitor` role, `/olddb`, `/api/user`, broadcast morto, importação web, `getOpenSchoolTerm()` como singleton decisório, `MAIL_DEV_TEST`, `password_resets`, `AWS_*`, `PUSHER_*` ou `MEMCACHED_*` no código/configuração (exceto mapeamentos de compatibilidade explicitamente documentados).
4. O ciclo completo aluno→seleção→confirmação→frequência→atestado funciona com auditoria e sem exclusão destrutiva.
5. A suíte PHPUnit, o PHPStan, a suíte E2E Chromium e a validação de cobertura E2E passam no CI.
6. O backup completo e o restore de ensaio são executáveis e documentados.
7. `README.md`, `docs/TECHNICAL_DOCUMENTATION.md`, `docs/SCENARIO_TESTS_DOCUMENTATION.md`, `docs/E2E_TESTS_DOCUMENTATION.md`, `docs/deploy/README.md`, `docs/SEGURANCA_DEPLOY.md`, `docs/SEGREDOS_ROTACAO.md`, `docs/PLANO_SEGURANCA_E_UPGRADE.md` e `e2e/coverage.yaml` estão sincronizados com o código e com `docs/CONSOLIDADO_DECISOES.md`, tendo sido atualizados **dentro de cada commit** conforme §3.4.
8. `DocsConsistencyTest` comprova que não existe nenhuma ocorrência do marcador formado por `[Alvo`, um espaço e `Fase 2` em arquivo `.md` do repositório.

