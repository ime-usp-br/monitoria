# Segurança de deploy

O contrato operacional completo está em `docs/deploy/README.md`. Este documento
resume as decisões de segurança.

## Modelo

- A stack de aplicação é única (`docker-compose.yml`) para dev, homologação e
  produção. Não existe overlay de produção nem variante por ambiente.
- As variáveis vêm do **Portainer** (ou do shell local). Não existe `.env` no
  servidor.
- O banco é externo, acessado por domínio (`DB_HOST`/`DATABASE_URL`), fora da
  rede Docker da aplicação.
- O NPM é o único ponto HTTP e não expõe banco.
- A aplicação não publica portas, não monta o código-fonte e não sobe banco.
- Links públicos de frequência e avaliação são **assinados temporários** (`temporarySignedRoute`): frequência expira ao fim do mês corrente e avaliação ao fim da janela do período. O envio público revalida assinatura, janela e estado elegível, aplica `throttle` e é de **uso único** para avaliações; edição posterior exige login do titular (`DEC-14`).
- O parâmetro `redirect` do login SenhaÚnica aceita apenas caminhos internos relativos (`InternalRedirect`), impedindo open redirect (`TEC-05`).

## Pré-requisitos

A imagem de deploy já contém:

- dependências de produção do Composer;
- assets compilados pelo Vite;
- runtime PHP com as extensões necessárias.

O container **não** instala dependências, não compila assets e não cria `.env`
em runtime. O entrypoint é fail-closed:

- exige `APP_KEY`, `APP_URL`, `DB_HOST`, `DB_PASSWORD` etc.;
- recusa `DB_HOST` igual a `db`, `mysql`, `mariadb`, `postgres`, `localhost`
  ou nome de serviço Compose;
- espera o banco externo por domínio com timeout;
- falha com mensagem clara se o banco não responder.

## Variáveis mínimas de produção

No Portainer, para `DEPLOY_ENV=prod`:

- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_KEY` definida e rotacionável
- `APP_URL` com `https://`
- `DB_HOST` com o domínio do banco de produção
- `DB_PASSWORD` forte, definida pela infraestrutura
- `TRUSTED_PROXIES` restrito ao NPM
- `FORCE_HTTPS=true`
- `SESSION_ENCRYPT=true`
- `RUN_MIGRATIONS=false` (`DEC-08`), `RUN_SEEDERS=false`, `WARM_CACHE=true`
- `EXTERNAL_REPORT_TOKEN` forte
- `CERTIFICATE_SECRETARIA_EMAIL` definido (destino da solicitação de Atestado)
- `SENHAUNICA_KEY`/`SENHAUNICA_SECRET` válidos

Com `APP_ENV=production`, o boot **falha com mensagem clara** se `APP_DEBUG` não
for `false`, se `APP_KEY` estiver vazia ou se `CERTIFICATE_SECRETARIA_EMAIL` /
`EXTERNAL_REPORT_TOKEN` estiverem ausentes. Não existe redirecionamento global
de e-mail (`MAIL_DEV_TEST` removido); Mailpit é exclusivo de dev/teste.

O cookie seguro é ativado automaticamente quando `APP_ENV=production`.

## Proxy reverso

O NPM deve enviar `X-Forwarded-For`, `X-Forwarded-Proto`,
`X-Forwarded-Host` e `X-Forwarded-Port`, removendo esses headers de requisições
externas. A aplicação confia nos proxies configurados em `TRUSTED_PROXIES`
(`bootstrap/app.php`). O default é **apenas loopback** (`127.0.0.1,::1`); em
produção, informe explicitamente o IP/CIDR do NPM.

Cabeçalhos (`TEC-06`): `Permissions-Policy` restritiva e `Cache-Control: no-store`
nas telas autenticadas com dados pessoais.

## Migrações

Em **produção**, `RUN_MIGRATIONS=false` no boot (`DEC-08`). Deploys de código são
diretos; alterações de esquema/índices seguem o rito de 3 passos: backup
verificado → ensaio em homologação → execução explícita com trava de execução
única. O worker e o `scheduler` (serviço dedicado `DEC-07`) nunca migram nem
semeiam. Faça backup e teste o rollback antes de aplicar. Não use
`migrate --force || true`.

**Integridade referencial (`P0-C05`):** as migrations que endurecem FKs
(`harden_referential_integrity`) executam o diagnóstico
`database/diagnostics/orphans.sql` e falham com relatório quando há órfãos ou
duplicatas. O `down()` recria os cascades originais apenas para rollback de
desenvolvimento; em produção, a reversão segura é restaurar o backup verificado.

