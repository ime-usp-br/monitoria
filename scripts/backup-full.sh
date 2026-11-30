#!/usr/bin/env bash
# Backup completo do Sistema de Monitoria: banco + storage/app + manifest.
#
# Política RGN-014 / DOS-013:
#   - o pacote é cifrado com chave gerenciada FORA do host (env ou arquivo de
#     segredo montado pelo cofre/Portainer);
#   - o manifest recebe HMAC-SHA256;
#   - o pacote é enviado para destino offsite configurado;
#   - o `.env` NÃO entra no pacote: os segredos vivem no cofre/Portainer.
#
# Falha de cifra ou de envio offsite interrompe o backup com exit != 0.
# Nunca imprime senha, chave ou conteúdo de `.env`. Usa umask 077.
#
# Uso:
#   ./scripts/backup-full.sh
#   BACKUP_DRY_RUN=1 APP_ROOT=/tmp/fake BACKUP_DIR=/tmp/backups \
#       BACKUP_ENCRYPTION_KEY=... ./scripts/backup-full.sh
#
# Variáveis: APP_PROJECT, DEPLOY_ENV, BACKUP_DIR, BACKUP_RETENTION_DAYS,
# BACKUP_ENCRYPTION_KEY(_FILE), BACKUP_HMAC_KEY(_FILE), BACKUP_OFFSITE_DEST,
# BACKUP_OFFSITE_REQUIRED, BACKUP_RTO_HOURS, BACKUP_RPO_HOURS,
# BACKUP_KDF_ITERATIONS, DB_* / DATABASE_URL (repassadas ao backup-db.sh).
#
# Saída: ${BACKUP_DIR}/<projeto>-<env>-<timestamp>.tar.gz.enc
#        ${BACKUP_DIR}/<projeto>-<env>-<timestamp>.tar.gz.enc.sha256
#        ${BACKUP_DIR}/<projeto>-<env>-<timestamp>.tar.gz.enc.meta.json

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="${APP_ROOT:-$(cd "$SCRIPT_DIR/.." && pwd)}"
APP_PROJECT="${APP_PROJECT:-monitoria}"
DEPLOY_ENV="${DEPLOY_ENV:-dev}"
BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
BACKUP_DRY_RUN="${BACKUP_DRY_RUN:-0}"
BACKUP_OFFSITE_DEST="${BACKUP_OFFSITE_DEST:-}"
BACKUP_OFFSITE_REQUIRED="${BACKUP_OFFSITE_REQUIRED:-0}"
BACKUP_RTO_HOURS="${BACKUP_RTO_HOURS:-8}"
BACKUP_RPO_HOURS="${BACKUP_RPO_HOURS:-24}"
BACKUP_KDF_ITERATIONS="${BACKUP_KDF_ITERATIONS:-200000}"
BACKUP_ENCRYPTION_CIPHER="${BACKUP_ENCRYPTION_CIPHER:-aes-256-cbc}"

