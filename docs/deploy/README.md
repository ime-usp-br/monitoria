# Deploy — Monitoria (Portainer, NPM e banco externo)

Documento operacional único para dev, homologação e produção. A aplicação é a
mesma nos três ambientes; o que muda são as variáveis do Portainer.

## 1. Arquitetura

```
Internet
   │  HTTPS
   ▼
Nginx Proxy Manager (NPM)  ── rede externa `web`
   │  http://monitoria-<env>-web:${WEB_PORT}
   ▼
Serviço `web` (nginx dedicado, imagem monitoria-web)
   │  fastcgi 9000 (rede interna do compose)
   ▼
Serviço `app` (php-fpm, imagem monitoria-app) ── worker (mesma imagem)
   │                                          ├─ scheduler (mesma imagem)
   │                                          └─ watchdog  (mesma imagem)
   │  DNS/TCP
   ▼
Banco externo por domínio (db-dev / db-homolog / db.<dominio>)
```

**Serviço `scheduler` (`DEC-07`, `P0-C15`):** o `docker-compose.yml` declara um
serviço dedicado com `CONTAINER_ROLE=scheduler`, `schedule:work`,
`withoutOverlapping(10)`/`onOneServer()` e trava `Cache::lock`. O
`SchoolTermClosureService` faz catch-up idempotente de semestres vencidos,
convertendo `Ativo`→`Concluído` e auditando. O healthcheck do scheduler lê o
heartbeat `storage/framework/scheduler.last-run` via
`php artisan monitoria:health --scheduler-only`. O worker de fila tem timeout
alinhado aos jobs e `stop_grace_period` ampliado (`DEC-20`).

**Dead-man's switch externo (`DTC-007`):** o `docker-compose.yml` declara o
serviço `watchdog` (`CONTAINER_ROLE=watchdog`), que executa
`php artisan monitoria:alerts` a cada `SCHEDULER_WATCHDOG_INTERVAL` segundos,
**fora** do processo do scheduler. O comando lê o heartbeat
`storage/framework/scheduler.last-run` com limiar
`ALERTS_SCHEDULER_MAX_AGE=90` (a primeira execução de um heartbeat de 1 minuto
perdida), registra no canal `alerts` e enfileira o aviso na outbox. Nenhum
alerta de scheduler é agendado dentro do próprio `schedule:work`; cron/systemd
no host podem executar o mesmo comando (`monitoria:alerts --scheduler-only`)
em substituição ao serviço `watchdog`. Os disparos de e-mail agendados são
registrados por template/período em `scheduled_email_dispatches`; a próxima
execução recupera ocorrências perdidas dentro de
`SCHEDULED_EMAIL_CATCH_UP_MINUTES` sem reenviar períodos já concluídos.

Princípios:

- Linux + Docker + Docker Compose v2.
- Portainer é o mecanismo de deploy e de configuração de variáveis.
- NPM é o único ponto de exposição HTTP.
- Rede externa `web` compartilhada entre NPM e a stack.
- Banco sempre externo à stack, acessado por domínio próprio.
- Uma única stack de aplicação (`docker-compose.yml`) para os três ambientes.
- Dev, homologação e produção diferem apenas em valores de variáveis.
- Nenhum segredo no repositório; nenhuma porta publicada pela aplicação.
- Logs em stdout/stderr; healthcheck de liveness em `/up` e readiness em `/ready`; `restart: unless-stopped`.
- Pool PHP-FPM versionado em `docker/php/www.conf` (copiado pelo `Dockerfile`):
  `pm=dynamic`, `pm.max_children=20`, `pm.start_servers=4`,
  `pm.min_spare_servers=2`, `pm.max_spare_servers=8`, `pm.max_requests=500`,
  `request_terminate_timeout=60s` e `memory_limit=256M`. Dimensione
  `pm.max_children` pela memória do host (cada child ~40–60 MB) e mantenha o
  worker da fila com timeout compatível com importações/relatórios.

### 1.1 Release imutável, aprovação e rollback (`DOS-021`, `DTC-010`)

O deploy deixou de consumir `${IMAGE_TAG:-local}`. O fluxo oficial é:

1. O CI constrói e publica as imagens `runtime` (app/worker/scheduler/watchdog)
   e `web` no registry com a tag **imutável** `sha-<commit>`.
2. O job de release exige aprovação do ambiente `release` e usa
   `concurrency` com `cancel-in-progress: false`; duas releases nunca rodam
   em paralelo e uma publicação não é cancelada por outro push. O ambiente
   `release` deve ter revisores obrigatórios configurados no GitHub para que a
   aprovação seja efetiva.
3. O manifesto `tmp/releases/release-sha-<commit>.json` registra commit, tag,
   registry, imagens, digests, autor e ambiente de aprovação. Ele é guardado
   como artefato do pipeline (90 dias).
4. O Portainer consome exatamente `IMAGE_TAG=sha-<commit>` do manifesto. Não
   existe deploy aceito com `latest`, `local` ou tag móvel: o Compose falha
   fechado sem `IMAGE_TAG`/`IMAGE_REGISTRY` e o contrato rejeita tag móvel.
5. Deploy por CLI também é registrado: `make deploy IMAGE_TAG=sha-<commit>`
   verifica a existência da tag no registry, grava
   `tmp/deploy/<operação>-<env>-<tag>-<timestamp>.json` e só então faz
   `pull`/`up` seguido do healthcheck.

**Rollback oficial:** aponte `IMAGE_TAG` no Portainer para a tag imutável
anterior (ou execute `make rollback TO=sha-<commit-anterior>`) e reimplante. O
rollback também grava registro com `rollback_from`. Migrations são
forward-only: quando o schema também regrediu, restaure o backup verificado
(`RGN-014`) em vez de reverter migrations destrutivas.

### 1.2 IaC mínimo e contrato único de variáveis (`DOS-021`, `DTC-010`)

- `deploy/contract.vars` é a fonte única: toda variável documentada no
  `.env.example` precisa chegar ao container (allowlist `x-app-environment`) e
  toda variável da allowlist precisa constar do contrato.
- `make prod-check` executa `scripts/check-deploy-contract.sh`, que falha se
  houver divergência de contrato, tag móvel, manifesto/rollback ausente ou
  variável documentada que não chega ao container.
- IaC mínimo em `deploy/iac/`: rede `web` (`make deploy-network`),
  pré-condições do host (`make iac-check`), release/deploy/rollback e os
  contratos declarativos de NPM (`iac/npm/`), DNS (`iac/dns/`) e banco
  (`iac/database/`). O restante da infraestrutura permanece documentado e
  aplicado pela infraestrutura, sem migração para Terraform neste ciclo.

