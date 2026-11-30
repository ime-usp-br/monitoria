# IaC mínimo — Monitoria (DOS-021 / DTC-010)

Este diretório guarda o contrato único de variáveis e o IaC mínimo para os
componentes que ainda não têm API declarativa estável. O objetivo é eliminar a
configuração tribal sem migrar toda a infraestrutura para Terraform.

## Arquivos

| Arquivo | Papel | Comando |
| --- | --- | --- |
| `contract.vars` | Fonte única da allowlist do Compose e do `.env.example`. | `make prod-check` |
| `iac/network.sh` | Cria de forma idempotente a rede externa `web`. | `make deploy-network` |
| `iac/host-preflight.sh` | Valida docker/compose, rede e resolução do banco. | `make iac-check` |
| `iac/release.sh` | Publica a imagem `sha-<commit>` e grava o manifesto. | `make release` |
| `iac/deploy.sh` | Deploy registrado consumindo a tag imutável. | `make deploy IMAGE_TAG=sha-...` |
| `iac/rollback.sh` | Rollback registrado para a tag anterior. | `make rollback TO=sha-...` |
| `iac/npm/` | Contrato do Proxy Host, TLS e HSTS do NPM. | manual declarativo |
| `iac/dns/` | Registros DNS esperados por ambiente. | manual declarativo |
| `iac/database/` | Contrato de banco, usuário, TLS e backup. | manual declarativo |

## Regra de release

1. O CI publica `sha-<commit>` no registry com aprovação do ambiente `release`
   e trava de concorrência (`cancel-in-progress: false`).
2. O manifesto em `tmp/releases/release-<tag>.json` é o registro do artefato.
3. O Portainer consome exatamente a tag do manifesto. Nunca use `latest`,
   `local` ou uma tag móvel.
4. O rollback usa `make rollback TO=<tag-anterior>` ou troca `IMAGE_TAG` no
   Portainer para a tag anterior e reimplanta.