## Backup e continuidade

A operação é em **servidor único** (`DEC-10`), com RTO de **4 a 8 horas** e RPO
de até **24 horas**. O `scripts/backup-full.sh` (`P0-C16`) gera, com `umask 077`,
um diretório com **banco + `storage/app` + `.env` + `manifest.json` contendo
SHA-256/tamanho de cada artefato**; `scripts/restore-full.sh` valida os
checksums antes de qualquer escrita, restaura e confere um PDF. Nenhum script
imprime senha ou conteúdo do `.env`. O pacote deve ser depositado **fora do
servidor principal** (storage/servidor secundário do IME) e passar por **ensaio
semestral de restauração** em homologação. Detalhes em `docs/deploy/README.md`.

## Monitoramento e resposta

Alertas automáticos leves (`DEC-20`) para erros 500, `failed_jobs` e ausência de
execução do agendador. O e-mail técnico (`TECH_ALERT_EMAIL`) recebe
`NotifyTechnicalAlert` de forma síncrona e o canal `alerts` registra a mesma
ocorrência; erros repetidos são deduplicados. Sentry/GlitchTip opera com
`send_default_pii = false`, sem breadcrumbs SQL/bindings e com
`App\Support\SentryScrubber` removendo request, usuário, extra e SQL antes do
envio. O serviço `scheduler` tem healthcheck próprio via
`php artisan monitoria:health --scheduler-only`, que falha quando o heartbeat
`storage/framework/scheduler.last-run` fica mais de 300s sem atualização. `/up`
permanece como probe de container, acompanhado de `monitoria:health` (banco,
fila, storage, scheduler e `failed_jobs` recentes). O worker usa
`--timeout=3600` e `QUEUE_RETRY_AFTER=3900` (maior que o timeout),
`stop_grace_period: 90s` e backoff progressivo. Logs têm rotação de 60 dias
(configurável entre 30 e 90), identificador de correlação por requisição/job
(`X-Request-Id`) e não gravam PII/SQL. O guia rápido de diagnóstico e resposta a
incidentes está em `docs/deploy/README.md` (seção 12.1).

**Replicado (`P1-C03`, `DEC-12`):** todo acesso passa por
`ReplicadoService`, com `REPLICADO_TIMEOUT`/`REPLICADO_RETRY`, cache curto apenas
de leituras ok e estado `unavailable` sem `die()`. Indisponibilidade **não
revoga** papéis de usuários já cadastrados: `syncVinculoRoles` preserva
`Aluno`/`Docente`, registra warning sem PII e deixa a ação seguir quando não
depende de consulta inédita.

**Auditoria imutável (`DEC-05`):** eventos críticos (seleção, frequência,
período, solicitação, papéis, exclusão de cadastro vazio e downloads de
histórico/relatório) são gravados em `audit_logs` por `AuditLogger`, na mesma
transação da ação. A tabela não tem `updated_at` e o model rejeita `save()` em
linha existente e `delete()`; a consulta é restrita pelo Gate
`visualizar auditoria` (Admin/Secretaria). Retenção: o histórico acadêmico
oficial fica em longo prazo; anexos e dados operacionais temporários seguem a
rotina parametrizável de limpeza, incluindo logs técnicos de 30 a 90 dias.

## Rotação de segredos

Atualize o valor no Portainer, reinicie `app`, `worker` e `scheduler` e valide
login, fila, e-mail, agendamento, relatório externo e healthcheck. Consulte
`docs/SEGREDOS_ROTACAO.md`.

## Dependências e riscos residuais aceitos

- **MariaDB 10.5** está em EOL e é **mantido até que o DevOps do instituto
  disponibilize um novo servidor de banco** (`DEC-18`), com isolamento de rede e
  privilégios mínimos (`TEC-06`).
- **LaraTeX `^1.3.2`** (tag estável) e `minimum-stability: stable` no
  `composer.json`; não há dependência de `dev-main`.
- O tema `uspdev/laravel-usp-theme` é consumido do espelho institucional
  `ime-usp-br/laravel-usp-theme`, com commit `ee57f53` travado no
  `composer.json`/`composer.lock` (`DEC-24`, `P2-C02`), até que o `uspdev`
  oficial suporte Laravel 13.
- O token do relatório externo aceita `Authorization: Bearer` e,
  **transitoriamente**, query string (`DEC-15`); a query string será removida
  após o alinhamento com o consumidor externo.
- Sentry/GlitchTip opera com `send_default_pii = false`; nenhum dado pessoal ou
  consulta SQL é enviado (`DEC-17`).