### 1.3 Limites de recursos, lifecycle e FinOps (`DOS-022`, `DTC-011`)

Todos os serviços da stack declaram `deploy.resources.limits` e
`deploy.resources.reservations` de CPU e RAM. Os valores podem ser
sobrescritos por variável no Portainer (sem alterar a imagem), com os
seguintes padrões:

| Serviço | CPU limite / reserva | RAM limite / reserva | Réplicas |
|---|---|---|---|
| `app` | 1.0 / 0.25 | 1024 MiB / 256 MiB | `APP_REPLICAS` (1) |
| `worker` | 1.0 / 0.25 | 1024 MiB / 128 MiB | `WORKER_REPLICAS` (1) |
| `scheduler` | 0.50 / 0.10 | 512 MiB / 64 MiB | `SCHEDULER_REPLICAS` (1) |
| `watchdog` | 0.25 / 0.05 | 256 MiB / 32 MiB | `WATCHDOG_REPLICAS` (1) |
| `web` | 0.50 / 0.10 | 256 MiB / 32 MiB | `WEB_REPLICAS` (1) |

O pool PHP-FPM (`docker/php/www.conf`) é calibrado pelo limite do serviço
`app`: `pm.max_children = floor((RAM_MiB - 128) / 60)`. Com 1 GiB, o cálculo
dá 14 e o pool usa 12 para manter margem. Ao elevar `APP_MEMORY_LIMIT`,
recalibre `pm.max_children` pela mesma fórmula e reinicie o serviço.

**Poda operacional.** O comando `php artisan monitoria:prune-operational-data`
roda diariamente às 04:00 pelo `scheduler` (`onOneServer`, sem sobreposição) e
remove por idade:

- `queue_monitor` concluído/falho/stale (`QUEUE_MONITOR_RETENTION_DAYS`, 14);
- `mail_outbox` terminal (`MAIL_OUTBOX_RETENTION_DAYS`, 365, limitado pelo
  teto legal de `config/privacy.php`, que continua sob `ETP-021`);
- `failed_jobs` (`FAILED_JOBS_RETENTION_DAYS`, 30);
- PDFs de relatório e gráficos regeneráveis (90 e 30 dias);
- PDFs de atestado em `reports/certificates` (1825 dias, retenção documental);
- rotação do `replicado.log` diária ou ao atingir `REPLICADO_LOG_MAX_MB`
  (50 MiB), mantendo `REPLICADO_LOG_RETENTION_DAYS` (14) rotações.

Use `--dry-run` para auditar sem remover e `--days=N` para uma execução
pontual. Para conferir: `docker compose exec -T app php artisan
monitoria:prune-operational-data --dry-run`.

**Atribuição de custo.** Cada serviço recebe labels `monitoria.cost-center`,
`monitoria.environment`, `monitoria.service` e `monitoria.component`; use-as no
Portainer/collector para rateio de custo por ambiente e papel. Amostragem de
observabilidade: `SENTRY_TRACES_SAMPLE_RATE` deve ficar abaixo de 1.0 em
produção e `SENTRY_LOG_LEVEL` restrito a `error`.

**Ambientes não produtivos.** Dev e homologação não precisam ficar sempre
ligados. Duas formas suportadas:

1. **Scale-to-zero de processos assíncronos** fora do horário:
   `WORKER_REPLICAS=0 SCHEDULER_REPLICAS=0 WATCHDOG_REPLICAS=0 docker compose up
   -d --no-recreate` mantém apenas `app`/`web`; restaure com os valores padrão.
2. **Agenda da stack inteira** via cron/systemd do host:
   `docker compose -p monitoria-homolog stop` fora do expediente e
   `docker compose -p monitoria-homolog start` no início. Exemplo de timer
   diário (18h30 → 07h30, dias úteis):
   `OnCalendar=Mon-Fri 18:30` para parada e `OnCalendar=Mon-Fri 07:30` para
   partida. O ambiente de produção não deve usar essa agenda.

## 2. Ambientes

| Ambiente | Branch alvo | Infra | Stack Portainer (sugerida) | Alias na rede `web` | Banco (domínio) | Domínio público |
|---|---|---|---|---|---|---|
| dev | `homolog/laravel-13-hardening` (branch atual) | Portainer + NPM + banco central de dev | `monitoria-dev` | `monitoria-dev-web` | `db-dev.<dominio>` — **não identificado** | `dev.<dominio>` — **não identificado** |
| homologação | `homolog/laravel-13-hardening` (branch atual) | Portainer + NPM + banco central de homologação | `monitoria-homolog` | `monitoria-homolog-web` | `db-homolog.<dominio>` — **não identificado** | `homolog.<dominio>` — **não identificado** |
| produção | `homolog/laravel-13-hardening` (alvo desta padronização) | Portainer + NPM + banco central de produção | `monitoria-prod` | `monitoria-prod-web` | `db.<dominio>` — **não identificado** | `https://monitoria.ime.usp.br` (README do projeto) |

Observações:

- `homolog/laravel-13-hardening` é a **branch atual** e, por regra, a branch
  alvo desta padronização. `main` é a referência estável.
- A produção atual pode estar em outra branch e/ou outra infraestrutura. Isso
  **não foi confirmado** e **não foi alterado**. Ver seção 11.
- Os nomes reais dos domínios de banco e de dev/homologação não estão no
  repositório. Substitua `<dominio>` pelos valores fornecidos pela
  infraestrutura.

### Mapeamento de ambiente

| Conceito | Variável | dev | homologação | produção |
|---|---|---|---|---|
| Ambiente canônico de deploy | `DEPLOY_ENV` | `dev` | `homolog` | `prod` |
| Ambiente nativo do Laravel | `APP_ENV` | `local` | `production` | `production` |
| Debug | `APP_DEBUG` | `true` | `false` | `false` |
| Migrations no boot | `RUN_MIGRATIONS` | `true` | `true` | **`false`** (`DEC-08`) |
| Seeders no boot | `RUN_SEEDERS` | `true` | `false` | `false` |
| Aquecimento de cache | `WARM_CACHE` | `false` | `true` | `true` |

Em **produção**, `RUN_MIGRATIONS=false` é obrigatório (`DEC-08`). Migrações de
produção são executadas de forma **explícita e controlada**, nunca no boot do
container.

O entrypoint aceita também `APP_ENV=dev|homolog|prod` e normaliza para o valor
nativo do Laravel. Para comandos via `docker compose exec`, prefira o valor
nativo (`local`/`production`) para que o Laravel veja o ambiente correto.

## 3. Variáveis

