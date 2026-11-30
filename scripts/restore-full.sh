#!/usr/bin/env bash
# Restore verificado de um backup completo cifrado (banco + storage/app).
#
# Política RGN-014 / DOS-013:
#   - aceita o pacote cifrado `<projeto>-<env>-<timestamp>.tar.gz.enc`;
#   - decifra com a chave do cofre/Portainer (nunca embutida no pacote);
#   - valida o HMAC do manifest e todos os SHA-256 antes de escrever;
#   - NÃO restaura `.env`: os segredos vêm do cofre/Portainer.
#
# Uso:
#   ./scripts/restore-full.sh backups/monitoria-prod-20260101-120000.tar.gz.enc
#   RESTORE_DRY_RUN=1 ./scripts/restore-full.sh --target /tmp/restore <pacote>
#   ./scripts/restore-full.sh --files-only --target /tmp/restore <pacote>
#   DEPLOY_ENV=prod ./scripts/restore-full.sh --confirm-prod <pacote>
#
# Valida HMAC/SHA-256 antes de qualquer escrita. Em produção exige
# RESTORE_CONFIRM=yes (ou terminal interativo) e --confirm-prod.

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="${APP_ROOT:-$(cd "$SCRIPT_DIR/.." && pwd)}"
DEPLOY_ENV="${DEPLOY_ENV:-dev}"
RESTORE_DRY_RUN="${RESTORE_DRY_RUN:-0}"
FILES_ONLY="${RESTORE_FILES_ONLY:-0}"
BACKUP_ENCRYPTION_CIPHER="${BACKUP_ENCRYPTION_CIPHER:-aes-256-cbc}"
BACKUP_KDF_ITERATIONS="${BACKUP_KDF_ITERATIONS:-200000}"
PROD_CONFIRM=false
TARGET_ROOT="$APP_ROOT"
BACKUP_INPUT=""
WORK_DIR=""
BACKUP_DIR=""

usage() {
    cat >&2 <<'EOF'
Uso: restore-full.sh [--confirm-prod] [--dry-run] [--files-only] [--target DIR] <pacote.tar.gz.enc|diretório>

Variáveis: APP_ROOT, DEPLOY_ENV, RESTORE_CONFIRM=yes, RESTORE_DRY_RUN=1,
RESTORE_FILES_ONLY=1, BACKUP_ENCRYPTION_KEY(_FILE), BACKUP_HMAC_KEY(_FILE).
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
        *) BACKUP_INPUT="$1"; shift ;;
    esac
done

[[ -n "$BACKUP_INPUT" ]] || usage
[[ -e "$BACKUP_INPUT" ]] || { echo "ERRO: caminho não encontrado: $BACKUP_INPUT" >&2; exit 1; }

command -v python3 >/dev/null 2>&1 || { echo "ERRO: python3 não encontrado." >&2; exit 1; }
command -v tar >/dev/null 2>&1 || { echo "ERRO: tar não encontrado." >&2; exit 1; }
command -v sha256sum >/dev/null 2>&1 || { echo "ERRO: sha256sum não encontrado." >&2; exit 1; }

cleanup() {
    if [[ -n "${WORK_DIR:-}" && -d "$WORK_DIR" ]]; then
        rm -rf "$WORK_DIR"
    fi
}
trap cleanup EXIT

# ---------------------------------------------------------------------------
# Chaves do cofre/Portainer.
# ---------------------------------------------------------------------------
if [[ -n "${BACKUP_ENCRYPTION_KEY_FILE:-}" ]]; then
    [[ -r "$BACKUP_ENCRYPTION_KEY_FILE" ]] || { echo "ERRO: BACKUP_ENCRYPTION_KEY_FILE não é legível." >&2; exit 1; }
    BACKUP_ENCRYPTION_KEY="$(tr -d '\r\n' < "$BACKUP_ENCRYPTION_KEY_FILE")"
fi

if [[ -n "${BACKUP_HMAC_KEY_FILE:-}" ]]; then
    [[ -r "$BACKUP_HMAC_KEY_FILE" ]] || { echo "ERRO: BACKUP_HMAC_KEY_FILE não é legível." >&2; exit 1; }
    BACKUP_HMAC_KEY="$(tr -d '\r\n' < "$BACKUP_HMAC_KEY_FILE")"
fi

# `openssl ... -pass env:` só enxerga variáveis EXPORTADAS. A leitura de arquivo
# (`*_KEY_FILE`, caminho preferencial do cofre/Portainer) precisa ser exportada.
export BACKUP_ENCRYPTION_KEY BACKUP_HMAC_KEY

# ---------------------------------------------------------------------------
# Prepara a árvore de trabalho: diretório legado, .tar.gz ou pacote cifrado.
# ---------------------------------------------------------------------------
extract_tar_safely() {
    local archive="$1" dest="$2"
    if tar -tzf "$archive" | grep -qE '(^/|(^|/)\.\.(/|$))'; then
        echo "ERRO: pacote contém caminho inseguro (absoluto ou ..)." >&2
        exit 1
    fi
    tar -xzf "$archive" --no-same-owner -C "$dest"
}

