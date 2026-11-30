
<br />
<div align="center">
  <a href="https://monitoria.ime.usp.br">
    <img src="storage/app/images/logo_ime_vert.jpg" alt="Logo" width="150" height="150">
  </a>

  <h3 align="center">Sistema de Monitoria</h3>

</div>


## Sobre o Projeto

O Sistema de Monitoria faz a **gestão acadêmica e administrativa do Programa de Monitoria do IME-USP**: oferta de turmas, solicitação docente, inscrição discente, seleção pela Comissão, confirmação do aluno, registro de frequência, avaliações, relatórios e emissão do **Atestado de Monitoria**.

Sobre bolsas, o sistema registra apenas:

- se a monitoria é **bolsista (remunerada)** ou **voluntária**;
- a **declaração informativa de outras bolsas externas** (PAE, PEEG, PAPI, Pós do IME, Outras) feita na inscrição/solicitação.

Controle financeiro, valores em reais, cotas orçamentárias, folha de pagamento e fonte pagadora **ocorrem fora do sistema**, nos processos e sistemas próprios da USP. O Sistema de Monitoria não gerencia a distribuição financeira das bolsas (`DEC-01`).

A interface é oficialmente **monolíngue em português do Brasil (`pt_BR`)** e segue
conformidade prática **WCAG 2.1/2.2 Nível AA** nos fluxos principais: navegação
por teclado, rótulos associados, contraste legível, foco visível, tabelas com
cabeçalho, modais com `role="dialog"`, mensagens de erro por campo e páginas de
erro em português (`DEC-22`, `TEC-11`).

O edital de cada período letivo fica em um **link `GET` estável e
compartilhável por semestre** (`/schoolterms/{schoolterm}/edital`), sem `POST`
com caminho de pasta e sem expor o caminho interno do storage (`DEC-23`).

Nomes internos legados que já funcionam são preservados de propósito: a coluna
`schoolterm_id` e a rota `/schoolRecords` não são renomeadas (`DEC-25`).

## Licença e modelo de distribuição

O Sistema de Monitoria é **de uso interno e proprietário do IME-USP**. O projeto
não é software de código aberto e **não pode ser distribuído como MIT**
(`DOS-029`, `RGN-020`). A declaração `license: MIT` foi removida de
`composer.json`, que passa a declarar `license: proprietary`; o texto de uso
interno está em [`LICENSE`](LICENSE).

O parecer jurídico sobre o modelo de distribuição, as obrigações decorrentes das
dependências de terceiros (incluindo as licenças GPL) e o texto definitivo da
licença está registrado na pendência `PND-014` (`RRS-009`). Até a conclusão
desse parecer, qualquer publicação ou distribuição permanece bloqueada.

<br />

## Deploy (dev, homologação e produção)

O deploy padrão usa **Portainer + Nginx Proxy Manager (NPM) + banco externo por
domínio**. Existe uma única stack de aplicação (`docker-compose.yml`) para os
três ambientes; as diferenças ficam apenas nas variáveis configuradas no
Portainer. Não há `.env` no servidor, banco ou Redis dentro da stack, portas
publicadas ou bind mount de código.

A operação é oficialmente em **servidor único** (`DEC-10`, `RRS-010`). A stack
inclui um serviço `web` (nginx), um serviço `app` (php-fpm), um `worker` de fila
e um serviço **`scheduler` dedicado** (`DEC-07`, `P0-C15`) que executa
`php artisan schedule:work` com `withoutOverlapping`, `onOneServer` e trava
`Cache::lock`. O `SchoolTermClosureService` faz **catch-up idempotente**: um
semestre vencido enquanto o serviço esteve fora é encerrado no próximo ciclo,
convertendo monitorias `Ativo` em `Concluído` e registrando a auditoria. O
healthcheck do scheduler usa o heartbeat `storage/framework/scheduler.last-run`.

