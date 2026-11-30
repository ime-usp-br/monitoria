#!/usr/bin/env bash
# CTN-019 — Integridade do backup e ausência de segredo no pacote.
#
# Valida, sem banco real, que o backup completo:
#   - gera pacote cifrado com chave fora do host;
#   - grava manifest com HMAC-SHA256;
#   - não inclui `.env`/`env.backup` no pacote;
#   - envia offsite e interrompe quando a cifra ou o offsite falham;
#   - permite restore verificado (dry-run e files-only) do pacote cifrado.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

fail() {
    echo "ERRO: $*" >&2
    exit 1
}

mkdir -p "$TMP/root/storage/app" "$TMP/offsite"
printf '%%PDF-1.4\n%% teste de restore\n' > "$TMP/root/storage/app/test.pdf"
printf 'SUPER_SECRET=nao_deve_aparecer\nAPP_ENV=local\n' > "$TMP/root/.env"

BACKUP_ENCRYPTION_KEY="ctn019-enc-$(openssl rand -hex 16)"
BACKUP_HMAC_KEY="ctn019-hmac-$(openssl rand -hex 16)"
export BACKUP_ENCRYPTION_KEY BACKUP_HMAC_KEY

common_env=(
    "APP_ROOT=$TMP/root"
    "BACKUP_DIR=$TMP/backups"
    "BACKUP_OFFSITE_DEST=$TMP/offsite"
    "DEPLOY_ENV=dev"
    "BACKUP_RETENTION_DAYS=0"
)

output="$(
    env "${common_env[@]}" BACKUP_DRY_RUN=1 bash "$ROOT/scripts/backup-full.sh" 2>&1
)"

if printf '%s' "$output" | grep -q 'SUPER_SECRET'; then
    fail "conteúdo do .env foi impresso no log do backup."
fi

pkg="$(find "$TMP/backups" -maxdepth 1 -type f -name 'monitoria-dev-*.tar.gz.enc' | head -n 1)"
[[ -n "$pkg" ]] || fail "pacote cifrado .tar.gz.enc não criado."
[[ -f "${pkg}.sha256" ]] || fail "checksum externo do pacote ausente."
[[ -f "${pkg}.meta.json" ]] || fail "metadado de cifra ausente."
[[ -f "$TMP/offsite/$(basename "$pkg")" ]] || fail "pacote não enviado ao destino offsite."
[[ -f "$TMP/offsite/$(basename "$pkg").sha256" ]] || fail "checksum não enviado ao destino offsite."

# O pacote em claro no mesmo volume é proibido.
if find "$TMP/backups" -maxdepth 1 -type f -name '*.tar.gz' | grep -q .; then
    fail "backup em claro permaneceu no volume (deveria ser apenas cifrado)."
fi

# Decifra para inspecionar o conteúdo e validar HMAC.
plain_tar="$TMP/package.tar.gz"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 \
    -pass env:BACKUP_ENCRYPTION_KEY -in "$pkg" -out "$plain_tar"
tar -tzf "$plain_tar" > "$TMP/list.txt"

grep -qx 'manifest.json' "$TMP/list.txt" || fail "manifest.json ausente no pacote."
grep -qx 'manifest.json.hmac' "$TMP/list.txt" || fail "manifest.json.hmac ausente no pacote."
grep -qx 'storage-app.tar.gz' "$TMP/list.txt" || fail "storage-app.tar.gz ausente no pacote."
if grep -qE '(^|/)(\.env|env\.backup)$' "$TMP/list.txt"; then
    fail "pacote contém .env/env.backup (segredo embarcado)."
fi

mkdir -p "$TMP/inspect"
tar -xzf "$plain_tar" -C "$TMP/inspect"
grep -q '"sha256"' "$TMP/inspect/manifest.json" || fail "manifest sem SHA-256."
grep -q '"dry_run": true' "$TMP/inspect/manifest.json" || fail "manifest sem marca dry_run."
grep -q '"env_excluded": true' "$TMP/inspect/manifest.json" || fail "manifest não declara exclusão do .env."

BACKUP_DIR="$TMP/inspect" HMAC_KEY="$BACKUP_HMAC_KEY" python3 - <<'PY' || fail "HMAC do manifest inválido."
import hashlib
import hmac
import os
from pathlib import Path

root = Path(os.environ["BACKUP_DIR"])
manifest = (root / "manifest.json").read_bytes()
expected = hmac.new(os.environ["HMAC_KEY"].encode(), manifest, hashlib.sha256).hexdigest()
actual = (root / "manifest.json.hmac").read_text().strip()
raise SystemExit(0 if hmac.compare_digest(expected, actual) else 1)
PY

# Restore dry-run valida HMAC + checksums sem escrever.
dry_output="$(
    env "${common_env[@]}" RESTORE_DRY_RUN=1 bash "$ROOT/scripts/restore-full.sh" \
        --target "$TMP/restore-dry" "$pkg" 2>&1
)"
printf '%s' "$dry_output" | grep -q 'HMAC do manifest validado' || fail "restore não validou o HMAC."
printf '%s' "$dry_output" | grep -q 'dry-run: HMAC e checksums válidos' || fail "restore dry-run não concluiu."

# Restore files-only extrai storage e não restaura .env.
env "${common_env[@]}" RESTORE_CONFIRM=yes bash "$ROOT/scripts/restore-full.sh" \
    --files-only --target "$TMP/restore" "$pkg" >/dev/null

