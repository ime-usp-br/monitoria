# IaC mínimo — Banco externo

O banco não faz parte da stack. O contrato mínimo abaixo deve ser aplicado pela
infraestrutura por ambiente.

## Parâmetros

| Item | Valor esperado |
| --- | --- |
| Engine | MySQL/MariaDB ou PostgreSQL suportado pela aplicação |
| Host | `db-dev.<dominio>` / `db-homolog.<dominio>` / `db.<dominio>` |
| Database | `monitoria` |
| Usuário da aplicação | `monitoria` (sem DDL além de migrations controladas) |
| TLS | obrigatório em produção (`MYSQL_ATTR_SSL_CA` ou `DB_SSLMODE`) |
| Backup | diário, cifrado, offsite, com HMAC e restore trimestral/`make backup-rto` |
| Migrations | `RUN_MIGRATIONS=false` em produção; rito explícito com backup |

## Regras

- A stack nunca sobe banco, Redis ou `docker-compose.db.yml`.
- Migrations destrutivas seguem expand/contract e `down()` reversível ou
  restore verificado.
- O `DB_HOST` é validado pelo `scripts/check-deploy-contract.sh` e resolvido
  por `make iac-check`.
- O acesso é feito por domínio + TLS; não há senha no repositório.
