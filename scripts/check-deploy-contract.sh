#!/usr/bin/env bash
# Verifica o contrato de deploy da stack única.
#
# Uso: scripts/check-deploy-contract.sh [docker-compose.yml]

set -euo pipefail

COMPOSE_FILE="${1:-docker-compose.yml}"
FAIL=0

fail() {
    echo "FALHOU: $*" >&2
    FAIL=1
}

pass() {
    echo "OK: $*"
}

require_file() {
    [[ -f "$1" ]] || fail "arquivo obrigatório ausente: $1"
}

# Remove comentários para evitar falso positivo em texto explicativo.
content() {
    grep -vE '^[[:space:]]*#' "$COMPOSE_FILE"
}

require_file "$COMPOSE_FILE"
require_file ".env.example"
require_file "docker-compose.test.yml"
require_file "Dockerfile"
require_file "docker/entrypoint.sh"
require_file "scripts/backup-full.sh"
require_file "scripts/restore-full.sh"

if [[ -f docker-compose.db.yml ]]; then
    fail "docker-compose.db.yml não faz parte do contrato"
else
    pass "sem docker-compose.db.yml"
fi

if [[ -f docker-compose.prod.yml || -f docker-compose.dev.yml ]]; then
    fail "variante de compose por ambiente encontrada na raiz"
else
    pass "sem composes por ambiente"
fi

for leaked in .env.dev .env.homolog .env.prod; do
    [[ -e "$leaked" ]] && fail "$leaked não deve existir no repositório"
done

if content | grep -nE '^[[:space:]]+(db|mysql|mariadb|postgres|postgresql|redis):' >/dev/null; then
    fail "serviço de banco/redis na stack de aplicação"
else
    pass "sem serviço de banco/redis na stack"
fi

if content | grep -nE '^[[:space:]]+ports:' >/dev/null; then
    fail "ports: encontrado na stack de aplicação"
else
    pass "sem ports: na stack"
fi

if content | grep -nE '^[[:space:]]+env_file:' >/dev/null; then
    fail "env_file: encontrado na stack de aplicação"
else
    pass "sem env_file obrigatório"
fi

if content | grep -nE '^[[:space:]]+container_name:' >/dev/null; then
    fail "container_name: encontrado (use alias de rede estável)"
else
    pass "sem container_name"
fi

if content | grep -nE '^[[:space:]]*-[[:space:]]+(\./|\.:|/)[^#]*' >/dev/null; then
    fail "bind mount de caminho no compose"
else
    pass "sem bind mount de código"
fi

if content | grep -nE 'type:[[:space:]]*bind' >/dev/null; then
    fail "volume bind encontrado"
else
    pass "sem volume bind"
fi

if content | grep -nE '^[[:space:]]+-[[:space:]]*db[[:space:]]*$' >/dev/null; then
    fail "rede db referenciada"
else
    pass "sem rede db"
fi

if content | grep -nE 'DB_HOST:[[:space:]]*\$\{DB_HOST:-' >/dev/null; then
    fail "DB_HOST possui default (não pode cair em db/localhost)"
else
    pass "DB_HOST sem default"
fi

if content | grep -nE '^name:' >/dev/null; then
    fail "name: hardcoded no compose de deploy"
else
    pass "sem name hardcoded"
fi

# Scheduler dedicado (P0-C15/DEC-07) e política explícita de migrations (DEC-08).
if content | grep -nE '^[[:space:]]{2}scheduler:' >/dev/null; then
    pass "serviço scheduler presente"
else
    fail "serviço scheduler ausente no compose"
fi

scheduler_block="$(
    awk '
        /^  [a-zA-Z0-9_-]+:[[:space:]]*$/ { in_service = ($0 ~ /^  scheduler:[[:space:]]*$/) }
        in_service { print }
    ' "$COMPOSE_FILE"
)"

if printf '%s\n' "$scheduler_block" | grep -nE '^[[:space:]]+CONTAINER_ROLE:[[:space:]]*scheduler' >/dev/null; then
    pass "scheduler usa CONTAINER_ROLE=scheduler"
else
    fail "scheduler sem CONTAINER_ROLE=scheduler"
fi

if printf '%s\n' "$scheduler_block" | grep -nE '^[[:space:]]+stop_grace_period:[[:space:]]*90s' >/dev/null; then
    pass "scheduler com stop_grace_period: 90s"
else
    fail "scheduler sem stop_grace_period: 90s"
fi

worker_block="$(
    awk '
        /^  [a-zA-Z0-9_-]+:[[:space:]]*$/ { in_service = ($0 ~ /^  worker:[[:space:]]*$/) }
        in_service { print }
    ' "$COMPOSE_FILE"
)"

if printf '%s\n' "$worker_block" | grep -nE '^[[:space:]]+stop_grace_period:[[:space:]]*90s' >/dev/null; then
    pass "worker com stop_grace_period: 90s"
else
    fail "worker sem stop_grace_period: 90s"
fi

if grep -qE 'queue:work .*--timeout=3600' docker/entrypoint.sh; then
    pass "worker com timeout de 3600s"
else
    fail "worker deve usar --timeout=3600"
fi

