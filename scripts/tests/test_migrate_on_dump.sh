#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Exercita a cadeia completa de migrations (ETP-014) sobre uma cópia do dump.
#
# 1. Sobe um banco MariaDB isolado (docker-compose.test.yml, projeto próprio).
# 2. Importa o dump de produção/homologação nesse banco efêmero.
# 3. Executa o diagnóstico READ-ONLY database/diagnostics/orphans.sql e conta
#    as violações retornadas.
# 4. Executa `php artisan migrate --force` e exige exit code 0.
# 5. Compara o total registrado em schema_quarantine + schema_rejects com o
#    diagnóstico e exige payload em todo rejeitado.
#
# Uso:
#   bash scripts/tests/test_migrate_on_dump.sh [/caminho/dump.sql]
#   DUMP_FILE=/caminho/dump.sql bash scripts/tests/test_migrate_on_dump.sh
#
# O dump NÃO é versionado; quando ausente o script falha com mensagem clara.
# ---------------------------------------------------------------------------
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

COMPOSE_FILE="docker-compose.test.yml"
PROJECT_NAME="monitoria-dump-check"
DUMP_DB="monitoria_dump_check"
COMPOSE=(docker compose -f "$COMPOSE_FILE" -p "$PROJECT_NAME")

DUMP_FILE="${DUMP_FILE:-${1:-}}"
if [ -z "$DUMP_FILE" ]; then
    DUMP_FILE="$(ls -t tmp/monitoria_*.sql 2>/dev/null | head -n1 || true)"
fi

if [ -z "$DUMP_FILE" ] || [ ! -f "$DUMP_FILE" ]; then
    echo "ERRO: dump não encontrado. Informe DUMP_FILE=... ou passe o caminho como argumento." >&2
    exit 2
fi

echo "[dump] arquivo: $DUMP_FILE"
echo "[dump] banco isolado: $DUMP_DB (projeto compose $PROJECT_NAME)"

cleanup() {
    "${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT

"${COMPOSE[@]}" up -d db

echo "[dump] aguardando MariaDB..."
for _ in $(seq 1 60); do
    if "${COMPOSE[@]}" exec -T db mariadb-admin ping -h 127.0.0.1 -uroot -proot --silent >/dev/null 2>&1; then
        break
    fi
    sleep 2
done

if ! "${COMPOSE[@]}" exec -T db mariadb-admin ping -h 127.0.0.1 -uroot -proot --silent >/dev/null 2>&1; then
    echo "ERRO: MariaDB não ficou pronta." >&2
    exit 1
fi

echo "[dump] recriando banco $DUMP_DB..."
"${COMPOSE[@]}" exec -T db mariadb -uroot -proot -e \
    "DROP DATABASE IF EXISTS \`${DUMP_DB}\`; CREATE DATABASE \`${DUMP_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "[dump] importando dump..."
# O dump pode conter CREATE DATABASE/USE para outro nome; importamos no banco
# isolado independentemente do cabeçalho original.
sed -E 's/^CREATE DATABASE .*$//; s/^USE `[^`]+`;$//' "$DUMP_FILE" \
    | "${COMPOSE[@]}" exec -T db mariadb -uroot -proot "$DUMP_DB"

echo "[dump] executando diagnóstico database/diagnostics/orphans.sql..."
DIAGNOSTIC_OUTPUT="$("${COMPOSE[@]}" exec -T db mariadb -uroot -proot -N -B "$DUMP_DB" < database/diagnostics/orphans.sql)"
DIAGNOSTIC_COUNT="$(printf '%s\n' "$DIAGNOSTIC_OUTPUT" | sed '/^[[:space:]]*$/d' | wc -l | tr -d ' ')"
echo "[dump] violações diagnosticadas antes da migration: $DIAGNOSTIC_COUNT"

echo "[dump] executando php artisan migrate --force..."
set +e
MIGRATE_OUTPUT="$("${COMPOSE[@]}" run --rm --no-deps --build \
    -e DB_DATABASE="$DUMP_DB" \
    -e DB_USERNAME=root \
    -e DB_PASSWORD=root \
    test sh -c 'php artisan migrate --force' 2>&1)"
MIGRATE_EXIT=$?
set -e

printf '%s\n' "$MIGRATE_OUTPUT" | tail -n 40

if [ "$MIGRATE_EXIT" -ne 0 ]; then
    echo "ERRO: php artisan migrate --force falhou com exit $MIGRATE_EXIT." >&2
    exit "$MIGRATE_EXIT"
fi

echo "[dump] coletando contagens de auditoria..."
COUNTS="$("${COMPOSE[@]}" exec -T db mariadb -uroot -proot -N -B "$DUMP_DB" -e \
    "SELECT (SELECT COUNT(*) FROM schema_rejects), (SELECT COUNT(*) FROM schema_quarantine);")"
REJECTS="$(printf '%s\n' "$COUNTS" | awk '{print $1}')"
QUARANTINE="$(printf '%s\n' "$COUNTS" | awk '{print $2}')"
RECORDED=$((REJECTS + QUARANTINE))

echo "[dump] schema_rejects=$REJECTS schema_quarantine=$QUARANTINE total=$RECORDED diagnostico=$DIAGNOSTIC_COUNT"

FAIL=0

if [ "$RECORDED" -lt "$DIAGNOSTIC_COUNT" ]; then
    echo "ERRO: total auditado ($RECORDED) menor que as violações diagnosticadas ($DIAGNOSTIC_COUNT)." >&2
    FAIL=1
fi

if [ "$DIAGNOSTIC_COUNT" -gt 0 ] && [ "$RECORDED" -eq 0 ]; then
    echo "ERRO: havia violações diagnosticadas, mas nenhuma foi registrada na quarentena/rejeitados." >&2
    FAIL=1
fi

NULL_PAYLOADS="$("${COMPOSE[@]}" exec -T db mariadb -uroot -proot -N -B "$DUMP_DB" -e \
    "SELECT COUNT(*) FROM schema_rejects WHERE payload IS NULL;")"
if [ "$(printf '%s' "$NULL_PAYLOADS" | tr -d '[:space:]')" != "0" ]; then
    echo "ERRO: existe rejeitado sem payload (exclusão sem cópia integral)." >&2
    FAIL=1
fi

if [ "$FAIL" -ne 0 ]; then
    exit 1
fi

echo "[dump] OK: cadeia 000000-000019 aplicada sem abortar; auditoria comparada com o diagnóstico."