O contrato completo, comentado e copiável para o Portainer, é `.env.example`.
Não crie `.env.dev`, `.env.homolog` ou `.env.prod`. O `.env` local é opcional e
não é usado no deploy.

A lista de variáveis é derivada de `deploy/contract.vars`: toda variável
documentada aqui precisa existir no `.env.example` e chegar ao container pela
allowlist `x-app-environment` do `docker-compose.yml`.

| Variável | Obrigatória | Observações |
| --- | --- | --- |
| `IMAGE_REGISTRY` | sim | Registry que recebe o artefato (`ghcr.io/<org>` ou registry interno). |
| `APP_IMAGE` / `WEB_IMAGE` | não | Nomes das imagens; padrão `monitoria-app` / `monitoria-web`. |
| `IMAGE_TAG` | sim | Tag **imutável** `sha-<commit>` publicada pelo CI; nunca `latest`/`local`. |

### 3.1 Identidade, ambiente e rede

| Variável | Obrigatória | dev | homologação | produção | Secreta | Observações |
|---|---|---|---|---|---|---|
| `APP_PROJECT` | sim | `monitoria` | `monitoria` | `monitoria` | não | Prefixo do alias e dos backups. |
| `DEPLOY_ENV` | sim | `dev` | `homolog` | `prod` | não | Usado por scripts, labels e retenção. |
| `APP_ENV` | sim | `local` | `production` | `production` | não | Nativo do Laravel. |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` | não | `pt_BR` | `pt_BR` | `pt_BR` | não | Idioma único (`DEC-22`); não há infraestrutura multilíngue. |
| `APP_DEBUG` | sim | `true` | `false` | `false` | não | Nunca `true` em homolog/prod. |
| `APP_KEY` | sim | própria do dev | própria de homolog | própria de prod | **sim** | `php artisan key:generate --show`. |
| `APP_URL` | sim | `https://dev.<dominio>` | `https://homolog.<dominio>` | `https://monitoria.ime.usp.br` | não | URL pública com HTTPS. |
| `TZ` | sim | `America/Sao_Paulo` | `America/Sao_Paulo` | `America/Sao_Paulo` | não | Fuso do sistema operacional do container. |
| `APP_TIMEZONE` | não | `America/Sao_Paulo` | `America/Sao_Paulo` | `America/Sao_Paulo` | não | Lido por `config/app.php`; mantenha igual a `TZ`. |
| `WEB_PORT` | não | `8080` | `8080` | `8080` | não | Porta interna do nginx; o NPM usa a mesma. |
| `TRUSTED_PROXIES` | sim | CIDRs do NPM/dev | CIDRs do NPM | CIDRs do NPM | não | Restrinja ao NPM quando possível. |
| `FORCE_HTTPS` | não | `false` | `true` | `true` | não | NPM termina TLS. |

### 3.2 Banco externo

| Variável | Obrigatória | dev | homologação | produção | Secreta | Observações |
|---|---|---|---|---|---|---|
| `DB_CONNECTION` | sim | `mysql` | `mysql` | `mysql` | não | MariaDB usa o driver `mysql`. |
| `DB_HOST` | sim | `db-dev.<dominio>` | `db-homolog.<dominio>` | `db.<dominio>` | não | **Domínio**, nunca `db`/`mysql`/`localhost`. |
| `DB_PORT` | sim | `3306` | `3306` | `3306` | não | Porta do banco externo. |
| `DB_DATABASE` | sim | banco do projeto | banco do projeto | banco do projeto | não | Definido pela infra. |
| `DB_USERNAME` | sim | usuário do projeto | usuário do projeto | usuário do projeto | não | Definido pela infra. |
| `DB_PASSWORD` | sim | senha do dev | senha de homolog | senha de prod | **sim** | Definida pela infra. |
| `DATABASE_URL` | não | vazio | vazio | vazio | **sim** | Alternativa ao conjunto `DB_*`. |
| `DB_WAIT_TIMEOUT` | não | `120` | `120` | `120` | não | Timeout do entrypoint. |
| `DEPLOY_READY_TIMEOUT` | não | `180` | `180` | `180` | não | Tempo que o worker espera o serviço web migrar/semear. |
| `MYSQL_ATTR_SSL_CA` | não | vazio | vazio | CA se exigido | não | TLS do banco. |

O projeto **não** cria banco, usuário, permissões, DNS ou backup central. Isso é
responsabilidade da infraestrutura de cada ambiente.

### 3.3 Aplicação, fila, cache e integrações