**Perfil de estado compartilhado (`DOS-006`, `DTC-003`):** `REPLICA_COUNT=1`
mantém o perfil single-server documentado (sessão/cache/arquivos locais); o
teto é o número de workers do PHP-FPM e o plano de continuidade é o backup
diário + restore trimestral (`RGN-014`). Com `REPLICA_COUNT>=2`, sessão, cache
e locks passam automaticamente para Redis e os arquivos para S3 (ou NFS via
`FILESYSTEM_DRIVER=shared` e `SHARED_STORAGE_PATH`) — nunca use arquivo local
com duas réplicas. O cliente Redis (`predis/predis`) e o adaptador S3
(`league/flysystem-aws-s3-v3`) já estão em `require`, então o perfil escalado é
executável sem extensão PECL. `DB_CONNECT_TIMEOUT` limita a abertura de conexão
e o `config/monitoria.php` define o bulkhead por rota (teto por usuário/IP e rota).

- Contrato operacional: [`docs/deploy/README.md`](docs/deploy/README.md)
- Variáveis (copiável para o Portainer): [`.env.example`](.env.example)
- Stack de testes isolada: `docker-compose.test.yml`
- Legado arquivado (não usar): [`docs/deploy/_legacy/`](docs/deploy/_legacy/)

Comandos locais:

```bash
cp .env.example .env      # opcional, apenas para uso local
make config               # valida o compose com .env.example
make up                   # sobe app + worker + scheduler + web
make health               # valida liveness (/up) e readiness (/ready) via nginx
make scheduler-status     # status/logs do serviço scheduler
make test                 # suíte PHPUnit com banco efêmero isolado
make backup-db            # backup do banco externo do ambiente atual
make backup-full          # backup completo (banco + storage/app + .env + manifest)
make restore-full DIR=... # restore verificado do backup completo
```

**E-mail em desenvolvimento:** não existe redirecionamento global de e-mails
(`MAIL_DEV_TEST` foi removido). Para inspecionar mensagens localmente, use
**Mailpit** (`MAIL_HOST=mailpit`, `MAIL_PORT=1025`) ou o mailer `array`/`log`
da suíte de testes. Emails reais só saem com o SMTP configurado no ambiente.

**Validação de configuração no boot:** com `APP_ENV=production`, a aplicação
falha ao iniciar se `APP_DEBUG=true`, se `APP_KEY` estiver vazia ou se faltarem
`CERTIFICATE_SECRETARIA_EMAIL` (atestados) e `EXTERNAL_REPORT_TOKEN` (relatório
externo). A mensagem de erro indica o campo ausente, sem expor segredos.

**Backup e continuidade (`DEC-10`, `P0-C16`):** um único comando gera um backup
verificável de **banco + `storage/app` (PDFs/editais) + `.env`**:

```bash
make backup-full            # ou: docker compose exec -T app bash scripts/backup-full.sh
make restore-full DIR=storage/backups/monitoria-prod-20260101-120000
bash scripts/tests/test_backup_full.sh   # ensaio sem banco, em diretório temporário
```

O diretório `${BACKUP_DIR}/<projeto>-<env>-<timestamp>/` contém `manifest.json`
com SHA-256 e tamanho de cada artefato. `scripts/restore-full.sh` valida os
checksums, restaura o banco, extrai `storage/app`/`.env`, confere a assinatura
`%PDF` de um arquivo e executa `monitoria:health --deep`. Nunca imprime senha ou
conteúdo do `.env`. A meta operacional é **RTO de 4 a 8 horas** e **RPO de até
24 horas**, com **um ensaio de restauração por semestre**; a cópia deve ser
depositada **fora do servidor principal** (storage/servidor secundário do IME),
com proteção de acesso/criptografia.

**Migrations em produção (`DEC-08`):** deploys apenas de código são diretos.
Alterações de esquema usam o rito de 3 passos (backup verificado → ensaio em
homologação → execução explícita com trava), com `RUN_MIGRATIONS=false` no boot
de produção. O detalhamento está em [`docs/deploy/README.md`](docs/deploy/README.md).

O `DB_HOST` deve ser sempre o domínio do banco externo daquele ambiente
(`db-dev.<dominio>`, `db-homolog.<dominio>` ou `db.<dominio>`), nunca `db`,
`mysql` ou `localhost`.

<br />