verify_outer_checksum() {
    local input="$1" checksum="${1}.sha256"
    [[ -f "$checksum" ]] || return 0
    echo "[restore-full] validando checksum externo do pacote..."
    (cd "$(dirname "$input")" && sha256sum -c "$(basename "$checksum")") || {
        echo "ERRO: checksum externo do pacote divergente." >&2
        exit 1
    }
}

if [[ -d "$BACKUP_INPUT" ]]; then
    BACKUP_DIR="$BACKUP_INPUT"
else
    verify_outer_checksum "$BACKUP_INPUT"
    WORK_DIR="$(mktemp -d)"
    case "$BACKUP_INPUT" in
        *.enc)
            [[ -n "${BACKUP_ENCRYPTION_KEY:-}" ]] || {
                echo "ERRO: BACKUP_ENCRYPTION_KEY ausente; impossível decifrar o pacote." >&2
                exit 1
            }
            command -v openssl >/dev/null 2>&1 || { echo "ERRO: openssl não encontrado." >&2; exit 1; }

            cipher="$BACKUP_ENCRYPTION_CIPHER"
            iterations="$BACKUP_KDF_ITERATIONS"
            meta_file="${BACKUP_INPUT%.enc}.meta.json"
            if [[ -f "$meta_file" ]]; then
                cipher="$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1])).get("cipher",""))' "$meta_file")"
                iterations="$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1])).get("iterations",""))' "$meta_file")"
            fi
            [[ -n "$cipher" ]] || cipher="aes-256-cbc"
            [[ -n "$iterations" ]] || iterations="200000"

            plain_tar="${WORK_DIR}/package.tar.gz"
            echo "[restore-full] decifrando pacote (${cipher}, pbkdf2/${iterations})..."
            if ! openssl enc -d -"$cipher" -pbkdf2 -iter "$iterations" \
                -pass env:BACKUP_ENCRYPTION_KEY \
                -in "$BACKUP_INPUT" -out "$plain_tar"; then
                echo "ERRO: decifra falhou; verifique a chave e o pacote." >&2
                exit 1
            fi
            mkdir -p "${WORK_DIR}/extracted"
            extract_tar_safely "$plain_tar" "${WORK_DIR}/extracted"
            rm -f "$plain_tar"
            BACKUP_DIR="${WORK_DIR}/extracted"
            ;;
        *.tar.gz|*.tgz)
            mkdir -p "${WORK_DIR}/extracted"
            extract_tar_safely "$BACKUP_INPUT" "${WORK_DIR}/extracted"
            BACKUP_DIR="${WORK_DIR}/extracted"
            ;;
        *)
            echo "ERRO: formato não suportado (esperado .tar.gz.enc, .tar.gz ou diretório)." >&2
            exit 1
            ;;
    esac
fi

[[ -f "$BACKUP_DIR/manifest.json" ]] || { echo "ERRO: manifest.json ausente em $BACKUP_DIR" >&2; exit 1; }
[[ -f "$BACKUP_DIR/manifest.json.hmac" ]] || { echo "ERRO: manifest.json.hmac ausente; pacote não assinado." >&2; exit 1; }

if [[ -z "${BACKUP_HMAC_KEY:-}" ]]; then
    [[ -n "${BACKUP_ENCRYPTION_KEY:-}" ]] || { echo "ERRO: chave de HMAC/cifra ausente." >&2; exit 1; }
    BACKUP_HMAC_KEY="$(printf '%s' "$BACKUP_ENCRYPTION_KEY" | sha256sum | awk '{print $1}')"
fi

# ---------------------------------------------------------------------------
# HMAC do manifest (antes de qualquer escrita).
# ---------------------------------------------------------------------------
if ! BACKUP_DIR="$BACKUP_DIR" HMAC_KEY="$BACKUP_HMAC_KEY" python3 - <<'PY'
import hashlib
import hmac
import os
import sys
from pathlib import Path

root = Path(os.environ["BACKUP_DIR"])
manifest = (root / "manifest.json").read_bytes()
expected = hmac.new(os.environ["HMAC_KEY"].encode("utf-8"), manifest, hashlib.sha256).hexdigest()
actual = (root / "manifest.json.hmac").read_text().strip()
if not hmac.compare_digest(expected, actual):
    print("ERRO: HMAC do manifest divergente; pacote adulterado ou chave incorreta.", file=sys.stderr)
    sys.exit(1)
print("OK: HMAC do manifest validado")
PY
then
    exit 1
fi

# ---------------------------------------------------------------------------
# Checksums dos artefatos.
# ---------------------------------------------------------------------------
if ! BACKUP_DIR="$BACKUP_DIR" python3 - <<'PY'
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
then
    exit 1
fi

if [[ "$RESTORE_DRY_RUN" == "1" ]]; then
    echo "[restore-full] dry-run: HMAC e checksums válidos; banco, storage e .env não foram alterados."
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
    echo "[restore-full] AVISO: pacote legado contém env.backup; não restaurado. Segredos vêm do cofre/Portainer." >&2
fi
if [[ -f "$TARGET_ROOT/.env" ]]; then
    echo "[restore-full] AVISO: .env existente preservado; o pacote não sobrescreve segredos." >&2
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

echo "[restore-full] concluído. Backup preservado em ${BACKUP_INPUT}."
