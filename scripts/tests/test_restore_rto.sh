#!/usr/bin/env bash
# CTN-020 — Restore comprovado dentro do RTO/RPO.
#
# Executa um drill de restore real em ambiente isolado:
#   1. cria um banco de origem efêmero com dados sintéticos;
#   2. gera o backup completo cifrado/HMAC (backup-full.sh);
#   3. restaura o pacote em banco e diretório isolados (restore-full.sh);
#   4. mede RTO (tempo de restore) e RPO (idade do último backup);
#   5. grava docs/deploy/evidencias/restore-AAAA-MM-DD.md;
#   6. falha quando RTO > BACKUP_RTO_HOURS ou RPO > BACKUP_RPO_HOURS.
#
# Sem `mysql`/`mysqldump` no host, delega automaticamente para o container de
# teste isolado (docker-compose.test.yml). Uso:
#   bash scripts/tests/test_restore_rto.sh
#   make backup-rto

set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
EVIDENCE_DIR="${RTO_EVIDENCE_DIR:-$ROOT/docs/deploy/evidencias}"
RTO_LIMIT="${BACKUP_RTO_HOURS:-8}"
RPO_LIMIT="${BACKUP_RPO_HOURS:-24}"

# ---------------------------------------------------------------------------
# Delegação para a stack de teste quando o host não consegue executar o drill
# (sem cliente MySQL, sem PDO ou sem banco alcançável).
# ---------------------------------------------------------------------------
can_run_locally() {
    command -v mysql >/dev/null 2>&1 || return 1
    command -v mysqldump >/dev/null 2>&1 || return 1
    command -v php >/dev/null 2>&1 || return 1
    [[ -n "${DB_HOST:-}" ]] || return 1
    php -r '
        $driver = getenv("DB_CONNECTION") ?: "mysql";
        $driver = in_array($driver, ["pgsql", "postgres", "postgresql"], true) ? "pgsql" : "mysql";
        $dsn = $driver . ":host=" . getenv("DB_HOST") . ";port=" . (getenv("DB_PORT") ?: "3306");
        new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);
    ' >/dev/null 2>&1 || return 1
    return 0
}

if [[ "${RTO_IN_CONTAINER:-0}" != "1" ]] && ! can_run_locally; then
    if command -v docker >/dev/null 2>&1 && [[ -f "$ROOT/docker-compose.test.yml" ]]; then
        mkdir -p "$EVIDENCE_DIR"
        delegate_args=(
            -e RTO_IN_CONTAINER=1
            -e "BACKUP_RTO_HOURS=$RTO_LIMIT"
            -e "BACKUP_RPO_HOURS=$RPO_LIMIT"
            -v "$ROOT/scripts:/var/www/scripts:ro"
            -v "$EVIDENCE_DIR:/var/www/docs/deploy/evidencias"
        )
        if [[ -n "${RTO_BACKUP_INPUT:-}" ]]; then
            [[ -f "$RTO_BACKUP_INPUT" ]] || { echo "ERRO: RTO_BACKUP_INPUT não encontrado." >&2; exit 1; }
            input_dir="$(cd "$(dirname "$RTO_BACKUP_INPUT")" && pwd)"
            delegate_args+=(-v "$input_dir:/var/www/rto-input:ro")
            delegate_args+=(-e "RTO_BACKUP_INPUT=/var/www/rto-input/$(basename "$RTO_BACKUP_INPUT")")
        fi
        for key_var in BACKUP_ENCRYPTION_KEY_FILE BACKUP_HMAC_KEY_FILE; do
            key_file="${!key_var:-}"
            if [[ -n "$key_file" && -f "$key_file" ]]; then
                delegate_args+=(-v "$key_file:/var/www/rto-secrets/$(basename "$key_file"):ro")
                delegate_args+=(-e "${key_var}=/var/www/rto-secrets/$(basename "$key_file")")
            fi
        done
        # Chaves entregues diretamente por variável de ambiente (sem *_KEY_FILE)
        # precisam ser repassadas explicitamente ao container do drill; caso
        # contrário o restore de um pacote offsite real falha na decifra.
        if [[ -z "${BACKUP_ENCRYPTION_KEY_FILE:-}" && -n "${BACKUP_ENCRYPTION_KEY:-}" ]]; then
            delegate_args+=(-e "BACKUP_ENCRYPTION_KEY=${BACKUP_ENCRYPTION_KEY}")
        fi
        if [[ -z "${BACKUP_HMAC_KEY_FILE:-}" && -n "${BACKUP_HMAC_KEY:-}" ]]; then
            delegate_args+=(-e "BACKUP_HMAC_KEY=${BACKUP_HMAC_KEY}")
        fi
        echo "[restore-rto] host sem acesso ao banco; executando drill na stack isolada de teste..."
        exec docker compose -f "$ROOT/docker-compose.test.yml" run --rm \
            --user "$(id -u):$(id -g)" \
            "${delegate_args[@]}" \
            test bash scripts/tests/test_restore_rto.sh
    fi
    echo "ERRO: banco inacessível e docker indisponível para o drill isolado." >&2
    exit 1
