# Operação, Deploy e Troubleshooting — Sistema de Monitoria (IME-USP)

Este guia reúne o inventário completo de variáveis de ambiente, a comparação entre as topologias de deploy suportadas (Docker Compose vs. Servidor VM com Supervisor + Cron), os playbooks operacionais do ciclo semestral e a tabela de diagnóstico rápido (*Troubleshooting*).

---

## Sumário

1. [Inventário Completo de Variáveis de Ambiente (`.env`)](#1-inventário-completo-de-variáveis-de-ambiente-env)
2. [Topologias de Deploy (Docker Compose vs. VM com Supervisor)](#2-topologias-de-deploy-docker-compose-vs-vm-com-supervisor)
3. [Playbooks Operacionais](#3-playbooks-operacionais)
4. [Backup, Storage e Logs](#4-backup-storage-e-logs)
5. [Troubleshooting (Sintoma → Causa → Ação)](#5-troubleshooting-sintoma--causa--ação)

---

## 1. Inventário Completo de Variáveis de Ambiente (`.env`)

O arquivo `.env.example` do repositório traz valores voltados a desenvolvimento local e omite variáveis consumidas pelos pacotes `uspdev/replicado` e pelo endpoint externo de relatórios. Utilize as tabelas abaixo como referência para produção.

> **Regra importante sobre `php artisan config:cache`:**
> Diversos arquivos da aplicação chamam `env()` diretamente fora de `config/*.php` (ex.: `ReportController.php:31,42,78`, `SchoolClassController.php:86,237`, `SchoolClass.php:277`, `User.php:60`, `CompareClassesCommand.php:94`, `SyncClassInstructorsCommand.php:85`). No Laravel, quando o cache de configuração está ativo, `env()` fora de `config/` retorna `null`. **Não execute `php artisan config:cache` em produção** enquanto essas chamadas diretas existirem no código.

### 1.1 Aplicação, Caminhos e Regras de Negócio

| Variável | Está no `.env.example`? | Onde é Lida | Valor Recomendado em Produção | Observação Crítica |
|---|:---:|---|---|---|
| `APP_NAME` | Sim | `config/app.php:16` | `"Sistema de Monitoria"` | Nome exibido no tema e nos e-mails. |
| `APP_ENV` | Sim (`local`) | `config/app.php:29`, `AppServiceProvider.php:40,59` | **`production`** | **Crítico:** se estiver `local` ou `development`, o `AppServiceProvider` ativa `Mail::alwaysTo(env('MAIL_DEV_TEST'))` e não força HTTPS. |
| `APP_KEY` | Sim (vazio) | `config/app.php:122` | `base64:...` (`key:generate`) | Usada em sessões e na assinatura de `URL::signedRoute`. |
| `APP_DEBUG` | Sim (`true`) | `config/app.php:42` | **`false`** | **Crítico:** manter `false` em produção para não expor stack traces e variáveis. |
| `APP_URL` | Sim | `config/app.php:55` | `https://monitoria.ime.usp.br` | Base para geração de links assinados enviados por e-mail. |
| `FORCE_HTTPS` | **Não** | `AppServiceProvider.php:63` | `true` | Quando `true`, executa `URL::forceScheme('https')`. |
| `BASE_PATH` | Sim | `create_graphs.py:16` | `"/var/www"` (Docker) ou caminho absoluto na VM | Caminho absoluto da raiz do projeto; o script Python salva gráficos em `{BASE_PATH}/storage/app/graphs/`. |
| `PYTHON_CMD` | Sim | `ReportController.php:31,78` | `"/usr/bin/python3"` | Caminho do binário Python 3 que possui `pandas`/`matplotlib`/`sqlalchemy` instalados. |
| `UNIDADE` | Sim (vazio) | `SchoolClassController.php:86`, `SchoolClass.php:277`, Commands | **`"IME"`** | Sigla da unidade (`sglund`) usada para buscar departamentos e disciplinas no Replicado. Se vazia, a importação e os comandos Artisan falham. |
| `LOG_AS_ADMINISTRATOR` | Sim (vazio) | `app/Models/User.php:60` | `"1234567"` | Concede papel `Administrador` ao `codpes` no salvamento do `User`. **Atenção:** o código atual usa `str_contains()`, portanto evite números curtos que sejam substring de outro `codpes`. |
| `CERTIFICATE_SECRETARIA_EMAIL` | Sim (vazio) | `config/certificate.php:15` | `"monitoria@ime.usp.br"` | E-mail que recebe o PDF quando um aluno solicita atestado em `/certificates`. Se vazio, nenhum e-mail é enviado. |
| `EXTERNAL_REPORT_TOKEN` | **Não** | `ReportController.php:42` | Token aleatório longo | Protege `GET /reports/external`. **Crítico:** nunca deixe ausente ou vazio (evita bypass com `?token=`). |
| `IS_SUPERVISOR_CONFIG` | Sim (`false`) | `SchoolClassController.php:237` | **`true`** | Quando `true`, despacha `ProcessGetSchoolClassesFromReplicado` para a fila; quando `false`, roda a importação de turmas de forma síncrona no request HTTP. |

### 1.2 Banco de Dados, Filas, Sessão e Cache

| Variável | Está no `.env.example`? | Onde é Lida | Valor Recomendado em Produção | Observação |
|---|:---:|---|---|---|
| `DB_CONNECTION` | Sim | `config/database.php:18`, `create_graphs.py` | `mysql` | O script Python assume conexão MySQL (`mysql+pymysql://`). |
| `DB_HOST` / `DB_PORT` | Sim | `config/database.php:49-50`, `create_graphs.py:21-22` | `127.0.0.1` (VM) ou `mysql` (Docker) / `3306` | Usado tanto pelo Laravel quanto pelo script Python de relatórios. |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | Sim | `config/database.php:51-53`, `create_graphs.py:19-23` | Credenciais dedicadas | Definir senha forte em produção. |
| `QUEUE_CONNECTION` | Sim (`sync`) | `config/queue.php:16` | **`database`** | **Crítico:** com `sync`, jobs de importação e e-mails `ShouldQueue` rodam bloqueando a requisição HTTP. |
| `SESSION_DRIVER` / `CACHE_DRIVER` | Sim | `config/session.php:21`, `config/cache.php:18` | `file` | Armazenados em `storage/framework/sessions` e `storage/framework/cache/data`. |
| `SESSION_SECURE_COOKIE` | **Não** | `config/session.php:171` | `true` (sob HTTPS) | Garante atributo `Secure` no cookie de sessão. |

### 1.3 E-mail (SMTP)

| Variável | Está no `.env.example`? | Valor Recomendado em Produção | Observação |
|---|:---:|---|---|
| `MAIL_MAILER` | Sim | `smtp` | Driver padrão (`config/mail.php`). |
| `MAIL_HOST` / `MAIL_PORT` | Sim (`mailhog`/`1025`) | Servidor SMTP real / `587` | Substituir `mailhog` em produção. |
| `MAIL_USERNAME` / `MAIL_PASSWORD` / `MAIL_ENCRYPTION` | Sim | Credenciais SMTP / `tls` | — |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | Sim | `"monitoria@ime.usp.br"` / `"${APP_NAME}"` | Remetente padrão dos disparos. |
| `MAIL_DEV_TEST` | Sim (`null`) | Deixar `null` em produção | Usado por `Mail::alwaysTo()` quando `APP_ENV` é `local` ou `development`. |

### 1.4 Replicado USP, SenhaÚnica e Observabilidade

| Variável | Está no `.env.example`? | Onde é Lida | Valor / Observação |
|---|:---:|---|---|
| `REPLICADO_HOST` | **Não** | Pacote `uspdev/replicado` | Host/IP do servidor Sybase do Replicado. |
| `REPLICADO_PORT` | **Não** | Pacote `uspdev/replicado` | Porta do servidor Sybase. |
| `REPLICADO_DATABASE` | **Não** | Pacote `uspdev/replicado` | Nome do banco no Replicado. |
| `REPLICADO_USERNAME` / `REPLICADO_PASSWORD` | **Não** | Pacote `uspdev/replicado` | Credenciais de leitura no Replicado. |
| `REPLICADO_SYBASE` | **Não** | Pacote `uspdev/replicado` | `1` (ou `true`). |
| `REPLICADO_PATHLOG` | Sim | `AppServiceProvider.php:25` | `storage/logs/replicado.log` (convertido para caminho absoluto pelo provider). |
| `SENHAUNICA_KEY` / `SENHAUNICA_SECRET` / `SENHAUNICA_CALLBACK_ID` | Sim (comentadas) | `config/senhaunica.php` | Credenciais OAuth 1.0a da SenhaÚnica USP. |
| `SENHAUNICA_ADMINS` | Sim (comentada) | `config/senhaunica.php:53` | Lista de `codpes` separados por vírgula que recebem o gate `admin` do pacote (necessário para usar `/users/loginas`). |
| `SENTRY_LARAVEL_DSN` | Sim (vazio) | `config/sentry.php:11` | DSN do projeto no Sentry/GlitchTip (vazio desabilita o envio). |
| `SENTRY_ENVIRONMENT` / `SENTRY_TRACES_SAMPLE_RATE` | Sim | `config/sentry.php:18,24` | `production` / ex.: `0.25`. |

> **Nota sobre a rota interna de usuários do `senhaunica-socialite`:**
> O comentário na linha 58 do `.env.example` menciona editar a configuração dentro de `vendor/` a cada deploy para desabilitar a rota interna de usuários. **Não edite arquivos dentro de `vendor/`**: o arquivo `config/senhaunica.php` já está publicado na árvore do projeto (`config/senhaunica.php:24`). Para desabilitar a rota `/usuarios` do pacote de forma permanente e versionada, basta definir `'userRoutes' => ''` em `config/senhaunica.php`.

---

## 2. Topologias de Deploy (Docker Compose vs. VM com Supervisor)

O repositório suporta duas formas de execução. A tabela abaixo resume as diferenças reais entre elas:

| Aspecto | Servidor VM (Nginx + PHP-FPM + Supervisor) | Docker Compose (`docker-compose.yml`) |
|---|---|---|
| **Worker de Fila** | `supervisor.conf.example` roda `php artisan queue:work --tries=3 --sleep=5 --max-time=3600 --timeout=1900` (`numprocs=1`). | `docker/worker-entrypoint.sh` roda `php artisan queue:listen --tries=3 --sleep=3` (sem `--max-time`). |
| **Renovação de Conexão Sybase** | `--max-time=3600` reinicia o worker a cada 1h, evitando falhas por conexão morta (`DBPROCESS is dead`). | `queue:listen` cria um subprocesso PHP por job, evitando conexão presa, porém com maior custo de CPU por job. |
| **Agendador (`schedule:run`)** | Configurado no Cron do sistema operacional (`* * * * *`). | **Não possui serviço de cron no `docker-compose.yml`**; exige cron no host Docker executando `docker exec`. |
| **Migrations no Boot** | Executadas manualmente no deploy (`php artisan migrate --force`). | Executadas automaticamente em todo boot pelo `docker/entrypoint.sh:93` (`migrate --force \|\| true`). |
| **Redis** | Não utilizado. | Container `monitoria-redis` sobe no Compose, mas permanece ocioso enquanto cache/sessão/fila usarem `file`/`database`. |

### 2.1 Configuração do Worker via Supervisor (VM sem Docker)

Arquivo base: `supervisor.conf.example` → `/etc/supervisor/conf.d/laravel-worker.conf`:

```ini
[program:laravel-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /caminho/absoluto/para/monitoria/artisan queue:work --tries=3 --sleep=5 --max-time=3600 --timeout=1900
autostart=true
autorestart=true
user=www-data
startsecs=0
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-queue.log
```

Comandos de ativação e recarga:
```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status laravel-worker:*
```

> **Por que `numprocs=1` e `--max-time=3600`?**
> 1. Quando o daemon `queue:work` mantém a conexão Sybase/FreeTDS aberta por muitas horas, o servidor Replicado encerra a sessão (erro `20047 DBPROCESS is dead`) e todos os jobs seguintes falham até o worker reiniciar. `--max-time=3600` recicla o processo a cada hora.
> 2. Múltiplos workers (`numprocs=8`) disputando a tabela `jobs` no MySQL 5.7 causam deadlocks (código `1213`) e podem reprocessar jobs longos cujo tempo exceda `retry_after=1000` (`config/queue.php:41`). Mantenha `numprocs=1`.

### 2.2 Configuração Obrigatória do Cron (`schedule:run`)

O agendador (`app/Console/Kernel.php`) é responsável pelos e-mails automáticos e pelo fechamento das seleções em `finished_at` às `23:59`.

- **Em VM sem Docker** (crontab do usuário `www-data`):
  ```cron
  * * * * * cd /caminho/absoluto/para/monitoria && php artisan schedule:run >> /dev/null 2>&1
  ```
- **Em host com Docker Compose** (crontab do host):
  ```cron
  * * * * * docker exec -u www-data monitoria-app php artisan schedule:run >> /dev/null 2>&1
  ```

---

## 3. Playbooks Operacionais

### Playbook 1 — Virada de Semestre (Fechamento e Abertura de Período Letivo)

1. **Encerramento do semestre anterior:**
   - Na data `finished_at` às `23:59`, o agendador (`Kernel.php:67-83`) converte todas as seleções `Ativo` do semestre para `Concluido`.
   - Caso o cron não tenha rodado exatamente às `23:59`, verifique em **Monitores** (`/tutors`) se restaram monitores com situação `Ativo`.
   - Acesse **Períodos Letivos** (`/schoolterms`), clique no ícone de edição (`Editar`) do semestre encerrado e altere o campo **Estado** de `Aberto` para `Fechado`.
2. **Abertura do novo semestre:**
   - Acesse **Períodos Letivos → Cadastrar** (`/schoolterms/create`).
   - Preencha Ano, Período (`1° Semestre` ou `2° Semestre`), Estado = `Aberto`, Máximo de inscrições por aluno, as 4 janelas de datas no formato `dd/mm/aaaa` e anexe o Edital em PDF (máx. 1000 KB).
   - **Atenção:** nunca use a tela de *Cadastrar* informando um Ano e Período que já existam no banco — como `SchoolTermController@store` usa `updateOrCreate(['year', 'period'])`, isso sobrescreveria as datas e o edital do semestre antigo.

### Playbook 2 — Importação de Turmas e Sincronização de Docentes

1. **Importação inicial do semestre:**
   - Acesse **Turmas** (`/schoolclasses`), clique em **Importar do Jupiter**, selecione o período letivo e confirme.
   - Com `IS_SUPERVISOR_CONFIG=true`, a barra de progresso acompanhará o job `ProcessGetSchoolClassesFromReplicado` até `100%`.
2. **Auditoria e sincronização aditiva de professores após o início das aulas:**
   - Caso novos docentes sejam cadastrados no Júpiter após a abertura das solicitações, compare a base local com o Replicado:
     ```bash
     php artisan report:compare-classes --only-instructor-diffs --show-instructor-details
     ```
   - Pré-visualize os docentes que serão adicionados (sem remover nenhum docente local):
     ```bash
     php artisan sync:class-instructors --dry-run
     ```
   - Aplique a sincronização aditiva:
     ```bash
     php artisan sync:class-instructors
     ```

### Playbook 3 — Configuração de Modelos de E-mail (`MailTemplate`)

Em **E-mails** (`/mailtemplates`), cada aplicação (`mail_class`) pode ter modelos de disparo **Manual** ou **Agendado**.

| Aplicação no Formulário (`description`) | `mail_class` Interna | Quando é Utilizada |
|---|---|---|
| E-mail enviado aos professores ao final do processo de seleção | `NotifyInstructorAboutSelectAssistant` | Disparo manual em `/emails/selections` ou agendado no `Kernel`. |
| E-mail enviado aos monitores ao final do processo de seleção | `NotifySelectStudent` | Disparo manual em `/emails/selections` ou agendado no `Kernel`. |
| E-mail enviado aos professores sobre o registro de frequência dos monitores | `NotifyInstructorAboutAttendanceRecord` | Disparo manual em `/emails/attendanceRecords` ou agendado (`Mensal`). |
| E-mail enviado aos monitores sobre a auto avaliação | `NotifyStudentAboutSelfEvaluation` | Disparo manual em `/emails/selfEvaluations` ou agendado (`Inicio/Final do período de avaliação`). |
| E-mail enviado aos professores sobre a avaliação dos monitores | `NotifyInstructorAboutEvaluation` | Disparo manual em `/emails/instructorEvaluations` ou agendado (`Inicio/Final do período de avaliação`). |
| E-mail enviado à Secretaria sobre a solicitação de Certificado de Monitoria | `NotifyCertificateRequest` | Acionado automaticamente quando um **Aluno** clica em "Emitir Atestado" em `/certificates`. |

**Regras obrigatórias de operação:**
1. Para cada botão de disparo manual em **Disparar E-mails** (`/emails`) e para a solicitação de certificado pelo aluno, o sistema exige que exista um modelo com **Frequência de envio = `Manual`** e **Em Uso = `Sim`** (`active = true`) para a respectiva `mail_class`.
2. O sistema permite apenas **um** modelo `Manual` ativo por `mail_class` ao editar/ativar.

### Playbook 4 — Importação do Banco de Dados Antigo (`/olddb`)

Disponível apenas para o papel `Administrador` em **Importar DB Antigo** (`/olddb`).

1. **Formato estrito do arquivo:**
   - Extensão `.csv` ou `.txt`, até `1000 KB`, codificação UTF-8, **sem linha de cabeçalho**.
   - Exatamente **18 colunas** separadas por ponto e vírgula (`;`), na seguinte ordem (`app/Jobs/ProcessImportOldDB.php:62-85`):
     `1:monitor_codpes ; 2:professor_codpes ; 3:coddis ; 4:ano ; 5:semestre(0=1º, 1=2º) ; 6:frequencia_meses(ex: 3-4-5-6) ; 7:voluntario(0/1) ; 8:student_amount ; 9:homework_amount ; 10:secondary_activity ; 11:workload(0/1/2) ; 12:workload_reason ; 13:comments ; 14:ease_of_contact(0/1/2) ; 15:efficiency(0/1/2) ; 16:reliability(0/1/2) ; 17:overall(0/1/2) ; 18:comments_ie`
2. **Cuidados após a importação:**
   - Linhas com número de colunas diferente de 18 (inclusive linha vazia no final do arquivo) ou cujo `codpes` não seja encontrado no Replicado são ignoradas e listadas no alerta vermelho ao final do job (`linhas_com_erros`).
   - Quando o job precisa criar automaticamente um `SchoolTerm` histórico do `1° Semestre` (`semestre = 0`), ele preenche `end_date_requisitions` e `end_date_enrollments` com `"30/02/" . $ano` (`ProcessImportOldDB.php:129,131`), que o Carbon converte para o início de março (`02/03` ou `01/03`). Caso necessário, ajuste as datas do período histórico em `/schoolterms`.

---

## 4. Backup, Storage e Logs

### 4.1 O que incluir na rotina de Backup
1. **Banco de Dados MySQL:** dump lógico diário (`mysqldump --single-transaction`) do banco configurado em `DB_DATABASE`.
2. **Diretório `storage/app/`:**
   - `storage/app/{year}{1|2}/`: armazena todos os PDFs de **editais** e de **históricos escolares** enviados pelos alunos (`school_records.file_path` e `school_terms.public_notice_file_path`).
   - `storage/app/images/`: contém os logotipos e rodapé exigidos pelo `pdflatex` para compilar atestados e relatórios (`logo_ime.jpg`, `logo_ime_completo.png`, `logo_usp.jpg`, `footer.png`).
3. **Arquivo `.env`:** manter cópia segura fora do servidor.

### 4.2 Logs e Arquivos Temporários
- `storage/logs/laravel.log`: log padrão da aplicação (canal `single`, sem rotação automática por padrão). Recomenda-se configurar `logrotate` no servidor ou alterar `LOG_CHANNEL=daily` e `LOG_LEVEL=info` em produção.
- `storage/logs/replicado.log`: log de erros de consulta do pacote `uspdev/replicado`.
- `storage/app/`: o pacote `ismaelw/laratex` utiliza `storage/app/` (`'tempPath' => 'app/'` em `config/laratex.php`) para arquivos temporários de compilação LaTeX.

---

## 5. Troubleshooting (Sintoma → Causa → Ação)

| Sintoma | Causa Provável | Como Resolver |
|---|---|---|
| **Jobs na fila começam a falhar em sequência com erro Sybase `20047 DBPROCESS is dead`** | O processo `queue:work` manteve a conexão com o Replicado aberta por tempo excessivo e o servidor Sybase encerrou a sessão. | Reiniciar o worker (`supervisorctl restart laravel-worker:*`) e garantir que o comando no Supervisor inclua `--max-time=3600`. |
| **Erro `Permission denied` em `/tmp/replicado.log` ou `storage/logs/replicado.log`** | O arquivo de log foi criado por outro usuário (ex.: `root` ao rodar comando manual no terminal) e o `www-data` perdeu permissão de escrita. | Definir `REPLICADO_PATHLOG=storage/logs/replicado.log` no `.env`, ajustar dono (`chown www-data:www-data storage/logs/*.log`) e sempre rodar comandos Artisan com `sudo -u www-data` (ou `docker exec -u www-data`). |
| **Importação de turmas demora vários minutos no navegador e cai em timeout (`504`/`500`)** | `IS_SUPERVISOR_CONFIG` está `false` (ou `QUEUE_CONNECTION=sync`), fazendo a importação rodar dentro da requisição HTTP. | Definir `QUEUE_CONNECTION=database` e `IS_SUPERVISOR_CONFIG=true` no `.env` e garantir que o worker esteja ativo. |
| **Disparo de e-mail ou solicitação de atestado exibe alerta *"Não foi encontrado nenhum modelo de e-mail ativo com frequência manual"*** | Não há registro em `/mailtemplates` para aquela `mail_class` com `Frequência = Manual` e `Em Uso = Sim`. | Acessar `/mailtemplates`, cadastrar/editar o modelo correspondente com frequência `Manual` e clicar no ícone de ativação (`Habilitar Modelo`). |
| **Todos os e-mails estão indo para um único endereço de teste (ou falha ao enviar para `null`)** | `APP_ENV` está definido como `local` ou `development`, ativando `Mail::alwaysTo(env('MAIL_DEV_TEST'))` em `AppServiceProvider.php:59-61`. | Alterar `APP_ENV=production` no `.env` e reiniciar o PHP-FPM e o worker. |
| **Relatório em PDF (`/reports/make` ou `/reports/external`) é gerado sem os gráficos** | O script `create_graphs.py` falhou silenciosamente por falta de bibliotecas Python (`matplotlib`, `seaborn`, `pandas`, `pymysql`, `sqlalchemy`, `python-dotenv`) ou `BASE_PATH` incorreto. | Testar manualmente no terminal: `/usr/bin/python3 app/Scripts/Python/create_graphs.py <periodoId>` e verificar a saída impressa e a criação dos JPGs em `storage/app/graphs/`. |
| **Ao final do semestre, as seleções continuam `Ativo` e e-mails agendados não são enviados** | O comando `php artisan schedule:run` não está configurado no Cron (especialmente em deploy via Docker Compose, que não inclui container de cron). | Configurar a entrada de cron de 1 em 1 minuto no host apontando para `php artisan schedule:run`. |
| **Ao tentar cadastrar novo período letivo `Aberto`, o sistema bloqueia informando que o semestre anterior ainda está `Aberto`** | O fechamento agendado em `finished_at` muda apenas as seleções para `Concluido`, mas não altera `SchoolTerm.status` para `Fechado`. | Editar o período letivo anterior em `/schoolterms` e alterar seu estado para `Fechado`. |
| **Erro `500` ao gerar Atestado ou Relatório PDF** | Binário `/usr/bin/pdflatex` ou pacotes LaTeX (`texlive-latex-extra`, `texlive-lang-portuguese`) ausentes, ou `storage/app/` sem permissão de escrita para `www-data`. | Verificar instalação do `pdflatex` (`which pdflatex`), pacotes TeX e permissões de `storage/app/`. |
| **Usuário loga via SenhaÚnica, está em `SENHAUNICA_ADMINS`, mas não consegue usar `/users/loginas` ou perde permissões** | A configuração `SENHAUNICA_DROP_PERMISSIONS=true` revoga permissões se o `codpes` não constar na lista, ou `SENHAUNICA_ADMINS` não contém o `codpes` do operador. | Conferir `SENHAUNICA_ADMINS` e `LOG_AS_ADMINISTRATOR` no `.env`. |