| Variável | Obrigatória | Observações |
|---|---|---|
| `LOG_CHANNEL` | sim | `stderr` para logs em stdout/stderr; `daily` para gravação em disco com rotação. |
| `LOG_LEVEL` | não | `debug` em dev; `info`/`warning` em homolog/prod. |
| `LOG_DAILY_DAYS` | não | Dias de retenção do canal `daily`/`alerts` (padrão `60`; faixa recomendada 30–90). |
| `REPLICA_COUNT` | não | `1` = single-server documentado; `>=2` força sessão/cache/locks em Redis e arquivos em S3/NFS. |
| `CACHE_DRIVER` | não | Vazio usa o perfil de `REPLICA_COUNT` (`file` ou `redis`). |
| `SESSION_DRIVER` | não | Vazio usa o perfil de `REPLICA_COUNT` (`file` ou `redis`). |
| `SESSION_ENCRYPT` | não | `true`. Cookie seguro é automático com `APP_ENV=production`. |
| `QUEUE_CONNECTION` | não | `database`; o worker usa a mesma conexão. |
| `QUEUE_RETRY_AFTER` | não | `3900`; deve ser **estritamente maior** que o `--timeout=3600` do worker. |
| `FILESYSTEM_DRIVER` | não | Vazio usa o perfil (`local` ou `s3`); use `shared` para NFS em `SHARED_STORAGE_PATH`. |
| `REDIS_URL` / `REDIS_HOST` / `REDIS_PORT` | não | Externo à stack; obrigatório com `REPLICA_COUNT>=2`. A stack não sobe Redis. |
| `REDIS_CLIENT` | não | `predis` (PHP puro, já incluído em `require`) ou `phpredis` quando a extensão PECL estiver carregada. |
| `AWS_*` | não | Credenciais/região/bucket do disco S3 quando `REPLICA_COUNT>=2` (ou `FILESYSTEM_DRIVER=s3`). |
| `DB_CONNECT_TIMEOUT` | não | Segundos para abrir conexão com o banco (padrão `5`); readiness falha sem banco. |
| `BULKHEAD_AUTHENTICATED_PER_MINUTE` / `BULKHEAD_PUBLIC_EVALUATION_PER_MINUTE` / `BULKHEAD_PUBLIC_FREQUENCY_PER_MINUTE` | não | Bulkhead por rota, por usuário/IP (padrões `60`, `10`, `20`). |
| `MAIL_*` | não | SMTP por ambiente. Em desenvolvimento/teste use Mailpit (`MAIL_HOST=mailpit`, `MAIL_PORT=1025`) ou mailer `array`/`log`; não existe `MAIL_DEV_TEST` nem redirecionamento global de e-mail. |
| `SENHAUNICA_KEY` / `SENHAUNICA_SECRET` | sim para login USP | Segredos do cadastro da aplicação. |
| `SENHAUNICA_CALLBACK_ID` | sim para login USP | |
| `SENHAUNICA_DEV` | não | `no` em homolog/prod. |
| `REPLICADO_*` | sim para integração | Sybase externo; não é o banco do projeto. |
| `REPLICADO_TIMEOUT` | não | Segundos por tentativa (padrão `5`). |
| `REPLICADO_RETRY` | não | Retentativas curtas (padrão `1`). |
| `REPLICADO_CACHE_TTL` | não | Cache de leituras em segundos (padrão `600`). |
| Tema visual (`uspdev/laravel-usp-theme`) | — | Fixado no espelho institucional `ime-usp-br/laravel-usp-theme` por commit no `composer.json`/`composer.lock` (`DEC-24`); não é variável de ambiente. |
| `CERTIFICATE_SECRETARIA_EMAIL` | sim para atestados | Destino do pedido de atestado; se vazio, a solicitação falha explicitamente, sem falso sucesso (`DEC-02`, `TEC-10`). Não é segredo. |
| `CERTIFICATE_COORDINATION_NAME` / `CERTIFICATE_COORDINATION_ROLE` | não | Nome e cargo exibidos no PDF do Atestado de Monitoria (substituem o nome fixo da coordenação). |
| `CERTIFICATE_MIN_FREQUENCIES` | não | Mínimo de frequências `registered=true` para o Atestado de Conclusão; padrão `1`. |
| `LARATEX_PATH` | não | Sobrescreve o binário padrão `scripts/pdflatex-safe.sh`; o wrapper executa `pdflatex -no-shell-escape` com `openin_any=p` e `openout_any=p`. O default já é seguro; se definir a variável, inclua-a explicitamente na stack. |
| `EXTERNAL_REPORT_TOKEN` | sim para relatório externo | **Segredo**. |
| `REPORT_EXTERNAL_BEARER_ONLY` | não | `true` desativa o token por query string e exige `Authorization: Bearer` em `/reports/external` (transição `DEC-15`). O `periodoId` do relatório interno é validado por `exists:school_terms,id`. |
| `SENTRY_LARAVEL_DSN` / `SENTRY_ENVIRONMENT` | não | Observabilidade; DSN é segredo. |
| `SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED` / `..._SQL_BINDINGS_ENABLED` | não | Default `false`: nenhum SQL/binding é enviado. `send_default_pii` é fixo em `false` no código, sem variável (dados pessoais nunca são enviados; `DEC-17`, `DEC-20`). |
| `TECH_ALERT_EMAIL` | não | Destino dos alertas automáticos (500, `failed_jobs`, scheduler inativo). Vazio = apenas log `alerts`. Não é segredo. |
| `TECH_ALERT_DEDUPE_MINUTES` / `TECH_ALERT_FAILED_JOBS_WINDOW` | não | Deduplicação (15 min) e janela de falhas (1440 min). |
| `HEALTH_SCHEDULER_MAX_AGE` | não | Heartbeat tolerado pelo `monitoria:health` (padrão `300`s). |
| `HEALTH_QUEUE_MAX_AGE` / `HEALTH_FAILED_JOBS_WINDOW` | não | Idade máxima do job mais antigo (padrão `3600`s) e janela de `failed_jobs` (padrão `1440` min). |
| `ALERTS_SCHEDULER_MAX_AGE` | não | Dead-man's switch: idade máxima do heartbeat antes do alerta (padrão `90`s, a primeira execução de 1 minuto perdida). |
| `SCHEDULED_EMAIL_CATCH_UP_MINUTES` | não | Janela de recuperação de e-mails agendados perdidos durante parada do scheduler (padrão `1440` min). |
| `SCHEDULER_WATCHDOG_INTERVAL` | não | Intervalo do loop do serviço `watchdog`, fora do scheduler (padrão `20`s). |
| `BACKUP_DIR` | não | `storage/backups` no container. |
| `BACKUP_RETENTION_DAYS` | não | `14`. |

`CONTAINER_ROLE` é definido pelo compose (`web` para `app`, `worker` para
`worker`, `scheduler` para `scheduler`, `watchdog` para `watchdog`) e não deve
ser configurado no Portainer.

**Atestado (`P0-C14`):** o `pdflatex` nunca é chamado diretamente pelo código;
`config/laratex.php` aponta para `scripts/pdflatex-safe.sh`, que adiciona
`-no-shell-escape`, `-no-interaction`, `-halt-on-error` e restringe
`openin_any`/`openout_any` a `p`. Os templates do atestado escapam todas as
variáveis com `LatexEscaper` e validam `coddis`/`nomdis` por allowlist.

**Replicado resiliente (`P1-C03`):** o acesso passa exclusivamente por
`App\Services\Replicado\ReplicadoService`, que aplica `REPLICADO_TIMEOUT` e
`REPLICADO_RETRY`, cache curto (`REPLICADO_CACHE_TTL`) apenas de leituras
bem-sucedidas e retorna `unavailable` sem `die()`. Queda do Replicado **não
revoga** papéis de usuários já cadastrados; ações que dependem de consulta
inédita exibem aviso. Em homologação/produção, valide conectividade Sybase e
acompanhe os warnings `Replicado indisponível`.

**Validação no boot:** quando `APP_ENV=production` está declarado, a aplicação
falha ao iniciar se `APP_DEBUG=true`, se `APP_KEY` estiver vazia ou se faltarem
`CERTIFICATE_SECRETARIA_EMAIL` e `EXTERNAL_REPORT_TOKEN`. A mensagem lista os
campos ausentes sem expor valores. Todas as variáveis de runtime são lidas via
`config/*.php`; nenhum código de `app/`, `routes/`, `resources/` ou `bootstrap/`
chama `env()`.

**Fila e agendador (`P1-C09`):** o worker roda com `--tries=3 --timeout=3600
--max-time=7200` e `stop_grace_period: 90s`; a conexão `database` usa
`retry_after=3900`, sempre maior que o timeout. Mailables usam `backoff`
progressivo de 60/300/900s. O `scheduler` também tem `stop_grace_period: 90s` e
grava heartbeat a cada minuto. Reprocesse falhas definitivas com
`docker compose exec -T worker php artisan queue:retry all` (ou
`php artisan queue:retry <uuid>`) depois de corrigir a causa.