fi

DB_CONNECTION="${DB_CONNECTION:-mysql}"
DB_HOST="${DB_HOST:?RTO: DB_HOST é obrigatório}"
DB_PORT="${DB_PORT:-3306}"
DB_USERNAME="${DB_USERNAME:-root}"
DB_PASSWORD="${DB_PASSWORD:-root}"

# Preferência por credencial administrativa explícita do drill.
RTO_DB_ADMIN_USER="${RTO_DB_ADMIN_USER:-root}"
RTO_DB_ADMIN_PASSWORD="${RTO_DB_ADMIN_PASSWORD:-root}"

if ! MYSQL_PWD="$RTO_DB_ADMIN_PASSWORD" mysql \
    --host="$DB_HOST" --port="$DB_PORT" --user="$RTO_DB_ADMIN_USER" \
    --connect-timeout=5 -e 'SELECT 1' >/dev/null 2>&1; then
    # Fallback para as credenciais da aplicação (exige CREATE/DROP DATABASE).
    RTO_DB_ADMIN_USER="$DB_USERNAME"
    RTO_DB_ADMIN_PASSWORD="$DB_PASSWORD"
fi

mysql_admin() {
    MYSQL_PWD="$RTO_DB_ADMIN_PASSWORD" mysql \
        --host="$DB_HOST" --port="$DB_PORT" --user="$RTO_DB_ADMIN_USER" "$@"
}

suffix="$(date +%s)_$$"
SRC_DB="monitoria_rto_src_${suffix}"
DST_DB="monitoria_rto_dst_${suffix}"
RESTORE_SCOPE="bancos ${SRC_DB} → ${DST_DB}"

TMP="$(mktemp -d)"
cleanup() {
    mysql_admin -e "DROP DATABASE IF EXISTS \`${SRC_DB}\`; DROP DATABASE IF EXISTS \`${DST_DB}\`;" \
        >/dev/null 2>&1 || true
    rm -rf "$TMP"
}
trap cleanup EXIT

mkdir -p "$TMP/root/storage/app" "$TMP/backups" "$TMP/offsite"
printf '%%PDF-1.4\n%% drill de restore RTO\n' > "$TMP/root/storage/app/drill.pdf"

