<div align="center">
  <a href="https://monitoria.ime.usp.br">
    <img src="storage/app/images/logo_ime_vert.jpg" alt="Logo IME-USP" width="150" height="150">
  </a>
  <h3 align="center">Sistema de Monitoria — IME-USP</h3>
</div>

Sistema web para gerenciar o ciclo semestral de bolsas e vagas de monitoria das disciplinas de graduação do Instituto de Matemática e Estatística da Universidade de São Paulo (IME-USP).

O sistema cobre:
1. **Períodos Letivos (`SchoolTerm`):** abertura de semestres, upload de edital e controle das janelas de solicitação, inscrição e avaliação.
2. **Turmas e Docentes (`SchoolClass`, `Instructor`):** importação de turmas e horários do sistema Júpiter/Replicado e sincronização de ministrantes.
3. **Solicitação de Monitores (`Requisition`):** registro da demanda de vagas, prioridade, atividades atribuídas e alunos indicados por docente.
4. **Inscrição de Alunos (`Enrollment`, `SchoolRecord`):** envio obrigatório de histórico escolar em PDF e inscrição agrupada por código de disciplina (`coddis`).
5. **Seleção e Monitoria (`Selection`, `TutorController`):** eleição de monitores (inscritos ou não inscritos), controle de voluntariado, preterição e desligamento.
6. **Frequência Mensal (`Frequency`):** registro de presença pelos docentes responsáveis (via sistema ou link assinado por e-mail) a partir do dia 20 de cada mês ativo.
7. **Avaliações (`SelfEvaluation`, `InstructorEvaluation`):** relatórios de atividades dos monitores e avaliações feitas pelos docentes.
8. **Atestados e Relatórios (`CertificateController`, `ReportController`):** geração de atestados em PDF via LaTeX (com fluxo de solicitação à Secretaria para assinatura no USP ASSINA) e relatórios estatísticos semestrais com gráficos gerados em Python.

---

## Mapa da Documentação Oficial

A documentação técnica e operacional do projeto está dividida por público-alvo em `docs/`:

| Documento | Público-Alvo | Conteúdo Principal |
|---|---|---|
| [`docs/regras-de-negocio-e-dados.md`](docs/regras-de-negocio-e-dados.md) | Desenvolvedores, Secretaria e Comissão | Ciclo semestral, máquina de estados (`Selection.sitatl`), matriz real de papéis/permissões, regras por módulo, diagrama ER, dicionário de dados e tratamento de dados pessoais (PII). |
| [`docs/arquitetura-e-integracoes.md`](docs/arquitetura-e-integracoes.md) | Desenvolvedores e Mantenedores | Arquitetura do monólito Laravel, filas/jobs (`queue-monitor`), agendador (`Console/Kernel.php`), integrações (`Replicado`, `SenhaÚnica`, `LaraTeX`, `Python/create_graphs.py`, `Sentry`), endpoints JSON e arquitetura de testes (`ReplicadoStubs`). |
| [`docs/operacao-e-deploy.md`](docs/operacao-e-deploy.md) | Infraestrutura, DevOps e Operação | Inventário completo de variáveis `.env`, deploy via Docker Compose vs. VM com Supervisor + Cron, playbooks operacionais (e-mails, certificados, importação de banco legado, backups) e tabela de Troubleshooting. |

> **Nota sobre documentação legada e rascunhos:**
> - Os documentos anteriores (`docs/TECHNICAL_DOCUMENTATION.md` e `docs/SCENARIO_TESTS_DOCUMENTATION.md`) foram movidos para `docs/_legado/` apenas para histórico e substituídos pelos três guias acima.
> - O arquivo `.kilo/plans/1787573556332-etapa-confirmacao-eleicao-monitores.md` é um rascunho de planejamento ainda **não implementado** no código-fonte (os status `Selecionado` e `Recusado` não existem em produção).

---

## Stack Técnica Real