## 4. Checklist do Portainer

1. Criar a rede externa `web` no host (se ainda não existir):
   ```sh
   docker network create web
   ```
2. Criar a stack da aplicação usando o `docker-compose.yml` do repositório.
   Não use `docker-compose.prod.yml`; ele foi arquivado.
3. Colar no campo de variáveis da stack o conteúdo de `.env.example`,
   substituindo todos os placeholders. **Não** envie `.env` para o servidor.
4. Definir `DEPLOY_ENV`, `APP_ENV`, `APP_DEBUG`, `APP_KEY` e `APP_URL`.
5. Configurar `DB_HOST` com o domínio do banco daquele ambiente
   (`db-dev.<dominio>`, `db-homolog.<dominio>` ou `db.<dominio>`).
6. Confirmar que o domínio do banco resolve dentro do container (seção 7).
7. Configurar o Proxy Host no NPM (seção 5).
8. Fazer deploy e aguardar o healthcheck de readiness (`/ready`).
9. Validar `RUN_MIGRATIONS=false` em produção; migrações são passo explícito (seção 7).
10. Rodar smoke test e registrar stack, domínio, branch, imagem e tag.

Nome sugerido da stack: `monitoria-<env>`. O alias na rede `web` é
`monitoria-<env>-web` (via `APP_PROJECT` + `DEPLOY_ENV`).

## 5. Checklist do NPM

- Proxy Host por ambiente apontando para `http://monitoria-<env>-web:8080`
  (ou o valor de `WEB_PORT`).
- Nunca aponte para nome de container instável (`monitoria-app-1` etc.).
- TLS emitido/renovado no NPM; redirecionar HTTP → HTTPS.
- HSTS habilitado após validar TLS.
- `client_max_body_size` compatível com os uploads (atual: 4M no nginx da
  aplicação; ajuste no NPM se necessário).
- Timeouts coerentes com relatórios/LaTeX.
- Encaminhar `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` e
  `X-Forwarded-Port`; remover esses headers de requisições externas.
- WebSocket habilitado se a aplicação passar a usá-lo.
- O NPM **não** expõe banco. O banco tem DNS e porta próprios, fora do NPM.

A aplicação confia nos proxies via `TRUSTED_PROXIES` (bootstrap/app.php). Em
produção, restrinja aos IPs/CIDRs do NPM.

## 6. Banco externo: solicitação e validação

A infraestrutura de cada ambiente é responsável por:

- criar o banco e o usuário do projeto;
- conceder permissões;
- publicar o DNS do banco;
- configurar TLS, quando exigido;
- executar o backup central.

Procedimento para solicitar à infra:

1. Informar projeto (`monitoria`), ambiente (`dev`/`homolog`/`prod`) e
   responsável.
2. Solicitar banco, usuário e senha (ou secret no gerenciador da infra).
3. Solicitar o domínio DNS interno do banco e a porta.
4. Confirmar que o container da aplicação resolve esse domínio.
5. Registrar host/porta/banco/usuário no Portainer; a senha vai como segredo.
6. Validar com `make db-check`.

Validação de DNS dentro do container:

```sh
docker compose exec -T app getent hosts "$DB_HOST"
docker compose exec -T app php -r 'var_dump(gethostbyname(getenv("DB_HOST")));'
make db-check
```

Se o domínio não resolver, a infra deve fornecer DNS interno ou endereço
acessível. **Não** use `extra_hosts` em produção nem rede Docker compartilhada
com o banco.

## 7. Migrations, healthcheck e smoke test

Migrations (`DEC-08`):

- **Política de produção:** `RUN_MIGRATIONS=false` no boot. Deploys apenas de
  código continuam diretos; alterações de esquema/índices seguem rito explícito.
- **Rito de 3 passos:** (1) backup verificado do banco; (2) ensaio em
  homologação/cópia; (3) execução explícita com trava de execução única antes de
  liberar a versão.
- **Reconciliação inicial:** conferir no banco real quais das 78 migrations já
  estão aplicadas; testar as pendentes (incluindo a atualização da tabela
  `queue_monitor`) em homologação; aplicar em janela rápida combinada.
- O worker, o `scheduler` e o `watchdog` nunca rodam migrations nem seeders.
- **Índices (`P1-C08`, `DEC-18`):** a migration `add_performance_indexes` é
  idempotente e aditiva; verifica `information_schema.statistics` e só cria o
  que não existe, sem duplicar as uniques de `self_evaluations`,
  `instructor_evaluations`, `courses` e `users.codpes`. Rode-a no mesmo rito de
  3 passos e confira `EXPLAIN` das listagens paginadas em homologação.
- O padrão do `.env.example` é `RUN_MIGRATIONS=false`. Em dev local, defina
  `RUN_MIGRATIONS=true` apenas no `.env` da máquina; nunca no Portainer de
  homologação/produção.
- Para rodar manualmente (com backup e ensaio prévios):
  ```sh
  make migrate
  # ou
  docker compose exec -T app php artisan migrate --force
  ```
- **Integridade referencial (`DEC-05`):** antes de aplicar migrations que
  convertem FKs para `ON DELETE RESTRICT` (a partir de `P0-C05`), execute o
  diagnóstico `database/diagnostics/orphans.sql` no banco alvo. A migration
  `harden_referential_integrity` para com relatório se encontrar órfãos ou
  duplicatas de avaliações/cursos. O `down()` recria os cascades originais e é
  destinado **apenas a rollback de desenvolvimento**; em produção, prefira
  restaurar o backup verificado.
- Seeders: `make seed` (bloqueado quando `DEPLOY_ENV=prod`).
- **Falha rápida de configuração:** em `APP_ENV=production`, o boot valida
  `APP_DEBUG=false`, `APP_KEY`, `CERTIFICATE_SECRETARIA_EMAIL` e
  `EXTERNAL_REPORT_TOKEN`; corrija as variáveis no Portainer antes de reiniciar
  `app`, `worker`, `scheduler` e `watchdog`.

Healthcheck:

```sh
make health
# ou, dentro do container web:
docker compose exec -T web sh /usr/local/bin/healthcheck.sh
```

`/up` é **apenas liveness** (nginx + php-fpm + bootstrap) e não prova
prontidão. A prontidão real fica em `/ready`, que devolve 200 somente com banco
e fila respondendo, e 503 caso qualquer dependência esteja indisponível. O
healthcheck do compose consulta os dois endpoints dentro do nginx
(`http://127.0.0.1:${WEB_PORT}/up` e `/ready`) enviando o `Host` permitido pelo
`TrustHosts` (derivado de `APP_URL`, ou `HEALTHCHECK_HOST`). O serviço `app`
usa `php artisan monitoria:health --readiness` e o `web` só sobe com `app`
saudável. A verificação interna completa é feita por:

