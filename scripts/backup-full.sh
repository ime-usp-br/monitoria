#!/usr/bin/env bash
# Backup completo do Sistema de Monitoria: banco + storage/app + .env + manifest.
#
# Nunca imprime senha nem conteúdo de .env. Usa umask 077 e gera SHA-256 de
# cada artefato no manifest.json.
#
# Uso:
#   ./scripts/backup-full.sh
#   BACKUP_DRY_RUN=1 APP_ROOT=/tmp/fake BACKUP_DIR=/tmp/backups ./scripts/backup-full.sh
#
# Variáveis: APP_PROJECT, DEPLOY_ENV, BACKUP_DIR, BACKUP_RETENTION_DAYS,
# DB_* / DATABASE_URL (repassadas ao backup-db.sh).

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="${APP_ROOT:-$(cd "$SCRIPT_DIR/.." && pwd)}"
APP_PROJECT="${APP_PROJECT:-monitoria}"
DEPLOY_ENV="${DEPLOY_ENV:-dev}"
BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
BACKUP_DRY_RUN="${BACKUP_DRY_RUN:-0}"

case "$BACKUP_DIR" in
    /*) ;;
    *) BACKUP_DIR="$APP_ROOT/$BACKUP_DIR" ;;
esac

timestamp="$(date +%Y%m%d-%H%M%S)"
full_dir="${BACKUP_DIR}/${APP_PROJECT}-${DEPLOY_ENV}-${timestamp}"

cleanup() {
    if [[ -d "${full_dir:-}" && ! -f "${full_dir}/manifest.json" ]]; then
        rm -rf "$full_dir"
    fi
}
trap cleanup EXIT

mkdir -p "$full_dir"

echo "[backup-full] destino: ${full_dir}"

db_artifact=""
if [[ "$BACKUP_DRY_RUN" == "1" ]]; then
    db_artifact="database.dry-run.sql"
    printf '%s\n' '-- BACKUP_DRY_RUN: dump real não executado neste artefato.' > "${full_dir}/${db_artifact}"
    echo "[backup-full] modo dry-run: banco não foi acessado."
else
    echo "[backup-full] gerando backup do banco..."
    BACKUP_DIR="$full_dir" bash "$SCRIPT_DIR/backup-db.sh"
    db_artifact="$(find "$full_dir" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' \) ! -name '*.sha256' | head -n 1 | xargs -r basename)"
    if [[ -z "$db_artifact" ]]; then
        echo "ERRO: backup-db.sh não produziu arquivo .sql/.sql.gz." >&2
        exit 1
    fi
fi

storage_artifact=""
if [[ -d "$APP_ROOT/storage/app" ]]; then
    storage_artifact="storage-app.tar.gz"
    echo "[backup-full] compactando storage/app (sem graphs temporários)..."
    tar -czf "${full_dir}/${storage_artifact}" \
        --exclude='storage/app/graphs' \
        -C "$APP_ROOT" storage/app
else
    echo "[backup-full] AVISO: storage/app ausente; artefato não gerado." >&2
fi

env_artifact=""
if [[ -f "$APP_ROOT/.env" ]]; then
    env_artifact="env.backup"
    cp "$APP_ROOT/.env" "${full_dir}/${env_artifact}"
    chmod 600 "${full_dir}/${env_artifact}"
    echo "[backup-full] .env copiado (conteúdo não é exibido)."
else
    echo "[backup-full] AVISO: .env ausente; artefato não gerado." >&2
fi

FULL_DIR="$full_dir" \
APP_ROOT="$APP_ROOT" \
APP_PROJECT="$APP_PROJECT" \
DEPLOY_ENV="$DEPLOY_ENV" \
DB_ARTIFACT="$db_artifact" \
STORAGE_ARTIFACT="$storage_artifact" \
ENV_ARTIFACT="$env_artifact" \
BACKUP_DRY_RUN="$BACKUP_DRY_RUN" \
python3 - <<'PY'
import hashlib
import json
import os
import subprocess
from datetime import datetime, timezone
from pathlib import Path

full_dir = Path(os.environ["FULL_DIR"])
app_root = Path(os.environ["APP_ROOT"])

def checksum(path: Path) -> dict:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return {
        "file": path.name,
        "size": path.stat().st_size,
        "sha256": digest.hexdigest(),
    }

def git_value(args: list[str]) -> str:
    try:
        return subprocess.check_output(["git", "-C", str(app_root), *args], stderr=subprocess.DEVNULL, text=True).strip()
    except Exception:
        return "unknown"

contents = {}
for key, env_name in (
    ("database", "DB_ARTIFACT"),
    ("storage_app", "STORAGE_ARTIFACT"),
    ("env", "ENV_ARTIFACT"),
):
    name = os.environ.get(env_name, "")
    contents[key] = checksum(full_dir / name) if name else None

manifest = {
    "schema": 1,
    "project": os.environ["APP_PROJECT"],
    "environment": os.environ["DEPLOY_ENV"],
    "created_at": datetime.now(timezone.utc).isoformat(),
    "dry_run": os.environ.get("BACKUP_DRY_RUN") == "1",
    "git": {
        "commit": git_value(["rev-parse", "HEAD"]),
        "version": git_value(["describe", "--always", "--dirty"]),
    },
    "contents": contents,
}

(full_dir / "manifest.json").write_text(json.dumps(manifest, indent=2, ensure_ascii=False) + "\n")
PY

chmod 600 "$full_dir"/*.json "$full_dir"/*.tar.gz "$full_dir"/*.sql "$full_dir"/*.sql.gz 2>/dev/null || true
chmod 700 "$full_dir"

trap - EXIT

echo "[backup-full] manifest: ${full_dir}/manifest.json"
echo "[backup-full] OK: ${full_dir}"

if [[ "$BACKUP_RETENTION_DAYS" =~ ^[0-9]+$ ]] && (( BACKUP_RETENTION_DAYS > 0 )); then
    echo "[backup-full] aplicando retenção de ${BACKUP_RETENTION_DAYS} dias..."
    find "$BACKUP_DIR" -maxdepth 1 -type d -name "${APP_PROJECT}-${DEPLOY_ENV}-*" \
        -mtime +"$BACKUP_RETENTION_DAYS" -exec rm -rf {} +
fi

echo "[backup-full] concluído."