| Camada | Tecnologia / Versão no Repositório | Evidência |
|---|---|---|
| **Runtime PHP** | PHP `7.4-fpm` (container) · manifesto aceita `^7.3\|^8.0` | `Dockerfile:1`, `composer.json:8` |
| **Extensões PHP** | `pdo_mysql`, `pdo_dblib` (FreeTDS/Sybase), `gd`, `mbstring`, `exif`, `pcntl`, `bcmath`, `zip` | `Dockerfile:18-31` |
| **Framework Web** | Laravel `v8.83.23` (`^8.75`) | `composer.json:12`, `composer.lock` |
| **Autenticação e RBAC** | `uspdev/senhaunica-socialite` `4.3.2` + `spatie/laravel-permission` `4.4.3` | `composer.json:23`, `config/senhaunica.php` |
| **Integração Acadêmica** | `uspdev/replicado` `1.13.2` (`^1.10`) | `composer.json:22` |
| **Tema e UI** | `uspdev/laravel-usp-theme` (`dev-master`, fork VCS), Bootstrap 4, jQuery, jQuery UI, DataTables, TinyMCE | `composer.json:21,76-80`, `resources/views/parent.blade.php` |
| **Banco de Dados** | MySQL `5.7` | `docker-compose.yml:43`, `config/database.php` |
| **Filas e Monitoramento** | Driver `database` (Docker/produção) ou `sync` (`.env.example`) + `romanzipp/laravel-queue-monitor` `2.3.0` | `config/queue.php`, `config/queue-monitor.php` |
| **PDF e LaTeX** | `ismaelw/laratex` (`dev-main`) + `pdflatex` (`texlive-latex-base`, `texlive-latex-extra`, `texlive-lang-portuguese`) | `Dockerfile:24-27`, `config/laratex.php` |
| **Gráficos (Relatórios)** | Python 3 (`matplotlib`, `seaborn`, `pandas`, `pymysql`, `sqlalchemy`, `python-dotenv`) | `app/Scripts/Python/create_graphs.py` |
| **Assets Frontend** | Node.js `16`, `laravel-mix` `^6.0.6`, Webpack | `Dockerfile:43`, `package.json`, `webpack.mix.js` |
| **Observabilidade** | `sentry/sentry-laravel` `3.8.2` + logs Monolog (`storage/logs/laravel.log` e `replicado.log`) | `config/logging.php`, `config/sentry.php` |

---

## Como Subir o Ambiente

### Opção A — Com Docker Compose (Desenvolvimento / Containerizado)

O `docker-compose.yml` provisiona 5 serviços: `app` (PHP 7.4-FPM), `nginx`, `mysql` (5.7), `redis` e `worker` (fila).

#### 1. Criar a rede externa obrigatória
O serviço `nginx` se conecta a uma rede bridge externa chamada `web` (pensada para reverse proxy) e não publica portas diretamente no host. Crie-a antes de subir os containers:

```bash
docker network create web
```

#### 2. Subir os containers
```bash
docker compose up -d --build
```

O script `docker/entrypoint.sh` executa automaticamente no boot do container `app`:
1. Cria diretórios de `storage/` e `bootstrap/cache` e ajusta permissões para `www-data`.
2. Executa `composer install` (se `vendor/` não existir) e `npm install` (se `node_modules/` não existir).
3. Copia `.env.example` para `.env` (se `.env` não existir), ajustando `DB_HOST=mysql`, `DB_USERNAME=laravel`, `DB_PASSWORD=root`, `QUEUE_CONNECTION=database`, `BASE_PATH="/var/www"` e `PYTHON_CMD="/usr/bin/python3"`.
4. Gera `APP_KEY`, aguarda o MySQL responder, executa `php artisan migrate --force`, cria `storage:link` e limpa caches.

O serviço `worker` (`docker/worker-entrypoint.sh`) aguarda `vendor/autoload.php` e o MySQL e inicia `php artisan queue:listen --tries=3 --sleep=3`.

#### 3. Executar os seeders obrigatórios e instalar pacotes Python (para relatórios)
As migrations rodam no boot, mas os papéis/permissões (`RolesAndPermissionsSeeder`), atividades (`ActivitySeeder`) e bolsas (`ScholarshipSeeder`) precisam ser semeados:

```bash
docker exec -u www-data monitoria-app php artisan db:seed
```

> **Nota sobre gráficos em PDF no Docker:** o `Dockerfile` instala `python3`, mas não instala as bibliotecas Python usadas por `app/Scripts/Python/create_graphs.py`. Para que os relatórios (`/reports/make` e `/reports/external`) incluam os gráficos, instale-as no container `app` (ou adicione ao `Dockerfile`):
> ```bash
> docker exec -u root monitoria-app apt-get update && \
> docker exec -u root monitoria-app apt-get install -y python3-pip && \
> docker exec -u root monitoria-app pip3 install matplotlib seaborn pandas pymysql sqlalchemy python-dotenv
> ```

---

### Opção B — Instalação Manual (VM / Servidor Linux sem Docker)