```sh
docker compose exec -T app php artisan monitoria:health
docker compose exec -T app php artisan monitoria:health --readiness
docker compose exec -T scheduler php artisan monitoria:health --scheduler-only
```

`monitoria:health` valida banco, fila, storage, heartbeat e `failed_jobs` (o `--deep` continua aceito por compatibilidade).
O `scripts/healthcheck.sh` aceita `--liveness`, `--readiness` e `--deep`
(exige PHP/artisan); o modo padrão valida liveness e readiness (`DEC-20`,
`P0-C16`, `DTC-003`).

**Perfil de estado compartilhado e timeouts (`DOS-006`, `DTC-003`):**
`REPLICA_COUNT=1` é o perfil single-server documentado; o teto é a capacidade
do host (workers FPM) e o plano de continuidade é o backup/restore de
`RGN-014`. Com `REPLICA_COUNT>=2`, sessão/cache/locks passam a Redis e arquivos
a S3 (ou NFS com `FILESYSTEM_DRIVER=shared`); `DB_CONNECT_TIMEOUT` limita a
abertura da conexão e o bulkhead por rota é configurado por
`BULKHEAD_*_PER_MINUTE` em `config/monitoria.php`.

Smoke test mínimo após deploy:

```sh
curl -fsS https://<dominio-publico>/up
curl -fsS https://<dominio-publico>/ready
curl -fsSI https://<dominio-publico>/ | head
docker compose exec -T app php artisan queue:failed
docker compose exec -T app php artisan monitoria:alerts --dry-run
```

## 8. Backup e restore

Scripts:

- `scripts/backup-full.sh` / `scripts/restore-full.sh` (banco + `storage/app`, cifrados, com HMAC e offsite).
- `scripts/backup-db.sh` / `scripts/restore-db.sh` (somente banco, mantidos para operações pontuais).
- `scripts/tests/test_backup_full.sh` (ensaio CTN-019 em diretório temporário, sem banco).
- `scripts/tests/test_restore_rto.sh` (drill CTN-020 com medição de RTO/RPO e evidência datada).

Alvos:

```sh
make db-check
make backup-db
make restore-db FILE=storage/backups/monitoria-<env>-<db>-YYYYmmdd-HHMMSS.sql.gz
make backup-full
make restore-full DIR=storage/backups/monitoria-<env>-YYYYmmdd-HHMMSS.tar.gz.enc
make backup-rto
```

O `backup-full.sh` cria
`${BACKUP_DIR}/<projeto>-<env>-<timestamp>.tar.gz.enc` (AES-256-CBC/PBKDF2)
com o dump do banco, `storage-app.tar.gz`, `manifest.json` (SHA-256 e tamanho
de cada artefato) e `manifest.json.hmac`. O `.env` **não** entra no pacote:
os segredos vivem no cofre/Portainer. O `.sha256` externo e o `.meta.json`
(cifra/iterações) acompanham o pacote. O `restore-full.sh` decifra com a chave
do cofre, valida o **HMAC** e todos os SHA-256 antes de escrever, restaura o
banco, extrai os arquivos, valida a assinatura `%PDF` de um PDF e roda
`monitoria:health`. Use `--dry-run` para validar sem alterar nada e
`--files-only` para restaurar apenas arquivos.

Variáveis de cifra/offsite (Portainer; prefira arquivos de segredo):

| Variável | Uso |
| --- | --- |
| `BACKUP_ENCRYPTION_KEY` / `BACKUP_ENCRYPTION_KEY_FILE` | Chave simétrica da cifra (obrigatória; o arquivo deve vir de fora do host). |
| `BACKUP_HMAC_KEY` / `BACKUP_HMAC_KEY_FILE` | Chave do HMAC do manifest (padrão: derivada da chave de cifra). |
| `BACKUP_OFFSITE_DEST` | Diretório montado (ex.: `/mnt/offsite`) ou `rclone:<remote>:<path>`. |
| `BACKUP_OFFSITE_REQUIRED` | `1` exige offsite; em `DEPLOY_ENV=prod` já é obrigatório. |
| `BACKUP_RTO_HOURS` / `BACKUP_RPO_HOURS` | Limiares do drill (padrão 8 h / 24 h). |
| `BACKUP_KDF_ITERATIONS` | Iterações PBKDF2 (padrão 200000; registrado no `.meta.json`). |

Falha de cifra ou de envio offsite **interrompe** o backup com exit != 0.

Agendamento diário (systemd; cron equivalente com a mesma linha de comando):

```ini
# /etc/systemd/system/monitoria-backup.service
[Unit]
Description=Backup cifrado do Sistema de Monitoria
After=docker.service

[Service]
Type=oneshot
WorkingDirectory=/opt/monitoria
EnvironmentFile=/etc/monitoria/backup.env
ExecStart=/usr/bin/make backup-full
```

```ini
# /etc/systemd/system/monitoria-backup.timer
[Unit]
Description=Backup diário do Sistema de Monitoria

[Timer]
OnCalendar=*-*-* 02:30:00
Persistent=true

[Install]
WantedBy=timers.target
```

`/etc/monitoria/backup.env` deve apontar `BACKUP_ENCRYPTION_KEY_FILE`,
`BACKUP_HMAC_KEY_FILE` e `BACKUP_OFFSITE_DEST` para segredos/armazenamento
gerenciados fora do host. **Guarde uma cópia de recuperação da chave no
cofre** (`RRS-006`): sem ela o pacote é irrecuperável.


Regras e política oficial (`DEC-10` / `RGN-014`):

- **Escopo do backup diário automatizado:** **banco de dados + volume de
  arquivos `storage/app`** (históricos escolares em PDF e editais), cifrado
  com chave fora do host e manifest com HMAC; os segredos de ambiente são
  recuperados do cofre/Portainer, não do pacote.
- **Cópia fora do servidor:** o pacote cifrado deve ser depositado em
  storage/servidor secundário do IME, nunca apenas no servidor principal.
  O cron/systemd diário chama `scripts/backup-full.sh` com `BACKUP_OFFSITE_DEST`.
- O `backup-db.sh` lê `DB_*`/`DATABASE_URL`, usa senha por
  `MYSQL_PWD`/`PGPASSWORD`, compacta (`.sql.gz`) e gera checksum `.sha256`; o
  `backup-full.sh` orquestra esse script e não imprime senha/conteúdo do `.env`.
