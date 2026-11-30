#!/usr/bin/env bash
# Rollback oficial por tag imutável (DOS-021 / DTC-010).
#
# Uso: make rollback TO=sha-<commit-anterior>
# Grava o registro de rollback e reimplanta a tag anterior. Migrations são
# forward-only: em produção, prefira restore do backup verificado quando o
# schema também regrediu.
set -euo pipefail

die() {
    echo "ERRO: $*" >&2
    exit 1
}

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

TO="${TO:-${IMAGE_TAG:-}}"
[[ -n "$TO" ]] || die "informe a tag anterior: make rollback TO=sha-<commit>"
[[ "$TO" =~ ^sha-[0-9a-f]{40}$ ]] || \
    die "rollback exige tag imutável sha-<40 hex>; recebido: '$TO'"

DEPLOY_ROLLBACK_FROM="${DEPLOY_ROLLBACK_FROM:-${CURRENT_TAG:-unknown}}"
export DEPLOY_ROLLBACK_FROM
export DEPLOY_OPERATION="rollback"
export IMAGE_TAG="$TO"

exec bash "$ROOT_DIR/deploy/iac/deploy.sh"