#### 1. Dependências de sistema (Debian/Ubuntu)
```bash
sudo apt-get update && sudo apt-get install -y \
    git curl zip unzip supervisor nginx \
    php7.4-fpm php7.4-mysql php7.4-sybase php7.4-gd php7.4-mbstring \
    php7.4-xml php7.4-zip php7.4-bcmath \
    python3 python3-pip \
    texlive-latex-base texlive-latex-extra texlive-fonts-recommended texlive-lang-portuguese

pip3 install matplotlib seaborn pandas pymysql sqlalchemy python-dotenv
```

#### 2. Dependências PHP e configuração inicial
```bash
git clone https://github.com/ime-usp-br/monitoria.git
cd monitoria

composer install
cp .env.example .env
php artisan key:generate
```

#### 3. Variáveis essenciais no `.env`
Além de `DB_*` e `MAIL_*`, configure no `.env` (veja a tabela completa em [`docs/operacao-e-deploy.md`](docs/operacao-e-deploy.md)):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://monitoria.ime.usp.br

BASE_PATH="/caminho/absoluto/para/monitoria"
PYTHON_CMD="/usr/bin/python3"
UNIDADE="IME"
LOG_AS_ADMINISTRATOR="1111111,2222222"
CERTIFICATE_SECRETARIA_EMAIL="monitoria@ime.usp.br"
EXTERNAL_REPORT_TOKEN="defina-um-token-forte"

QUEUE_CONNECTION=database
IS_SUPERVISOR_CONFIG=true

# SENHAUNICA-SOCIALITE
SENHAUNICA_KEY=
SENHAUNICA_SECRET=
SENHAUNICA_CALLBACK_ID=

# REPLICADO USP (não vêm pré-declaradas no .env.example; adicione-as)
REPLICADO_HOST=
REPLICADO_PORT=
REPLICADO_DATABASE=
REPLICADO_USERNAME=
REPLICADO_PASSWORD=
REPLICADO_SYBASE=1
REPLICADO_PATHLOG=storage/logs/replicado.log
```

#### 4. Banco de dados, Supervisor e Cron
```bash
php artisan migrate --seed
php artisan storage:link
```

Configure o worker no Supervisor (`supervisor.conf.example` → `/etc/supervisor/conf.d/laravel-worker.conf`, ajustando o caminho do projeto) e o agendador no Cron do usuário web (`www-data`):

```cron
* * * * * cd /caminho/absoluto/para/monitoria && php artisan schedule:run >> /dev/null 2>&1
```

---

## Atenção ao Compilar Assets Frontend (`public/js/app.js`)

> **Importante antes de rodar `npm run dev` ou `npm run prod`:**
> Atualmente, toda a lógica JavaScript customizada de modais, busca AJAX de alunos/docentes, máscaras de horário, inicialização do `.custom-datepicker` (pt-BR) e DataTables (`#table_id`) está diretamente no arquivo versionado **`public/js/app.js`**, enquanto `resources/js/app.js` contém apenas `require('./bootstrap');`.
>
> Executar `npm run dev`, `npm run prod` ou `npx mix` **sobrescreverá `public/js/app.js`** a partir de `resources/js/app.js`, removendo esses handlers. Não recompile os assets sem antes migrar o código de `public/js/app.js` para `resources/js/app.js`.

---

## Executando a Suíte de Testes

A suíte utiliza PHPUnit (`^9.5.10`) e concentra seus testes funcionais em `tests/Feature/Scenario/*Test.php` (21 classes de cenário, herdando de `tests/Feature/Scenario/ScenarioTestCase.php`).

- As consultas ao Replicado são interceptadas em memória por `tests/TestHelpers/ReplicadoStubs.php` (via `Mockery::mock('overload:Uspdev\Replicado\DB')` e `Pessoa`), não exigindo conexão Sybase real durante os testes.
- Os testes utilizam a trait `RefreshDatabase` sobre a conexão configurada em `phpunit.xml`.

### Pré-requisitos para rodar o PHPUnit
1. **Runtime e `vendor/` alinhados ao `composer.lock`:** execute os testes em PHP `7.4` ou `8.0` (ex.: dentro do container `monitoria-app`) após `composer install` fiel ao `composer.lock`.
2. **Banco de teste MySQL (`laravel_test`):** o `phpunit.xml` define `<server name="DB_DATABASE" value="laravel_test"/>` e utiliza a conexão `DB_CONNECTION=mysql`. Crie o banco `laravel_test` no MySQL e garanta que o usuário do `.env` tenha permissão sobre ele:
   ```sql
   CREATE DATABASE IF NOT EXISTS laravel_test;
   GRANT ALL PRIVILEGES ON laravel_test.* TO 'laravel'@'%';
   ```