- Retenção por `BACKUP_RETENTION_DAYS` (padrão 14) para pacotes cifrados.
- O restore exige confirmação; em produção exige também `--confirm-prod`; não
  apaga o backup.
- **Metas operacionais obrigatórias:** **RTO ≤ 8 horas** e **RPO ≤ 24 horas**.
  O drill `make backup-rto` compara os valores medidos com esses limiares e
  falha quando excedidos.
- **Ensaio de restauração:** **obrigatório a cada trimestre** (`RGN-014`), em
  homologação/teste, validando a volta do banco **e** a abertura dos PDFs;
  recomenda-se executá-lo também antes da abertura das inscrições. Cada
  execução grava
  `docs/deploy/evidencias/restore-AAAA-MM-DD.md` com RTO/RPO medidos.
- O backup do projeto **complementa** o backup central da infraestrutura; não o
  substitui.

**Implementado no `ETP-023`:** `scripts/backup-full.sh` e
`scripts/restore-full.sh` cobrem banco + `storage/app` com cifra
AES-256-CBC/PBKDF2, manifest HMAC-SHA256, checksums, envio offsite e exclusão
do `.env`. O drill `scripts/tests/test_restore_rto.sh` restaura um dump em
ambiente isolado, mede RTO/RPO e grava a evidência datada. A gestão da chave
(`RRS-006`) exige cópia de recuperação no cofre: a perda da chave inviabiliza
o restore.

## 9. Rotação de segredos

1. Atualizar o valor no Portainer (não no repositório).
2. Reiniciar `app`, `worker`, `scheduler` e `watchdog`, além de `web` se necessário.
3. **Limpar/regenerar o cache de configuração** após a rotação:
   ```sh
   docker compose exec -T app php artisan config:clear
   docker compose exec -T app php artisan config:cache
   docker compose exec -T worker php artisan config:clear
   docker compose exec -T worker php artisan config:cache
   docker compose exec -T scheduler php artisan config:clear
   docker compose exec -T scheduler php artisan config:cache
   docker compose exec -T watchdog php artisan config:cache
   ```
   Sem isso, variáveis antigas podem continuar em uso (`DIV-CTR-008`, `TEC-09`).
   Enquanto o `scheduler` não existir no compose, os comandos a ele são ignorados.
4. Validar login, fila, e-mail, agendamento, relatório externo e healthcheck.
5. Registrar data, responsável e segredo rotacionado.

`APP_KEY`: rotacionar invalida sessões/cookies e dados criptografados com a
chave antiga; fazer em janela de manutenção. Consulte
`docs/SEGREDOS_ROTACAO.md`.

**Sentry/GlitchTip e alertas:** ao trocar o DSN, reinicie `app`, `worker`,
`scheduler` e `watchdog` e valide um evento de teste. `TECH_ALERT_EMAIL` não é segredo, mas
deve apontar para caixa institucional monitorada; confirme que os dados
pessoais continuam desativados (`send_default_pii=false`, fixo no código) e
os breadcrumbs SQL desativados após qualquer mudança. Nunca registre o DSN ou
tokens no repositório.

## 10. Branches

- A branch atual é a branch alvo: `homolog/laravel-13-hardening`.
- `main` é a referência estável.
- As demais branches são temporárias.
- Não existe `docs/deploy/BRANCHES.md` nem documento vivo de mapeamento.
- Dependência de tema: `uspdev/laravel-usp-theme` vem de
  `https://github.com/ime-usp-br/laravel-usp-theme.git`, com commit
  `ee57f53cbf3fc95ad0ed68b5ab6d31cc64cd604e` travado no `composer.lock`
  (`DEC-24`); forks pessoais não são usados.

## 11. Produção temporária e cutover

**Produção temporária não alterada.** A URL pública conhecida é
`https://monitoria.ime.usp.br`, mas a branch e a infraestrutura exatas da
produção atual **não foram identificadas** apenas pelo repositório. Nenhuma
alteração foi feita nessa produção.

Se a produção estiver em outra branch e/ou outra infraestrutura, trate-a como
temporária. Plano de cutover (somente após autorização da infra):

1. Congelar escrita e gerar backup do banco de produção.
2. Validar migrations e smoke test em homologação com a branch alvo.
3. Publicar a imagem/tag da branch alvo e criar a stack `monitoria-prod` no
   Portainer com as variáveis de produção.
4. Validar DNS do banco, healthcheck de readiness (`/ready`) e liveness (`/up`) na nova stack.
5. Alterar o Proxy Host do NPM para `monitoria-prod-web:8080`.
6. Rodar smoke test completo (login USP, filas, e-mail, relatórios).
7. Rollback: reapontar o NPM para a stack antiga; se necessário, restaurar o
   backup de produção com `scripts/restore-db.sh --confirm-prod`.

Não trate a produção temporária como produção canônica.

## 12. Troubleshooting

| Sintoma | Causa provável | Ação |
|---|---|---|
| `ERRO: DB_HOST='...' não é permitido` | `DB_HOST` é `db`/`mysql`/`localhost`/nome de serviço | Usar o domínio do banco externo. |
| `banco ... não respondeu` | DNS, firewall, credenciais ou banco não criado | Validar `getent hosts`, `make db-check`, pedir à infra. |
| `/up` retorna 502 | `app` não subiu (migration/config) | `docker compose logs app`; corrigir e reiniciar. |
| Healthcheck falha | nginx sem `app` saudável ou porta errada | Conferir `WEB_PORT` e logs de `app`/`web`. |
| NPM retorna 502 | alias/porta errados ou rede `web` ausente | Conferir alias `monitoria-<env>-web` e `docker network inspect web`. |
| Permissão em `storage` | volume com dono incorreto | Conferir o volume `app-storage`; o container roda como `www-data`. |
| Configuração antiga após trocar variável | cache de config do Laravel | Reiniciar `app`, `worker`, `scheduler` e `watchdog` (com `WARM_CACHE=true` o cache é regerado). |
| Worker não processa | fila/DB ou worker parado | `docker compose logs worker`; validar `QUEUE_CONNECTION`; `php artisan monitoria:health`. |
| `failed_jobs` crescendo | job com erro definitivo ou timeout | `php artisan queue:failed`; corrigir a causa; `php artisan queue:retry all`; conferir `TECH_ALERT_EMAIL` e o canal `alerts`. |
| Agendador não executou | `scheduler` parado, heartbeat velho ou sem trava | `docker compose ps scheduler watchdog`; `php artisan monitoria:health --scheduler-only`; `php artisan monitoria:alerts --scheduler-only --dry-run`; conferir `storage/framework/scheduler.last-run` e logs de `scheduler`/`watchdog` (`DEC-20`/`DTC-007`). |
| Backup completo falhou | banco inacessível, `BACKUP_DIR` sem permissão, `python3`/`tar` ausente | `make backup-full`; conferir `BACKUP_DIR`, `scripts/backup-db.sh` e logs; nunca usar `set -x` com credenciais. |
| Restore recusou o pacote | SHA-256/tamanho divergente ou manifest ausente | Rodar `scripts/restore-full.sh --dry-run <dir>` e comparar o `manifest.json` com os arquivos. |