EVIDENCE_FILE="$EVIDENCE_DIR/restore-$(date +%F).md"
write_evidence() {
    local status="$1" reason="$2"
    mkdir -p "$EVIDENCE_DIR"
    cat > "$EVIDENCE_FILE" <<EOF
# Evidência de restore comprovado — $(date +%F)

- **Executado em:** $(date -u +%Y-%m-%dT%H:%M:%SZ)
- **Ambiente:** isolado (MariaDB da stack de teste, ${RESTORE_SCOPE:-bancos isolados})
- **Pacote:** \`$(basename "${PKG:-desconhecido}")\`
- **Integridade:** HMAC-SHA256 do manifest e SHA-256 dos artefatos validados por \`restore-full.sh\`
- **RTO medido:** ${RTO_HOURS:-n/d}h (limiar ≤ ${RTO_LIMIT}h)
- **RPO medido:** ${RPO_HOURS:-n/d}h (limiar ≤ ${RPO_LIMIT}h)
- **Resultado:** ${status}
- **Comando:** \`bash scripts/tests/test_restore_rto.sh\`
- **Observação:** o pacote não contém \`.env\`; segredos vêm do cofre/Portainer.
EOF
    if [[ -n "$reason" ]]; then
        printf '\n- **Motivo:** %s\n' "$reason" >> "$EVIDENCE_FILE"
    fi
}

fail_rto() {
    local reason="$1"
    write_evidence "REPROVADO" "$reason"
    echo "ERRO: $reason" >&2
    echo "Evidência: $EVIDENCE_FILE" >&2
    exit 1
}

external_pkg="${RTO_BACKUP_INPUT:-}"

# Chaves: no drill padrão são efêmeras; ao restaurar um pacote offsite real,
# use BACKUP_ENCRYPTION_KEY(_FILE)/BACKUP_HMAC_KEY(_FILE) do cofre.
if [[ -z "${BACKUP_ENCRYPTION_KEY:-}" && -z "${BACKUP_ENCRYPTION_KEY_FILE:-}" ]]; then
    BACKUP_ENCRYPTION_KEY="rto-enc-$(openssl rand -hex 16)"
    export BACKUP_ENCRYPTION_KEY
fi
if [[ -z "${BACKUP_HMAC_KEY:-}" && -z "${BACKUP_HMAC_KEY_FILE:-}" ]]; then
    BACKUP_HMAC_KEY="rto-hmac-$(openssl rand -hex 16)"
    export BACKUP_HMAC_KEY
fi

if [[ -n "$external_pkg" ]]; then
    [[ -f "$external_pkg" ]] || fail_rto "RTO_BACKUP_INPUT não encontrado: ${external_pkg}"
    PKG="$external_pkg"
    RESTORE_SCOPE="pacote offsite ${PKG} → ${DST_DB}"
    echo "[restore-rto] usando pacote offsite existente: ${PKG}"
else
    echo "[restore-rto] criando banco de origem isolado ${SRC_DB}..."
    mysql_admin -e "CREATE DATABASE \`${SRC_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
        || fail_rto "não foi possível criar o banco de origem (credenciais sem CREATE DATABASE)."
    mysql_admin "$SRC_DB" <<'SQL' || fail_rto "não foi possível semear o banco de origem."
CREATE TABLE rto_drill (
    id INT NOT NULL PRIMARY KEY,
    label VARCHAR(64) NOT NULL
);
INSERT INTO rto_drill (id, label) VALUES
    (1, 'a'), (2, 'b'), (3, 'c'), (4, 'd'), (5, 'e');
SQL

    echo "[restore-rto] gerando backup cifrado do banco isolado..."
    BACKUP_DRY_RUN=0 \
    ALLOW_INTERNAL_DB=1 \
    APP_ROOT="$TMP/root" \
    APP_PROJECT="monitoria" \
    DEPLOY_ENV="dev" \
    BACKUP_DIR="$TMP/backups" \
    BACKUP_OFFSITE_DEST="$TMP/offsite" \
    BACKUP_RETENTION_DAYS=0 \
    BACKUP_RTO_HOURS="$RTO_LIMIT" \
    BACKUP_RPO_HOURS="$RPO_LIMIT" \
    DB_CONNECTION="$DB_CONNECTION" \
    DB_HOST="$DB_HOST" \
    DB_PORT="$DB_PORT" \
    DB_DATABASE="$SRC_DB" \
    DB_USERNAME="$RTO_DB_ADMIN_USER" \
    DB_PASSWORD="$RTO_DB_ADMIN_PASSWORD" \
    bash "$ROOT/scripts/backup-full.sh" >"$TMP/backup.log" 2>&1 \
        || { cat "$TMP/backup.log" >&2; fail_rto "backup-full.sh falhou no drill."; }

    PKG="$(find "$TMP/backups" -maxdepth 1 -type f -name 'monitoria-dev-*.tar.gz.enc' | head -n 1)"
    [[ -n "$PKG" ]] || fail_rto "pacote cifrado não foi gerado."
fi

mysql_admin -e "CREATE DATABASE \`${DST_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
    || fail_rto "não foi possível criar o banco de destino."
backup_epoch="$(stat -c %Y "$PKG")"

echo "[restore-rto] restaurando pacote em ambiente isolado..."
restore_start="$(date +%s)"
RESTORE_CONFIRM=yes \
ALLOW_INTERNAL_DB=1 \
APP_ROOT="$TMP/root" \
APP_PROJECT="monitoria" \
DEPLOY_ENV="dev" \
DB_CONNECTION="$DB_CONNECTION" \
DB_HOST="$DB_HOST" \
DB_PORT="$DB_PORT" \
DB_DATABASE="$DST_DB" \
DB_USERNAME="$RTO_DB_ADMIN_USER" \
DB_PASSWORD="$RTO_DB_ADMIN_PASSWORD" \
bash "$ROOT/scripts/restore-full.sh" --target "$TMP/restore" "$PKG" \
    >"$TMP/restore.log" 2>&1 \
    || { cat "$TMP/restore.log" >&2; fail_rto "restore-full.sh falhou no drill."; }
restore_end="$(date +%s)"

if [[ -n "$external_pkg" ]]; then
    table_count="$(mysql_admin -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DST_DB}';" 2>/dev/null || echo 0)"
    [[ "$table_count" =~ ^[0-9]+$ ]] && (( table_count > 0 )) \
        || fail_rto "banco restaurado do pacote offsite não contém tabelas."
    [[ -d "$TMP/restore/storage/app" ]] || fail_rto "storage/app não foi restaurado."
else
    restored_rows="$(mysql_admin -N -B -e "SELECT COUNT(*) FROM \`${DST_DB}\`.rto_drill;" 2>/dev/null || echo 0)"
    [[ "$restored_rows" == "5" ]] || fail_rto "integridade inválida: esperado 5 registros, obtido ${restored_rows}."
    [[ -f "$TMP/restore/storage/app/drill.pdf" ]] || fail_rto "storage/app não foi restaurado."
fi

rto_seconds=$((restore_end - restore_start))
rpo_seconds=$((restore_start - backup_epoch))
if (( rpo_seconds < 0 )); then
    rpo_seconds=0
fi
RTO_HOURS="$(awk -v s="$rto_seconds" 'BEGIN { printf "%.4f", s / 3600 }')"
RPO_HOURS="$(awk -v s="$rpo_seconds" 'BEGIN { printf "%.4f", s / 3600 }')"

echo "[restore-rto] RTO=${RTO_HOURS}h RPO=${RPO_HOURS}h (limites: RTO≤${RTO_LIMIT}h, RPO≤${RPO_LIMIT}h)"

if ! awk -v v="$RTO_HOURS" -v l="$RTO_LIMIT" 'BEGIN { exit !(v <= l) }'; then
    fail_rto "RTO ${RTO_HOURS}h excede o limiar de ${RTO_LIMIT}h."
fi
if ! awk -v v="$RPO_HOURS" -v l="$RPO_LIMIT" 'BEGIN { exit !(v <= l) }'; then
    fail_rto "RPO ${RPO_HOURS}h excede o limiar de ${RPO_LIMIT}h."
fi

write_evidence "APROVADO" ""
echo "[restore-rto] integridade validada; evidência gravada em ${EVIDENCE_FILE}"
echo "OK: restore comprovado (RTO=${RTO_HOURS}h RPO=${RPO_HOURS}h)."
