# IaC mínimo — NPM (Nginx Proxy Manager)

O NPM não expõe um arquivo de estado versionável estável. O contrato abaixo é a
fonte de verdade declarativa do Proxy Host; qualquer alteração manual deve
reproduzir estes campos.

## Contrato do Proxy Host por ambiente

| Campo | dev | homolog | prod |
| --- | --- | --- | --- |
| Domain Names | `dev.<dominio>` | `homolog.<dominio>` | `monitoria.ime.usp.br` |
| Scheme | `http` | `http` | `http` |
| Forward Hostname / IP | `monitoria-dev-web` | `monitoria-homolog-web` | `monitoria-prod-web` |
| Forward Port | `${WEB_PORT}` (8080) | `${WEB_PORT}` | `${WEB_PORT}` |
| Block Common Exploits | on | on | on |
| Websockets Support | on | on | on |
| SSL | Let's Encrypt | Let's Encrypt | Let's Encrypt |
| Force SSL | on | on | on |
| HSTS Enabled | on | on | on |
| HTTP/2 Support | on | on | on |

## Regras

- O NPM é o único ponto de exposição HTTP; a stack não publica portas.
- A rede Docker externa `web` deve existir antes de anexar a stack
  (`make deploy-network`).
- O alias encaminhado é `<APP_PROJECT>-<DEPLOY_ENV>-web`, exatamente como o
  `docker-compose.yml` declara.
- `TRUSTED_PROXIES` deve conter apenas a faixa do NPM; nunca `*`.
- `FORCE_HTTPS=true` e `APP_URL` HTTPS em homologação/produção.
