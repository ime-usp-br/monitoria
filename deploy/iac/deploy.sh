#!/usr/bin/env bash
# Deploy registrado (DOS-021 / DTC-010).
#
# Recusa tag móvel, confirma que a tag imutável existe no registry, grava o
# registro do deploy e só então consome o artefato publicado. O Portainer usa
# a mesma tag; este caminho é a alternativa registrada via CLI.
set -euo pipefail

die() {
    echo "ERRO: $*" >&2
    exit 1
}

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

IMAGE_REGISTRY="${IMAGE_REGISTRY:?IMAGE_REGISTRY é obrigatório}"
IMAGE_TAG="${IMAGE_TAG:?IMAGE_TAG imutável é obrigatório}"
APP_IMAGE="${APP_IMAGE:-monitoria-app}"
WEB_IMAGE="${WEB_IMAGE:-monitoria-web}"
DEPLOY_ENV="${DEPLOY_ENV:?DEPLOY_ENV é obrigatório (dev|homolog|prod)}"
COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.yml}"
COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-monitoria-${DEPLOY_ENV}}"
DEPLOY_RECORD_DIR="${DEPLOY_RECORD_DIR:-tmp/deploy}"
DEPLOY_OPERATION="${DEPLOY_OPERATION:-deploy}"

[[ "$IMAGE_TAG" =~ ^sha-[0-9a-f]{40}$ ]] || \
    die "tag móvel recusada: '$IMAGE_TAG' (use sha-<commit> do manifesto de release)"

mkdir -p "$DEPLOY_RECORD_DIR"

for name in "$APP_IMAGE" "$WEB_IMAGE"; do
    ref="${IMAGE_REGISTRY}/${name}:${IMAGE_TAG}"
    docker manifest inspect "$ref" >/dev/null 2>&1 || \
        die "artefato imutável ausente no registry: $ref"
done

ACTOR="${GITHUB_ACTOR:-$(id -un 2>/dev/null || echo unknown)}"
CREATED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
RECORD="${DEPLOY_RECORD_DIR}/${DEPLOY_OPERATION}-${DEPLOY_ENV}-${IMAGE_TAG}-$(date -u +%Y%m%dT%H%M%SZ).json"

cat > "$RECORD" <<JSON
{
  "operation": "${DEPLOY_OPERATION}",
  "deploy_env": "${DEPLOY_ENV}",
  "image_tag": "${IMAGE_TAG}",
  "registry": "${IMAGE_REGISTRY}",
  "compose_project": "${COMPOSE_PROJECT_NAME}",
  "compose_file": "${COMPOSE_FILE}",
  "rollback_from": "${DEPLOY_ROLLBACK_FROM:-}",
  "created_at": "${CREATED_AT}",
  "actor": "${ACTOR}"
}
JSON
echo "Registro de ${DEPLOY_OPERATION}: $RECORD"

export IMAGE_REGISTRY IMAGE_TAG APP_IMAGE WEB_IMAGE

docker compose -p "$COMPOSE_PROJECT_NAME" -f "$COMPOSE_FILE" pull
docker compose -p "$COMPOSE_PROJECT_NAME" -f "$COMPOSE_FILE" up -d --no-build --remove-orphans

docker compose -p "$COMPOSE_PROJECT_NAME" -f "$COMPOSE_FILE" exec -T web sh /usr/local/bin/healthcheck.sh
echo "OK: ${DEPLOY_ENV} ativo na tag imutável ${IMAGE_TAG}."
