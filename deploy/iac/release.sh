#!/usr/bin/env bash
# Release imutável (DOS-021 / DTC-010).
#
# Constrói e publica as imagens `sha-<commit>` no registry e grava o manifesto
# de release que registra commit, tag, imagens e digests. O mesmo manifesto é
# consumido pelo Portainer e guardado como artefato do pipeline.
set -euo pipefail

die() {
    echo "ERRO: $*" >&2
    exit 1
}

info() {
    echo "OK: $*"
}

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

IMAGE_REGISTRY="${IMAGE_REGISTRY:?IMAGE_REGISTRY é obrigatório}"
APP_IMAGE="${APP_IMAGE:-monitoria-app}"
WEB_IMAGE="${WEB_IMAGE:-monitoria-web}"

SHA="${GITHUB_SHA:-$(git rev-parse HEAD 2>/dev/null || true)}"
[[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || die "commit inválido para release: '$SHA'"

IMAGE_TAG="${IMAGE_TAG:-sha-$SHA}"
[[ "$IMAGE_TAG" =~ ^sha-[0-9a-f]{40}$ ]] || \
    die "tag imutável inválida: '$IMAGE_TAG' (esperado sha-<40 hex>)"
[[ "$IMAGE_TAG" == "sha-$SHA" ]] || \
    die "IMAGE_TAG '$IMAGE_TAG' não corresponde ao commit '$SHA'"

RELEASE_RECORD_DIR="${RELEASE_RECORD_DIR:-tmp/releases}"
mkdir -p "$RELEASE_RECORD_DIR"

SOURCE_URL="${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-local/repo}"
VERSION="$IMAGE_TAG"

command -v docker >/dev/null 2>&1 || die "docker não encontrado"
docker buildx version >/dev/null 2>&1 || die "docker buildx não encontrado"

build_push() {
    local target="$1"
    local name="$2"
    local ref="${IMAGE_REGISTRY}/${name}:${IMAGE_TAG}"
    local args=(
        build
        --target "$target"
        --build-arg VCS_REF="$SHA"
        --build-arg VERSION="$VERSION"
        --build-arg SOURCE_URL="$SOURCE_URL"
        --label "org.opencontainers.image.revision=$SHA"
        --label "org.opencontainers.image.version=$VERSION"
        --label "org.opencontainers.image.source=$SOURCE_URL"
        --tag "$ref"
        --push
        .
    )

    # Atestação/SBOM exige driver docker-container (buildx no CI). Fica opt-in
    # para não quebrar hosts com o driver docker padrão.
    if [[ "${RELEASE_ATTESTATIONS:-0}" == "1" ]]; then
        args+=(--provenance=true --sbom=true)
    fi

    echo "Publicando $ref"
    docker buildx "${args[@]}"
}

build_push runtime "$APP_IMAGE"
build_push web "$WEB_IMAGE"

APP_REF="${IMAGE_REGISTRY}/${APP_IMAGE}:${IMAGE_TAG}"
WEB_REF="${IMAGE_REGISTRY}/${WEB_IMAGE}:${IMAGE_TAG}"
APP_DIGEST="$(docker buildx imagetools inspect "$APP_REF" --format '{{.Manifest.Digest}}' 2>/dev/null || true)"
WEB_DIGEST="$(docker buildx imagetools inspect "$WEB_REF" --format '{{.Manifest.Digest}}' 2>/dev/null || true)"

CREATED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ACTOR="${GITHUB_ACTOR:-$(id -un 2>/dev/null || echo unknown)}"
MANIFEST="${RELEASE_RECORD_DIR}/release-${IMAGE_TAG}.json"

cat > "$MANIFEST" <<JSON
{
  "commit": "${SHA}",
  "image_tag": "${IMAGE_TAG}",
  "registry": "${IMAGE_REGISTRY}",
  "app_image": "${APP_REF}",
  "web_image": "${WEB_REF}",
  "app_digest": "${APP_DIGEST}",
  "web_digest": "${WEB_DIGEST}",
  "created_at": "${CREATED_AT}",
  "actor": "${ACTOR}",
  "approval_environment": "release"
}
JSON

printf '%s\n' "$(cat "$MANIFEST")" >> "${RELEASE_RECORD_DIR}/release-log.jsonl"
info "manifesto de release: $MANIFEST"