case "$BACKUP_DIR" in
    /*) ;;
    *) BACKUP_DIR="$APP_ROOT/$BACKUP_DIR" ;;
esac

fail() {
    echo "ERRO: $*" >&2
    exit 1
}

# ---------------------------------------------------------------------------
# Chaves: preferir arquivos de segredo fora do host (cofre/Portainer).
# ---------------------------------------------------------------------------
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE:-}" ]]; then
    [[ -r "$BACKUP_ENCRYPTION_KEY_FILE" ]] || fail "BACKUP_ENCRYPTION_KEY_FILE não é legível."
    BACKUP_ENCRYPTION_KEY="$(tr -d '\r\n' < "$BACKUP_ENCRYPTION_KEY_FILE")"
fi
[[ -n "${BACKUP_ENCRYPTION_KEY:-}" ]] || fail "BACKUP_ENCRYPTION_KEY ausente (use a chave do cofre/Portainer)."

if [[ -n "${BACKUP_HMAC_KEY_FILE:-}" ]]; then
    [[ -r "$BACKUP_HMAC_KEY_FILE" ]] || fail "BACKUP_HMAC_KEY_FILE não é legível."
    BACKUP_HMAC_KEY="$(tr -d '\r\n' < "$BACKUP_HMAC_KEY_FILE")"
fi
if [[ -z "${BACKUP_HMAC_KEY:-}" ]]; then
    # Chave de HMAC derivada da chave de cifra quando não há chave dedicada.
    BACKUP_HMAC_KEY="$(printf '%s' "$BACKUP_ENCRYPTION_KEY" | sha256sum | awk '{print $1}')"
fi

# `openssl ... -pass env:` só enxerga variáveis EXPORTADAS. Quando a chave vem
# de arquivo (`*_KEY_FILE`, caminho preferencial do cofre/Portainer), o simple
# assignment acima cria uma variável de shell que precisa ser exportada.
export BACKUP_ENCRYPTION_KEY BACKUP_HMAC_KEY

command -v openssl >/dev/null 2>&1 || fail "openssl não encontrado; cifra indisponível."
command -v python3 >/dev/null 2>&1 || fail "python3 não encontrado."
command -v sha256sum >/dev/null 2>&1 || fail "sha256sum não encontrado."
command -v tar >/dev/null 2>&1 || fail "tar não encontrado."

if [[ -n "$BACKUP_OFFSITE_DEST" ]]; then
    case "$BACKUP_OFFSITE_DEST" in
        rclone:*) command -v rclone >/dev/null 2>&1 || fail "BACKUP_OFFSITE_DEST usa rclone, mas rclone não está instalado." ;;
    esac
elif [[ "$BACKUP_OFFSITE_REQUIRED" == "1" || "$DEPLOY_ENV" == "prod" ]]; then
    fail "BACKUP_OFFSITE_DEST é obrigatório (offsite) em produção/requerido."
fi

mkdir -p "$BACKUP_DIR"

timestamp="$(date +%Y%m%d-%H%M%S)"
base="${APP_PROJECT}-${DEPLOY_ENV}-${timestamp}"
package_name="${base}.tar.gz.enc"
package_path="${BACKUP_DIR}/${package_name}"
checksum_path="${package_path}.sha256"
meta_path="${package_path}.meta.json"
work_dir="$(mktemp -d "${BACKUP_DIR}/.work-${base}-XXXXXX")"
plain_tar="${work_dir}/package.tar.gz"

cleanup() {
    if [[ -n "${work_dir:-}" && -d "$work_dir" ]]; then
        rm -rf "$work_dir"
    fi
}
trap cleanup EXIT

echo "[backup-full] destino: ${BACKUP_DIR}"
echo "[backup-full] pacote: ${package_name}"

db_artifact=""
if [[ "$BACKUP_DRY_RUN" == "1" ]]; then
    db_artifact="database.dry-run.sql"
    printf '%s\n' '-- BACKUP_DRY_RUN: dump real não executado neste artefato.' > "${work_dir}/${db_artifact}"
    echo "[backup-full] modo dry-run: banco não foi acessado."
else
    echo "[backup-full] gerando backup do banco..."
    BACKUP_DIR="$work_dir" bash "$SCRIPT_DIR/backup-db.sh"
    db_artifact="$(find "$work_dir" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' \) ! -name '*.sha256' | head -n 1 | xargs -r basename)"
    [[ -n "$db_artifact" ]] || fail "backup-db.sh não produziu arquivo .sql/.sql.gz."
fi

storage_artifact=""
if [[ -d "$APP_ROOT/storage/app" ]]; then
    storage_artifact="storage-app.tar.gz"
    echo "[backup-full] compactando storage/app (sem graphs temporários)..."
    tar -czf "${work_dir}/${storage_artifact}" \
        --exclude='storage/app/graphs' \
        -C "$APP_ROOT" storage/app
else
    echo "[backup-full] AVISO: storage/app ausente; artefato não gerado." >&2
fi

# `.env` é deliberadamente excluído: os segredos vêm do cofre/Portainer.
if [[ -f "$APP_ROOT/.env" ]]; then
    echo "[backup-full] .env excluído do pacote (segredos ficam no cofre)."
fi

# ---------------------------------------------------------------------------
# Manifest com checksums + HMAC.
# ---------------------------------------------------------------------------
FULL_DIR="$work_dir" \
APP_ROOT="$APP_ROOT" \
APP_PROJECT="$APP_PROJECT" \
DEPLOY_ENV="$DEPLOY_ENV" \
DB_ARTIFACT="$db_artifact" \
STORAGE_ARTIFACT="$storage_artifact" \
BACKUP_DRY_RUN="$BACKUP_DRY_RUN" \
BACKUP_RTO_HOURS="$BACKUP_RTO_HOURS" \
BACKUP_RPO_HOURS="$BACKUP_RPO_HOURS" \
BACKUP_ENCRYPTION_CIPHER="$BACKUP_ENCRYPTION_CIPHER" \
BACKUP_KDF_ITERATIONS="$BACKUP_KDF_ITERATIONS" \
HMAC_KEY="$BACKUP_HMAC_KEY" \
python3 - <<'PY'
import hashlib
import hmac
import json
import os
import subprocess
from datetime import datetime, timezone
from pathlib import Path

work_dir = Path(os.environ["FULL_DIR"])

def checksum(name: str):
    if not name:
        return None
    path = work_dir / name
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return {"file": name, "size": path.stat().st_size, "sha256": digest.hexdigest()}

def git_value(args):
    try:
        return subprocess.check_output(
            ["git", "-C", os.environ.get("APP_ROOT", str(work_dir)), *args],
            stderr=subprocess.DEVNULL,
            text=True,
        ).strip()
    except Exception:
        return "unknown"

now = datetime.now(timezone.utc)
manifest = {
    "schema": 2,
    "project": os.environ["APP_PROJECT"],
    "environment": os.environ["DEPLOY_ENV"],
    "created_at": now.isoformat(),
    "created_epoch": int(now.timestamp()),
    "dry_run": os.environ.get("BACKUP_DRY_RUN") == "1",
    "env_excluded": True,
    "secrets_source": "vault/portainer",
    "encryption": {
        "cipher": os.environ["BACKUP_ENCRYPTION_CIPHER"],
        "kdf": "pbkdf2",
        "iterations": int(os.environ["BACKUP_KDF_ITERATIONS"]),
        "hmac": "sha256",
    },
    "rpo_hours_limit": float(os.environ["BACKUP_RPO_HOURS"]),
    "rto_hours_limit": float(os.environ["BACKUP_RTO_HOURS"]),
    "git": {
        "commit": git_value(["rev-parse", "HEAD"]),
        "version": git_value(["describe", "--always", "--dirty"]),
    },
    "contents": {
        "database": checksum(os.environ.get("DB_ARTIFACT", "")),
        "storage_app": checksum(os.environ.get("STORAGE_ARTIFACT", "")),
        "env": None,
    },
}

manifest_bytes = (json.dumps(manifest, indent=2, ensure_ascii=False) + "\n").encode("utf-8")
(work_dir / "manifest.json").write_bytes(manifest_bytes)
mac = hmac.new(os.environ["HMAC_KEY"].encode("utf-8"), manifest_bytes, hashlib.sha256).hexdigest()
(work_dir / "manifest.json.hmac").write_text(mac + "\n")
PY

# ---------------------------------------------------------------------------
# Empacota e cifra. Falha de cifra interrompe o backup.
# ---------------------------------------------------------------------------
tar_entries=("$db_artifact")
if [[ -n "$storage_artifact" ]]; then
    tar_entries+=("$storage_artifact")
fi
tar_entries+=("manifest.json" "manifest.json.hmac")

if ! tar -czf "$plain_tar" -C "$work_dir" "${tar_entries[@]}"; then
    fail "empacotamento falhou."
fi

if ! openssl enc -"$BACKUP_ENCRYPTION_CIPHER" -salt -pbkdf2 \
    -iter "$BACKUP_KDF_ITERATIONS" \
    -pass env:BACKUP_ENCRYPTION_KEY \
    -in "$plain_tar" -out "$package_path"; then
    rm -f "$package_path"
    fail "cifra do pacote falhou; backup interrompido."
fi
rm -f "$plain_tar"

[[ -s "$package_path" ]] || fail "pacote cifrado vazio; backup interrompido."

cat > "$meta_path" <<EOF
{
  "schema": 1,
  "cipher": "${BACKUP_ENCRYPTION_CIPHER}",
  "kdf": "pbkdf2",
  "iterations": ${BACKUP_KDF_ITERATIONS},
  "hmac": "sha256",
  "created_at": "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
}
EOF

(
    cd "$BACKUP_DIR"
    sha256sum "$package_name" > "${package_name}.sha256"
)

# ---------------------------------------------------------------------------
# Envio offsite. Destino configurado que falha interrompe o backup.
# ---------------------------------------------------------------------------
upload_offsite() {
    local dest="$1"
    local target_name
    target_name="$(basename "$package_path")"

    if [[ "$dest" == rclone:* ]]; then
        local remote="${dest#rclone:}"
        remote="${remote%/}"
        echo "[backup-full] enviando offsite via rclone: ${remote}"
        rclone copyto "$package_path" "${remote}/${target_name}" || fail "envio offsite (rclone) falhou."
        rclone copyto "$checksum_path" "${remote}/${target_name}.sha256" || fail "envio offsite do checksum falhou."
        rclone copyto "$meta_path" "${remote}/${target_name}.meta.json" || fail "envio offsite do metadado falhou."
    else
        echo "[backup-full] enviando offsite para diretório: ${dest}"
        mkdir -p "$dest" || fail "destino offsite inacessível: ${dest}"
        cp "$package_path" "$checksum_path" "$meta_path" "$dest/" || fail "cópia offsite falhou."
        (cd "$dest" && sha256sum -c "${target_name}.sha256") >/dev/null || fail "checksum offsite divergente."
    fi
    echo "[backup-full] offsite OK: ${dest}"
}

if [[ -n "$BACKUP_OFFSITE_DEST" ]]; then
    upload_offsite "$BACKUP_OFFSITE_DEST"
fi

chmod 600 "$package_path" "$checksum_path" "$meta_path" 2>/dev/null || true

trap - EXIT
cleanup

echo "[backup-full] manifest HMAC: manifest.json.hmac (dentro do pacote cifrado)"
echo "[backup-full] checksum: ${checksum_path}"
echo "[backup-full] OK: ${package_path}"

if [[ "$BACKUP_RETENTION_DAYS" =~ ^[0-9]+$ ]] && (( BACKUP_RETENTION_DAYS > 0 )); then
    echo "[backup-full] aplicando retenção de ${BACKUP_RETENTION_DAYS} dias..."
    find "$BACKUP_DIR" -maxdepth 1 -type f \
        \( -name "${APP_PROJECT}-${DEPLOY_ENV}-*.tar.gz.enc" \
           -o -name "${APP_PROJECT}-${DEPLOY_ENV}-*.tar.gz.enc.sha256" \
           -o -name "${APP_PROJECT}-${DEPLOY_ENV}-*.tar.gz.enc.meta.json" \) \
        -mtime +"$BACKUP_RETENTION_DAYS" -delete
    find "$BACKUP_DIR" -maxdepth 1 -type d -name "${APP_PROJECT}-${DEPLOY_ENV}-*" \
        -mtime +"$BACKUP_RETENTION_DAYS" -exec rm -rf {} +
fi

echo "[backup-full] concluído."