## Implementação

Clone o repositório

    git clone https://github.com/ime-usp-br/monitoria.git
    
Instale as dependências

    composer install

O tema visual `uspdev/laravel-usp-theme` é consumido do espelho institucional
[`ime-usp-br/laravel-usp-theme`](https://github.com/ime-usp-br/laravel-usp-theme)
com commit travado no `composer.json`/`composer.lock` (`DEC-24`). Não use forks
pessoais.

Restaure o arquivo de configuração

    cp .env.example .env
    
Além de configurar o banco de dados e o serviço de e-mail, você precisara configurar <a href="https://github.com/uspdev/senhaunica-socialite">senhaunica-socialite</a>

    # SENHAUNICA-SOCIALITE ######################################
    # https://github.com/uspdev/senhaunica-socialite
    SENHAUNICA_KEY=
    SENHAUNICA_SECRET=
    SENHAUNICA_CALLBACK_ID=

    # URL do servidor oauth no ambiente de dev (default: no)
    #SENHAUNICA_DEV="https://dev.uspdigital.usp.br/wsusuario/oauth"

    # URL do servidor oauth para uso com senhaunica-faker
    #SENHAUNICA_DEV="http://127.0.0.1:3141/wsusuario/oauth"

    # Esses usuários terão privilégios especiais
    #SENHAUNICA_ADMINS=11111,22222,33333
    #SENHAUNICA_GERENTES=4444,5555,6666

    # Se os logins forem limitados a usuários cadastrados (onlyLocalUsers=true),
    # pode ser útil cadastrá-los aqui.
    #SENHAUNICA_USERS=777,888

    # Se true, os privilégios especiais serão revogados ao remover da lista (default: false)
    #SENHAUNICA_DROP_PERMISSIONS=true

    # Habilite para salvar o retorno em storage/app/debug/oauth/ (default: false)
    #SENHAUNICA_DEBUG=true

    # SENHAUNICA-SOCIALITE ######################################
    
Configure as variaveis do <a href="https://github.com/uspdev/replicado">replicado</a>

    REPLICADO_HOST=
    REPLICADO_PORT=
    REPLICADO_DATABASE=
    REPLICADO_USERNAME=
    REPLICADO_PASSWORD=
    REPLICADO_SYBASE=
    
    # Caminho do log do replicado. Use um diretório gravável pelo usuário do
    # web e do worker (ex.: storage/logs). O padrão /tmp/replicado.log costuma
    # gerar "Permission denied" em produção sem Docker, onde web e worker rodam
    # com usuários diferentes (www-data x root). Se não for informada, a
    # aplicação usa automaticamente storage/logs/replicado.log.
    REPLICADO_PATHLOG=storage/logs/replicado.log
    
Gere uma nova chave

    php artisan key:generate
    
Crie as tabelas do banco de dados

    php artisan migrate --seed
    
Instale o supervisor

    apt install supervisor
    
Copie o arquivo de configuração do supervisor, lembre-se de alterar o diretório do projeto

    cp supervisor.conf.example /etc/supervisor/conf.d/laravel-worker.conf
    

Indique ao supervisor que há um novo arquivo de configuração

    supervisorctl reread
    supervisorctl update
    
Informe no arquivo .env que o supervisor foi configurado

    IS_SUPERVISOR_CONFIG=true

Instale os pacotes LaTeX para gerar os relatórios

    sudo apt install texlive texlive-latex-extra texlive-lang-portuguese

## Comandos Artisan

### Saúde operacional

    php artisan monitoria:health
    php artisan monitoria:health --readiness
    php artisan monitoria:health --deep
    php artisan monitoria:health --scheduler-only

Valida banco, fila, armazenamento, heartbeat do scheduler e `failed_jobs` recentes.
`--readiness` valida apenas banco e fila (prontidão; usado pelo healthcheck do
serviço `app`). `--deep` é mantido por compatibilidade (o modo padrão já é
completo); `--scheduler-only` é usado pelo healthcheck do serviço `scheduler`.
O endpoint `/up` é apenas liveness; a prontidão HTTP fica em `/ready`.

    php artisan monitoria:alerts --dry-run

Alerta `failed_jobs` e agendador inativo (heartbeat > 26h); o scheduler executa
o comando de hora em hora. Sem `TECH_ALERT_EMAIL`, os alertas ficam no canal
`alerts`.

### Comparação de Turmas

Compare os professores das turmas entre o banco local e o sistema Replicado:

    php artisan report:compare-classes

**Opções:**
- `--format=table|json|csv` - Formato de saída (padrão: table)
- `--schoolterm=ID` - ID do período letivo específico (padrão: período Em Andamento, senão o mais recente)
- `--output=caminho` - Salvar relatório em arquivo
- `--detailed` - Mostrar diferenças detalhadas
- `--only-instructor-diffs` - Mostrar apenas diferenças de professores
- `--show-instructor-details` - Mostrar códigos e nomes completos dos professores

**Exemplos:**
```bash
# Relatório básico em tabela
php artisan report:compare-classes

# Relatório detalhado em JSON
php artisan report:compare-classes --format=json --detailed

# Apenas diferenças de professores
php artisan report:compare-classes --only-instructor-diffs

# Salvar em arquivo CSV
php artisan report:compare-classes --format=csv --output=relatorio.csv
```

### Sincronização de Professores

Sincronize os professores das turmas entre o banco local e o sistema Replicado de forma aditiva (apenas adiciona, nunca remove):

    php artisan sync:class-instructors

**Opções:**
- `--dry-run` - Visualizar mudanças sem aplicá-las (retorna JSON para frontend)
- `--schoolterm=ID` - ID do período letivo específico (padrão: período Em Andamento, senão o mais recente)
- `--class=ID` - Sincronizar apenas uma turma específica

**Exemplos:**
```bash
# Visualizar mudanças antes de aplicar (modo dry-run)
php artisan sync:class-instructors --dry-run

# Aplicar sincronização no período Em Andamento (ou no mais recente)
php artisan sync:class-instructors

# Sincronizar período específico
php artisan sync:class-instructors --schoolterm=21

# Sincronizar apenas uma turma
php artisan sync:class-instructors --class=123
```

**Resposta JSON do comando de sincronização:**

*Modo dry-run (--dry-run):*
```json
{
  "status": "preview",
  "school_term": {
    "id": 21,
    "period": "2° Semestre",
    "year": 2025
  },
  "summary": {
    "classes_analyzed": 204,
    "instructors_to_add": 47,
    "classes_affected": 46
  },
  "changes": [
    {
      "class_id": 123,
      "class_code": "2025222",
      "class_name": "Introdução à Computação",
      "current_instructors": [...],
      "instructors_to_add": [...]
    }
  ],
  "errors": []
}
```

*Modo produção (aplicar mudanças):*
```json
{
  "status": "completed",
  "school_term": {
    "id": 21,
    "period": "2° Semestre",
    "year": 2025
  },
  "summary": {
    "classes_processed": 46,
    "instructors_created": 8,
    "relationships_created": 47,
    "execution_time": "2.5s"
  },
  "results": [...],
  "errors": []
}
```

**⚠️ Importante:** O comando de sincronização é **aditivo apenas** - ele adiciona novos professores encontrados no Replicado, mas nunca remove professores existentes no banco local, mesmo que não estejam mais listados no Replicado.

### Importação de turmas pela tela

A tela de importação (**Turmas → Importar do Jupiter**) **sempre enfileira** o
job `ProcessGetSchoolClassesFromReplicado`:

- o controller `SchoolClassController@import` despacha o job e o progresso é
  consultado pelo monitor de filas;
- o job é `ShouldBeUnique` por período letivo (`$tries=1`, `timeout=3600`),
  evitando importações concorrentes;
- a importação é **aditiva**: turmas existentes são atualizadas, mas nunca
  apagadas; docentes e horários são anexados com `syncWithoutDetaching`,
  preservando vínculos manuais feitos pela Secretaria;
- falhas são registradas de forma explícita no monitor de filas/`failed()`.

`IS_SUPERVISOR_CONFIG` permanece apenas como telemetria/configuração histórica
e **não** alterna mais entre execução síncrona e fila. Nenhum código de runtime
chama `env()` diretamente; o valor vem de `config/monitoria.php`.

### Importação do banco antigo (CSV)

A importação web do banco antigo (`/olddb`, `OldDBController`,
`ProcessImportOldDB`, `ImportOldDBRequest`, view, rotas e item de menu) foi
**removida** (`DEC-09`). Não existe mais tela, rota, job, request ou link de menu
para upload de CSV.

Um eventual lote histórico residual deve ser tratado **uma única vez** por um
script controlado de linha de comando, executado fora do fluxo web, com backup
prévio e validação. O repositório não expõe esse fluxo pela interface nem por
rota autenticada.

## Qualidade e CI

A suíte PHPUnit roda em uma stack isolada (`docker-compose.test.yml`) com
MariaDB efêmero:

```bash
docker compose -f docker-compose.test.yml run --rm test
docker compose -f docker-compose.test.yml run --rm test vendor/bin/phpstan analyse --memory-limit=1G --no-progress
```

- **Larastan/PHPStan nível 5** com `phpstan-baseline.neon`: o legado não bloqueia,
  mas novos erros de tipo/nulos falham o CI (`DEC-21`).
- **Factories** de `Activity`, `ClassSchedule`, `Department`, `Enrollment`,
  `Frequency`, `Instructor`, `Recommendation`, `Requisition`, `SchoolRecord`,
  `SchoolTerm`, `SchoolClass`, `Selection` e `Student` preenchidas e cobertas por
  `FactoryFulfillmentTest`.
- **Fila e agendador reais:** `QueueSchedulerIntegrationTest` usa a conexão
  `database` com `queue:work --once` e executa `schedule:run` com relógio
  congelado, verificando fechamento de período e heartbeat.
- Sem testes tautológicos (`assertTrue(true)`) nem `skip` em fluxos P0;
  `FictitiousMonitorSeeder` recusa execução em `production`.
- **Acessibilidade** automatizada em `e2e/tests/test_accessibility.py` e
  `AccessibilityStaticTest` (idioma, landmarks, IDs, labels, tabelas, modais,
  ícones e limites/feedback de formulário).
- **CI:** Larastan antes do PHPUnit e imagem Node fixada por digest (`TEC-06`).

**Resultado do `P1-C11`:** 515 testes PHPUnit passando (2.530 asserções), PHPStan nível 5 sem erros fora da baseline e 218 testes Playwright passando; sem `skip` em fluxos P0.

## Testes E2E (Playwright)

A suíte E2E usa Playwright + pytest em um stack Docker descartável, com banco MariaDB 10.5 dedicado (compatível com o dump de produção), `senhaunica-faker` e Mailpit. A execução oficial é **somente em Chromium** (`DEC-25`).

```bash
./scripts/run_e2e.sh          # suíte completa
./scripts/run_e2e.sh -m p0    # somente jornadas críticas
E2E_KEEP_STACK=1 ./scripts/run_e2e.sh -k schoolterms
```

- Documentação: `docs/E2E_TESTS_DOCUMENTATION.md`.
- Matriz dos 253 cenários: `e2e/coverage.yaml`.
- Acessibilidade: `e2e/tests/test_accessibility.py` valida idioma, landmarks,
  tabelas com `thead`/`scope`, modais e mensagens reais de validação.
- Suporte E2E isolado em `tests/Support/E2e/` (`E2eSeed`, `FakeReplicadoDb`,
  `FreezeE2eClock`, `E2eServiceProvider`), carregado apenas com
  `APP_ENV=testing` + `E2E_MODE=true`; a imagem de produção usa
  `composer install --no-dev` e não autolocaliza o namespace `Tests\`.
- Fixtures do Replicado: `e2e/fixtures/replicado/`.
- Em kernels 7.x o ASE do `asedocker` sofre SIGSEGV; por isso o padrão é `E2E_REPLICADO_FAKE=true` (fixtures JSON geradas pelo `e2e:seed`).
- Artefatos de falha ficam em `e2e/artifacts/`.