3. **Permissões de escrita:** os diretórios `bootstrap/cache` e `storage/logs` devem ser graváveis pelo usuário que executa o comando.

### Comandos de execução
```bash
# No container Docker (recomendado)
docker exec -u www-data monitoria-app ./vendor/bin/phpunit

# Ou localmente (com PHP 7.4/8.0, pdo_mysql e banco laravel_test disponível)
./vendor/bin/phpunit
# ou
php artisan test
```

---

## Comandos Artisan do Projeto

### 1. Comparação de Turmas e Professores (`report:compare-classes`)
Compara as turmas e ministrantes do banco local com o Replicado USP (`app/Console/Commands/CompareClassesCommand.php`). Requer `UNIDADE` configurada no `.env`.

```bash
php artisan report:compare-classes [opções]
```

| Opção | Descrição |
|---|---|
| `--format=table\|json\|csv` | Formato de saída (padrão: `table`). |
| `--schoolterm=ID` | ID do período letivo (padrão: período `Aberto`). |
| `--output=CAMINHO` | Salva a saída em arquivo (aplicável aos formatos `json` e `csv`). |
| `--detailed` | Exibe turmas sincronizadas e diferenças de outros campos além de professores. |
| `--only-instructor-diffs` | Exibe tabela simplificada apenas com divergências de professores. |
| `--show-instructor-details` | Exibe `codpes` e `nompes` completos dos professores locais vs. Replicado. |

### 2. Sincronização Aditiva de Professores (`sync:class-instructors`)
Sincroniza os professores das turmas locais com o Replicado de forma **estritamente aditiva** — cria/associa professores presentes no Replicado e ausentes no banco local, mas **nunca remove** professores já vinculados localmente (`app/Console/Commands/SyncClassInstructorsCommand.php`). Sempre emite saída em JSON.

```bash
# Pré-visualizar mudanças sem alterar o banco (status: "preview")
php artisan sync:class-instructors --dry-run

# Aplicar sincronização no período aberto (status: "completed", em transação DB)
php artisan sync:class-instructors

# Sincronizar um período letivo ou uma turma específica
php artisan sync:class-instructors --schoolterm=21
php artisan sync:class-instructors --class=123
```

### 3. Seeder de Monitor Fictício para Homologação (`FictitiousMonitorSeeder`)
Cria um monitor fictício (`codpes` `9998777`), docente (`codpes` `9999999`), turma `MAC0110`, seleção `Concluido` e o modelo de e-mail `NotifyCertificateRequest` para testar a emissão/solicitação de atestados em `/certificates`:

```bash
php artisan db:seed --class=FictitiousMonitorSeeder
```
> **Atenção:** este seeder reutiliza o período letivo aberto (ou mais recente) do banco. Utilize-o **apenas** em ambiente de desenvolvimento ou homologação.

---

## Limitações Conhecidas (Resumo)

Detalhes completos e procedimentos de contorno estão documentados nos guias em `docs/`:

- **Agendador (`schedule:run`) no Docker Compose:** o `docker-compose.yml` sobe o worker de fila, mas não sobe um serviço de `cron`. Para que e-mails agendados e o fechamento automático de seleções (`app/Console/Kernel.php`) executem em ambiente Docker, é necessário acionar `php artisan schedule:run` via cron do host ou container dedicado.
- **Fechamento de período letivo:** a rotina agendada em `finished_at` (às `23:59`) altera `Selection.sitatl` de `Ativo` para `Concluido`, mas **não** altera `SchoolTerm.status` de `Aberto` para `Fechado`. Para abrir o semestre seguinte, a Secretaria deve fechar o semestre anterior manualmente na tela de Períodos Letivos.
- **Importação de turmas (`IS_SUPERVISOR_CONFIG`):** quando `IS_SUPERVISOR_CONFIG=false` (padrão do `.env.example`), a importação de turmas roda de forma síncrona na requisição HTTP e apenas cria turmas novas; quando `true`, despacha `ProcessGetSchoolClassesFromReplicado`, que também atualiza instrutores e horários de turmas existentes.
- **Endpoint `/reports/external`:** retorna `"status": false` no JSON mesmo quando o relatório é gerado com sucesso (`app/Http/Controllers/ReportController.php:81-87`). Consumidores externos devem verificar a presença da chave `"report"` (PDF em base64).
