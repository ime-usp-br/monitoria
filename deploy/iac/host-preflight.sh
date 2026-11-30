#!/usr/bin/env bash
# IaC mínimo (DOS-021 / DTC-010): pré-condições do host antes do deploy.
# Verifica ferramentas, a rede externa e a resolução do banco por domínio.
# Não altera o host; apenas falha cedo quando algo essencial está ausente.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

CONFIG_ENV_FILE="${CONFIG_ENV_FILE:-.env.example}"
WEB_NETWORK="${WEB_NETWORK:-web}"
FAIL=0

fail() {
    echo "FALHOU: $*" >&2
    FAIL=1
}

pass() {
    echo "OK: $*"
}

env_value() {
    local key="$1"
    grep -E "^${key}=" "$CONFIG_ENV_FILE" 2>/dev/null | tail -n1 | cut -d= -f2-
}

command -v docker >/dev/null 2>&1 && pass "docker presente" || fail "docker não encontrado"
docker compose version >/dev/null 2>&1 && pass "docker compose v2 presente" || fail "docker compose v2 não encontrado"

if docker network inspect "$WEB_NETWORK" >/dev/null 2>&1; then
    pass "rede externa '$WEB_NETWORK' existe"
else
    fail "rede externa '$WEB_NETWORK' ausente (execute: make deploy-network)"
fi

registry="$(env_value IMAGE_REGISTRY)"
tag="$(env_value IMAGE_TAG)"
[[ -n "$registry" ]] && pass "IMAGE_REGISTRY definido" || fail "IMAGE_REGISTRY ausente em $CONFIG_ENV_FILE"
[[ "$tag" =~ ^sha-[0-9a-f]{40}$ ]] && pass "IMAGE_TAG imutável ($tag)" || fail "IMAGE_TAG deve ser sha-<40 hex> em $CONFIG_ENV_FILE"

db_host="$(env_value DB_HOST)"
if [[ -n "$db_host" ]]; then
    if getent hosts "$db_host" >/dev/null 2>&1; then
        pass "DB_HOST '$db_host' resolve"
    else
        fail "DB_HOST '$db_host' não resolve por DNS"
    fi
fi

if [[ "$FAIL" -ne 0 ]]; then
    echo "" >&2
    echo "Pré-condições do host: FALHOU." >&2
    exit 1
fi

echo ""
echo "Pré-condições do host: OK."