### 12.1 Guia rápido de diagnóstico e resposta a incidentes

**1. Banco de dados fora (`ERRO: banco ... não respondeu`, 500 em massa):**

1. `docker compose exec -T app getent hosts "$DB_HOST"` e `make db-check`.
2. Conferir firewall, DNS e disponibilidade do MariaDB com a infraestrutura.
3. Se o banco voltou, reiniciar `app`, `worker`, `scheduler` e `watchdog`;
   validar `/ready`, `/up` e o agendamento.
4. Se houver corrupção/perda, acionar restore do backup mais recente e validar
   a aplicação antes de reabrir.

**2. Replicado indisponível (login/busca de pessoas falhando):**

1. Testar conectividade Sybase (`REPLICADO_*`) e credenciais.
2. Confirmar que usuários já cadastrados continuam com papéis e acesso.
3. Ações que exigem consulta inédita devem exibir aviso amigável; não remover
   papéis por erro de indisponibilidade (`DEC-12`).

**3. Fila parada (`failed_jobs` crescendo, e-mails não saem):**

1. `docker compose logs worker`; verificar `QUEUE_CONNECTION`.
2. Reprocessar falhas com `php artisan queue:retry all` após corrigir a causa.
3. Confirmar que `QUEUE_RETRY_AFTER` (3900s) é maior que o `--timeout` do
   worker (3600s) e que o `stop_grace_period` de 90s não está matando jobs
   longos (`DEC-20`).
4. Conferir `php artisan monitoria:health` (fila, `failed_jobs`) e o canal
   `alerts`/`TECH_ALERT_EMAIL`.

**4. SMTP/e-mail com falha:**

1. Conferir `MAIL_*`, credenciais e conectividade com o servidor SMTP.
2. Validar envio de teste e a caixa de saída da Secretaria (`DEC-13`).
3. Reenviar apenas os destinatários com status *Erro*.

**5. Disco cheio / storage sem permissão:**

1. `df -h` e `du -sh storage/app storage/logs`.
2. Conferir dono do volume `app-storage` (container roda como `www-data`).
3. Aplicar rotação/limpeza de logs (30–90 dias) e remover PDFs temporários
   conforme a política de retenção (`DEC-05`).
4. Validar abertura de históricos e editais após a limpeza.

**6. Agendador não executou / fechamento atrasado:**

1. Conferir o serviço `scheduler`, o serviço externo `watchdog` e
   `php artisan schedule:list` (não deve conter `monitoria:alerts`).
2. Executar `php artisan schedule:run` manualmente e confirmar o fechamento.
3. Verificar o catch-up: períodos vencidos devem ser concluídos na próxima
   execução (`DEC-07`); e-mails agendados perdidos são recuperados dentro de
   `SCHEDULED_EMAIL_CATCH_UP_MINUTES` sem duplicar (`scheduled_email_dispatches`).
4. Validar o dead-man's switch: `docker compose logs watchdog`,
   `php artisan monitoria:alerts --scheduler-only` e
   `stat storage/framework/scheduler.last-run`.

**7. Erro 500 recorrente / alerta técnico:**

1. O handler global envia `NotifyTechnicalAlert` para `TECH_ALERT_EMAIL` e grava
   no canal `alerts`; a mensagem traz `correlation_id`, rota e classe da exceção
   (sem payload, cookies, SQL ou `codpes`).
2. Localizar a requisição pelo `X-Request-Id` nos logs (`storage/logs` ou
   stdout) e no Sentry/GlitchTip.
3. Confirmar que os dados pessoais continuam desativados
   (`send_default_pii=false`, fixo no código) e os breadcrumbs SQL estão
   desativados; o `SentryScrubber` remove request/user/extra mesmo se o DSN
   estiver configurado.
4. Alertas repetidos são deduplicados por 15 min; ajuste
   `TECH_ALERT_DEDUPE_MINUTES` apenas se necessário.

**8. Logs crescendo / disco:**

1. `df -h` e `du -sh storage/logs`.
2. Garantir `LOG_DAILY_DAYS` entre 30 e 90 (padrão 60) e que o container usa
   `LOG_CHANNEL=stderr` ou `daily`.
3. Executar `php artisan monitoria:prune-operational-data --dry-run` e conferir
   a rotação de `storage/logs/replicado.log`; o agendamento diário remove
   artefatos regeneráveis e rotações antigas.
4. Remover logs antigos do volume apenas após backup/rotação; nunca apagar
   `storage/app` ou PDFs sem conferir a política de retenção (`DEC-05`).

## 13. O que é manual

- Criação das stacks no Portainer.
- Preenchimento das variáveis/segredos no Portainer.
- Aprovação do ambiente `release` no GitHub antes da publicação da tag
  imutável; sem aprovação não há artefato publicado.
- Deploy/rollback no Portainer usando a tag do manifesto de release, com o
  registro correspondente no artefato do CI (ou `make deploy`/`make rollback`
  quando o caminho por CLI for adotado).
- Proxy Hosts, TLS e HSTS no NPM (contrato em `deploy/iac/npm/`).
- DNS dos domínios públicos e do banco.
- Banco, usuário, permissões e backup central na infraestrutura.
- Monitoramento leve e alertas automáticos (`DEC-20`): erros 500, `failed_jobs` e
  ausência de execução do agendador, via Sentry/GlitchTip (`send_default_pii =
  false`) ou e-mail técnico; `/up` como liveness e `/ready` como readiness; logs com rotação de 30 a 90 dias,
  identificador de correlação por requisição e sem dados pessoais sensíveis.
- Autorização e execução do cutover de produção.

## 14. Não identificado no repositório

- Domínios reais de dev e homologação.
- Domínios reais dos bancos por ambiente.
- Branch e infraestrutura exatas da produção atual.
- Responsáveis e janela de cutover.

**Já definido (`DEC-10`):** RTO de 4 a 8 horas e RPO de até 24 horas para a
operação em servidor único, com backup diário de banco + `storage/app` + variáveis
de ambiente (equivalente ao `.env` do Portainer) copiado fora do servidor e
ensaio semestral de restauração.

Substitua esses itens pelas informações fornecidas pela infraestrutura antes
do deploy.
