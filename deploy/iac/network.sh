#!/usr/bin/env bash
# IaC mínimo (DOS-021 / DTC-010): garante a rede externa compartilhada entre
# o NPM e a stack. Idempotente; pode ser executado a cada provisionamento.
set -euo pipefail

WEB_NETWORK="${WEB_NETWORK:-web}"

command -v docker >/dev/null 2>&1 || {
    echo "ERRO: docker não encontrado." >&2
    exit 1
}

if docker network inspect "$WEB_NETWORK" >/dev/null 2>&1; then
    echo "OK: rede externa '$WEB_NETWORK' já existe."
else
    docker network create "$WEB_NETWORK" >/dev/null
    echo "OK: rede externa '$WEB_NETWORK' criada."
fi
