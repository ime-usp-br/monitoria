# IaC mínimo — DNS

Registros esperados por ambiente. Substitua `<dominio>` pelos valores da
infraestrutura; nenhum domínio real está versionado no repositório.

| Nome | Tipo | Destino | Ambiente |
| --- | --- | --- | --- |
| `dev.<dominio>` | `A`/`CNAME` | host do NPM | dev |
| `homolog.<dominio>` | `A`/`CNAME` | host do NPM | homologação |
| `monitoria.ime.usp.br` | `A`/`CNAME` | host do NPM | produção |
| `db-dev.<dominio>` | `A`/`CNAME` | banco externo | dev |
| `db-homolog.<dominio>` | `A`/`CNAME` | banco externo | homologação |
| `db.<dominio>` | `A`/`CNAME` | banco externo | produção |

## Regras

- `DB_HOST` no Portainer aponta para o domínio do banco, nunca para `db`,
  `mysql`, `localhost` ou nome de serviço Compose.
- O certificado TLS público é emitido pelo NPM para o domínio do ambiente.
- A resolução do `DB_HOST` é verificada por `make iac-check`.
