#!/usr/bin/env bash
# Restore verificado de um backup completo (banco + storage/app + .env).
#
# Uso:
#   ./scripts/restore-full.sh backups/monitoria-prod-20260101-120000
#   RESTORE_DRY_RUN=1 ./scripts/restore-full.sh --target /tmp/restore <dir>
#   ./scripts/restore-full.sh --files-only --target /tmp/restore <dir>
#   DEPLOY_ENV=prod ./scripts/restore-full.sh --confirm-prod <dir>
#
# Valida SHA-256 do manifest antes de qualquer escrita. Em produção exige
# RESTORE_CONFIRM=yes (ou terminal interativo) e --confirm-prod.
# Nunca imprime conteúdo do .env.

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="${APP_ROOT:-$(cd "$SCRIPT_DIR/.." && pwd)}"
DEPLOY_ENV="${DEPLOY_ENV:-dev}"
RESTORE_DRY_RUN="${RESTORE_DRY_RUN:-0}"
FILES_ONLY="${RESTORE_FILES_ONLY:-0}"
PROD_CONFIRM=false
TARGET_ROOT="$APP_ROOT"
BACKUP_DIR=""

usage() {
    cat >&2 <<'EOF'
Uso: restore-full.sh [--confirm-prod] [--dry-run] [--files-only] [--target DIR] <diretório-do-backup>

Variáveis: APP_ROOT, DEPLOY_ENV, RESTORE_CONFIRM=yes, RESTORE_DRY_RUN=1,
RESTORE_FILES_ONLY=1.
EOF
    exit 2
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --confirm-prod) PROD_CONFIRM=true; shift ;;
        --dry-run) RESTORE_DRY_RUN=1; shift ;;
        --files-only) FILES_ONLY=1; shift ;;
        --target) TARGET_ROOT="${2:?--target exige um diretório}"; shift 2 ;;
        -h|--help) usage ;;
        -*) echo "Opção desconhecida: $1" >&2; usage ;;
        *) BACKUP_DIR="$1"; shift ;;
    esac
done

[[ -n "$BACKUP_DIR" ]] || usage
[[ -d "$BACKUP_DIR" ]] || { echo "ERRO: diretório não encontrado: $BACKUP_DIR" >&2; exit 1; }
[[ -f "$BACKUP_DIR/manifest.json" ]] || { echo "ERRO: manifest.json ausente em $BACKUP_DIR" >&2; exit 1; }

command -v python3 >/dev/null 2>&1 || { echo "ERRO: python3 não encontrado." >&2; exit 1; }

BACKUP_DIR="$BACKUP_DIR" python3 - <<'PY'
import hashlib
import json
import os
import sys
from pathlib import Path

root = Path(os.environ["BACKUP_DIR"])
manifest = json.loads((root / "manifest.json").read_text())
errors = []

for key, item in manifest.get("contents", {}).items():
    if not item:
        continue

    path = root / item["file"]
    if not path.is_file():
        errors.append(f"{key}: arquivo ausente {item['file']}")
        continue

    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)

    if digest.hexdigest() != item["sha256"]:
        errors.append(f"{key}: SHA-256 divergente em {item['file']}")
    elif path.stat().st_size != int(item["size"]):
        errors.append(f"{key}: tamanho divergente em {item['file']}")
    else:
        print(f"OK: {key} ({item['file']}, {item['size']} bytes)")

if errors:
    print("\n".join("ERRO: " + error for error in errors), file=sys.stderr)
    sys.exit(1)
PY

if [[ "$RESTORE_DRY_RUN" == "1" ]]; then
    echo "[restore-full] dry-run: checksums válidos; banco, storage e .env não foram alterados."
    exit 0
fi

if [[ "${RESTORE_CONFIRM:-}" != "yes" ]]; then
    if [[ ! -t 0 ]]; then
        echo "ERRO: confirmação explícita necessária. Use RESTORE_CONFIRM=yes em ambiente não interativo." >&2
        exit 1
    fi
    printf "Digite 'restaurar' para continuar: "
    read -r answer
    [[ "$answer" == "restaurar" ]] || { echo "Cancelado." >&2; exit 1; }
fi

if [[ "$DEPLOY_ENV" == "prod" || "${APP_ENV:-}" == "prod" ]]; then
    if [[ "$PROD_CONFIRM" != "true" ]]; then
        echo "ERRO: restore em produção exige --confirm-prod além da confirmação normal." >&2
        exit 1
    fi
fi

manifest_value() {
    BACKUP_DIR="$BACKUP_DIR" KEY="$1" python3 - <<'PY'
import json
import os
from pathlib import Path

manifest = json.loads((Path(os.environ["BACKUP_DIR"]) / "manifest.json").read_text())
item = manifest.get("contents", {}).get(os.environ["KEY"])
print(item["file"] if item else "")
PY
}

mkdir -p "$TARGET_ROOT"

db_file="$(manifest_value database)"
storage_file="$(manifest_value storage_app)"
env_file="$(manifest_value env)"

if [[ "$FILES_ONLY" != "1" ]]; then
    [[ -n "$db_file" ]] || { echo "ERRO: backup sem artefato de banco." >&2; exit 1; }
    if grep -q '"dry_run": true' "$BACKUP_DIR/manifest.json"; then
        echo "ERRO: este é um backup dry-run e não contém dump real do banco." >&2
        exit 1
    fi

    echo "[restore-full] restaurando banco via restore-db.sh..."
    restore_args=()
    if [[ "$PROD_CONFIRM" == "true" ]]; then
        restore_args+=(--confirm-prod)
    fi

    RESTORE_CONFIRM=yes \
    DEPLOY_ENV="$DEPLOY_ENV" \
    bash "$SCRIPT_DIR/restore-db.sh" "${restore_args[@]}" "$BACKUP_DIR/$db_file"
fi

if [[ -n "$storage_file" ]]; then
    echo "[restore-full] extraindo storage/app em ${TARGET_ROOT}..."
    tar -xzf "$BACKUP_DIR/$storage_file" --no-same-owner -C "$TARGET_ROOT"
fi

if [[ -n "$env_file" ]]; then
    echo "[restore-full] restaurando .env em ${TARGET_ROOT} (conteúdo não é exibido)..."
    cp "$BACKUP_DIR/$env_file" "$TARGET_ROOT/.env"
    chmod 600 "$TARGET_ROOT/.env"
fi

pdf_ok=false
while IFS= read -r -d '' pdf; do
    if [[ "$(head -c 4 "$pdf")" == "%PDF" ]]; then
        echo "[restore-full] PDF validado: ${pdf}"
        pdf_ok=true
        break
    fi
done < <(find "$TARGET_ROOT/storage/app" -type f -name '*.pdf' -print0 2>/dev/null)

if [[ "$pdf_ok" != "true" ]]; then
    echo "[restore-full] AVISO: nenhum PDF legível encontrado em storage/app." >&2
fi

if command -v php >/dev/null 2>&1 && [[ -f "$TARGET_ROOT/artisan" ]]; then
    echo "[restore-full] executando monitoria:health --deep..."
    (cd "$TARGET_ROOT" && php artisan monitoria:health --deep) || echo "[restore-full] AVISO: healthcheck falhou; valide a aplicação manualmente." >&2
else
    echo "[restore-full] AVISO: php/artisan indisponível; healthcheck não executado." >&2
fi

echo "[restore-full] concluído. Backup preservado em ${BACKUP_DIR}."