[[ -f "$TMP/restore/storage/app/test.pdf" ]] || fail "PDF não restaurado."
head -c 4 "$TMP/restore/storage/app/test.pdf" | grep -q '%PDF' || fail "PDF restaurado inválido."
[[ ! -f "$TMP/restore/.env" ]] || fail "restore gravou .env a partir do pacote."

# Pacote adulterado deve falhar antes de qualquer escrita.
cp "$pkg" "$TMP/tampered.tar.gz.enc"
cp "${pkg}.meta.json" "$TMP/tampered.tar.gz.enc.meta.json"
printf '\nadulterado\n' >> "$TMP/tampered.tar.gz.enc"
if env "${common_env[@]}" RESTORE_DRY_RUN=1 bash "$ROOT/scripts/restore-full.sh" \
    --target "$TMP/restore-bad" "$TMP/tampered.tar.gz.enc" >/dev/null 2>&1; then
    fail "restore aceitou pacote adulterado."
fi

# Cifra sem chave deve interromper o backup (fail-closed).
if env -u BACKUP_ENCRYPTION_KEY -u BACKUP_ENCRYPTION_KEY_FILE \
    "${common_env[@]}" BACKUP_DRY_RUN=1 bash "$ROOT/scripts/backup-full.sh" >/dev/null 2>&1; then
    fail "backup prosseguiu sem chave de cifra."
fi

# Cifra inválida deve interromper o backup (fail-closed).
if env "${common_env[@]}" BACKUP_DRY_RUN=1 BACKUP_ENCRYPTION_CIPHER=cipher-invalido \
    bash "$ROOT/scripts/backup-full.sh" >/dev/null 2>&1; then
    fail "backup prosseguiu com cifra inválida."
fi

# Falha de offsite deve interromper o backup.
touch "$TMP/not-a-dir"
if env "${common_env[@]}" BACKUP_DRY_RUN=1 BACKUP_OFFSITE_DEST="$TMP/not-a-dir" \
    bash "$ROOT/scripts/backup-full.sh" >/dev/null 2>&1; then
    fail "backup prosseguiu com destino offsite inválido."
fi

# FIS-003 — Offsite obrigatório em produção sem destino deve interromper o
# backup e não gerar pacote algum.
prod_backups="$TMP/prod-backups"
if env "${common_env[@]}" DEPLOY_ENV=prod BACKUP_DIR="$prod_backups" \
    BACKUP_OFFSITE_DEST= BACKUP_DRY_RUN=1 \
    bash "$ROOT/scripts/backup-full.sh" >/dev/null 2>&1; then
    fail "backup prosseguiu em produção sem destino offsite."
fi
if find "$prod_backups" -maxdepth 1 -type f -name '*.tar.gz.enc' 2>/dev/null | grep -q .; then
    fail "pacote foi gerado mesmo com offsite ausente em produção."
fi

# FIS-002 — Caminho preferencial documentado: chaves SOMENTE em arquivo, com
# BACKUP_ENCRYPTION_KEY/BACKUP_HMAC_KEY ausentes do ambiente (host/cofre).
key_dir="$TMP/keys"
mkdir -p "$key_dir" "$TMP/offsite-file"
printf '%s' "$BACKUP_ENCRYPTION_KEY" > "$key_dir/enc.key"
printf '%s' "$BACKUP_HMAC_KEY" > "$key_dir/hmac.key"
file_env=(
    "APP_ROOT=$TMP/root"
    "BACKUP_DIR=$TMP/backups-file"
    "BACKUP_OFFSITE_DEST=$TMP/offsite-file"
    "DEPLOY_ENV=dev"
    "BACKUP_RETENTION_DAYS=0"
    "BACKUP_ENCRYPTION_KEY_FILE=$key_dir/enc.key"
    "BACKUP_HMAC_KEY_FILE=$key_dir/hmac.key"
)

if ! file_output="$(env -u BACKUP_ENCRYPTION_KEY -u BACKUP_HMAC_KEY \
    "${file_env[@]}" BACKUP_DRY_RUN=1 bash "$ROOT/scripts/backup-full.sh" 2>&1)"; then
    printf '%s\n' "$file_output" >&2
    fail "backup com chaves somente em arquivo falhou (FIS-002)."
fi
file_pkg="$(find "$TMP/backups-file" -maxdepth 1 -type f -name 'monitoria-dev-*.tar.gz.enc' | head -n 1)"
[[ -n "$file_pkg" ]] || fail "pacote cifrado não criado com chaves em arquivo."

if ! file_restore="$(env -u BACKUP_ENCRYPTION_KEY -u BACKUP_HMAC_KEY \
    "${file_env[@]}" RESTORE_DRY_RUN=1 \
    bash "$ROOT/scripts/restore-full.sh" --target "$TMP/restore-file" "$file_pkg" 2>&1)"; then
    printf '%s\n' "$file_restore" >&2
    fail "restore com chaves somente em arquivo falhou (FIS-002)."
fi
printf '%s' "$file_restore" | grep -q 'HMAC do manifest validado' \
    || fail "restore via arquivo de chave não validou o HMAC."
printf '%s' "$file_restore" | grep -q 'dry-run: HMAC e checksums válidos' \
    || fail "restore via arquivo de chave não concluiu."

echo "OK: backup-full/restore-full cifrados, com HMAC, offsite e sem .env."