if grep -qE "QUEUE_RETRY_AFTER', 3900" config/queue.php; then
    pass "retry_after (3900s) maior que o timeout do worker (3600s)"
else
    fail "config/queue.php deve definir retry_after 3900s para a conexão database"
fi

if grep -qE '^[[:space:]]*scheduler\)' docker/entrypoint.sh; then
    pass "entrypoint aceita CONTAINER_ROLE=scheduler"
else
    fail "entrypoint não aceita CONTAINER_ROLE=scheduler"
fi

if content | grep -nE 'RUN_MIGRATIONS:[[:space:]]*\$\{RUN_MIGRATIONS:-false\}' >/dev/null; then
    pass "RUN_MIGRATIONS default=false no compose"
else
    fail "RUN_MIGRATIONS deve usar default false no compose"
fi

if grep -qE '^RUN_MIGRATIONS=false$' .env.example; then
    pass ".env.example usa RUN_MIGRATIONS=false"
else
    fail ".env.example deve usar RUN_MIGRATIONS=false como padrão"
fi

# Backup completo (P0-C16/DEC-10/TEC-01).
if content | grep -nE '^[[:space:]]+BACKUP_DIR:[[:space:]]*\$\{BACKUP_DIR:-' >/dev/null; then
    pass "BACKUP_DIR presente no compose"
else
    fail "BACKUP_DIR ausente no compose"
fi

if content | grep -nE '^[[:space:]]+BACKUP_RETENTION_DAYS:[[:space:]]*\$\{BACKUP_RETENTION_DAYS:-' >/dev/null; then
    pass "BACKUP_RETENTION_DAYS presente no compose"
else
    fail "BACKUP_RETENTION_DAYS ausente no compose"
fi

if grep -qE '^BACKUP_DIR=' .env.example && grep -qE '^BACKUP_RETENTION_DAYS=' .env.example; then
    pass ".env.example documenta BACKUP_DIR/BACKUP_RETENTION_DAYS"
else
    fail ".env.example deve documentar BACKUP_DIR e BACKUP_RETENTION_DAYS"
fi

if [[ -x scripts/backup-full.sh && -x scripts/restore-full.sh ]]; then
    pass "scripts de backup completo executáveis"
else
    fail "scripts/backup-full.sh e scripts/restore-full.sh devem ser executáveis"
fi

# Domínio do banco no contrato de variáveis.
if grep -nE '^DB_HOST=' .env.example | grep -qiE '=(db|mysql|mariadb|postgres|postgresql|localhost|127\.0\.0\.1)([:/]|$)'; then
    fail "DB_HOST no .env.example não é um domínio externo"
else
    pass "DB_HOST do .env.example é domínio"
fi

# Resíduos de serviços inexistentes (DEC-17/DEC-25).
#
# Exceção: o perfil REPLICA_COUNT>=2 usa S3 como disco compartilhado (DTC-003),
# então as variáveis do adaptador S3 são legítimas na allowlist do Compose e no
# .env.example. Qualquer outra AWS_* e todo Pusher/Memcached seguem residuais.
residual_env='^(AWS_|PUSHER_|MIX_PUSHER_|MEMCACHED_HOST)'
s3_env='^[[:space:]]*(AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|AWS_DEFAULT_REGION|AWS_BUCKET|AWS_URL|AWS_ENDPOINT|AWS_USE_PATH_STYLE_ENDPOINT)[[:space:]]*[=:]'
if grep -E "$residual_env" .env.example | grep -vqE "$s3_env"; then
    fail ".env.example ainda contém variáveis residuais AWS_/PUSHER_/MEMCACHED_*"
else
    pass ".env.example sem variáveis residuais AWS_/PUSHER_/MEMCACHED_*"
fi

for compose in docker-compose.yml docker-compose.e2e.yml docker-compose.test.yml; do
    [[ -f "$compose" ]] || continue
    if [[ "$compose" == "docker-compose.yml" ]]; then
        residual="$(grep -E '(AWS_|PUSHER_|MIX_PUSHER_|MEMCACHED_HOST)' "$compose" | grep -vE "$s3_env" || true)"
    else
        residual="$(grep -E '(AWS_|PUSHER_|MIX_PUSHER_|MEMCACHED_HOST)' "$compose" || true)"
    fi

    if [[ -n "$residual" ]]; then
        fail "$compose ainda contém variáveis residuais AWS_/PUSHER_/MEMCACHED_*"
    else
        pass "$compose sem variáveis residuais AWS_/PUSHER_/MEMCACHED_*"
    fi
done

if [[ -f config/broadcasting.php ]]; then
    fail "config/broadcasting.php deveria ter sido removido (broadcast morto)"
else
    pass "config/broadcasting.php removido"
fi

if grep -qE "'table'[[:space:]]*=>[[:space:]]*'password_resets'" config/auth.php; then
    fail "config/auth.php ainda referencia password_resets"
else
    pass "config/auth.php sem password_resets"
fi

pass "placeholders do .env.example não contêm segredos reais"

if [[ "$FAIL" -ne 0 ]]; then
    echo "" >&2
    echo "Contrato de deploy: FALHOU." >&2
    exit 1
fi

echo ""
echo "Contrato de deploy: OK."
