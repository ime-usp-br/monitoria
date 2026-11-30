# Rotação de segredos e verificação de vazamentos

**Escopo:** procedimento para desenvolvimento local, homologação e produção.  
**Última verificação:** 2026-11-24, com gitleaks v8.21.2 em 223 commits — nenhum vazamento encontrado.

## Segredos que precisam ser avaliados

| Segredo | Onde fica | Impacto da rotação |
|---|---|---|
| `APP_KEY` | Portainer (variável da stack) | Obrigatória no boot de produção; invalida sessões, cookies e dados criptografados com a chave antiga |
| `DB_PASSWORD` | Portainer (variável da stack) | Exige atualizar a senha no MariaDB e reiniciar app/worker |
| `REDIS_PASSWORD` | Portainer (variável da stack) | Exige atualizar Redis e reiniciar app/worker |
| `SENHAUNICA_KEY` / `SENHAUNICA_SECRET` | Portainer (variável da stack) | Exige atualizar o cadastro da aplicação no SenhaÚnica |
| `EXTERNAL_REPORT_TOKEN` | Portainer (variável da stack) | Consumidores do relatório externo precisam do novo token |
| `SENTRY_DSN` | Portainer (variável da stack) | Troca simples; não afeta dados da aplicação. Após trocar, reinicie `app`/`worker`/`scheduler` e confirme que os dados pessoais continuam desativados (`send_default_pii=false`, fixo no código) e os breadcrumbs SQL desativados (`DEC-20`). |
| `MAIL_PASSWORD` | Portainer (variável da stack) | Troca simples; validar envio real após a mudança |
| `TECH_ALERT_EMAIL` | Portainer | Não é segredo; caixa institucional que recebe alertas de 500, `failed_jobs` e scheduler inativo. Vazio = alertas apenas no canal `alerts`. |
| `CERTIFICATE_SECRETARIA_EMAIL` | Portainer | Não é segredo, mas deve ser conferido no deploy; se estiver vazio, a solicitação de Atestado de Monitoria falha explicitamente, sem falso sucesso (`DEC-02`, `TEC-10`) |

## Ordem recomendada

1. Fazer backup do banco e exportar as variáveis atuais da stack no Portainer.
2. Rodar `gitleaks detect --source . --redact` no histórico completo.
3. Rotacionar primeiro os segredos de menor impacto (`SENTRY_DSN`, `MAIL_PASSWORD`, `EXTERNAL_REPORT_TOKEN`).
4. Rotacionar banco e Redis, atualizando a infraestrutura antes de reiniciar a aplicação.
5. Rotacionar `SENHAUNICA_KEY`/`SENHAUNICA_SECRET` em conjunto com o cadastro no SenhaÚnica.
6. Rotacionar `APP_KEY` por último, em janela de manutenção, ciente de que todos os usuários serão deslogados.
7. **Limpar e reconstruir o cache de configuração** em cada container que lê segredos (`app`, `worker` e `scheduler`):
   ```bash
   docker compose exec -T app php artisan config:clear
   docker compose exec -T app php artisan config:cache
   docker compose exec -T worker php artisan config:clear
   docker compose exec -T worker php artisan config:cache
   docker compose exec -T scheduler php artisan config:clear
   docker compose exec -T scheduler php artisan config:cache
   ```
   Sem esse passo, `config('...')` pode continuar servindo o valor antigo até o
   próximo restart (`DIV-CTR-008`, `TEC-09`). O serviço `scheduler` já existe no compose desde o `P0-C15`.
8. Reiniciar `app`, `worker`, `scheduler` e `web` e validar login,
   fila, e-mail, agendamento e relatório externo.
9. Registrar data, responsável e segredos rotacionados.

> **Por que o cache importa:** o sistema não deve chamar `env()` fora de
> `config/*.php`. Rotacionar um token/senha alterando apenas o Portainer e
> mantendo o cache antigo faz a aplicação continuar com o valor velho — falha
> silenciosa e difícil de diagnosticar.

> **Backup do `.env` (`P0-C16`):** `scripts/backup-full.sh` copia o `.env` para
> `env.backup` com modo `0600` dentro de um diretório `0700`. Esse arquivo contém
> segredos: cifre o pacote e/ou restrinja o acesso no storage externo do IME, e
> nunca o anexe a tickets/logs. A restauração não imprime o conteúdo.

## Comandos úteis

```bash
# Nova APP_KEY (não grava .env; copie o valor para o Portainer)
docker compose exec -T app php artisan key:generate --show

# Token externo aleatório
openssl rand -hex 32

# Confirmar que nenhum .env local está versionado
git check-ignore -v .env

# Varredura de segredos no histórico
docker run --rm -v "$PWD":/repo zricethezav/gitleaks:v8.21.2 \
  detect --source=/repo --verbose --redact --exit-code 1
```

## Estado atual

- `.env` local está no `.gitignore` e não é versionado; no deploy não existe `.env` no servidor.
- Não existe `MAIL_DEV_TEST` nem redirecionamento global de e-mails para conta pessoal (`TEC-07`); desenvolvimento usa Mailpit e a chave `APP_KEY` é exigida no boot de produção (`TEC-09`).
- Higiene local (`TEC-01`): não manter dumps SQL temporários dentro do diretório do projeto após auditorias; `.env` e diretórios de runtime devem ter permissões restritas (`0600`/`0640`).
- As variáveis e segredos de cada ambiente ficam no Portainer.
- gitleaks não encontrou segredos no histórico completo.
- Nenhum segredo real foi rotacionado automaticamente por este repositório; a execução exige acesso aos ambientes e janela de manutenção.
- O token do relatório externo aceita `Authorization: Bearer` e, transitoriamente, query string (`DEC-15`). Após o consumidor migrar e a query string ser removida, rotacionar `EXTERNAL_REPORT_TOKEN` e atualizar o consumidor.
- Toda rotação de token/senha deve ser seguida de `config:clear` + `config:cache` nos containers `app`, `worker` e `scheduler` (`DIV-CTR-008`, `TEC-09`).
- Após rotacionar `SENTRY_DSN`, valide um evento de teste e confirme que nenhum evento contém SQL, cookies ou dados pessoais (`DEC-20`). O `TECH_ALERT_EMAIL` pode ser alterado sem rotação de segredo.
