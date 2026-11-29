#!/usr/bin/env bash
# Teste de integração do backup/restore completos, sem banco real.
#
# Usa BACKUP_DRY_RUN=1 e RESTORE_FILES_ONLY=1 em diretórios temporários.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$TMP/root/storage/app"
printf '%%PDF-1.4\n%% teste de restore\n' > "$TMP/root/storage/app/test.pdf"
printf 'SUPER_SECRET=nao_deve_aparecer\nAPP_ENV=local\n' > "$TMP/root/.env"

output="$(
    BACKUP_DRY_RUN=1 \
    APP_ROOT="$TMP/root" \
    BACKUP_DIR="$TMP/backups" \
    DEPLOY_ENV=dev \
    BACKUP_RETENTION_DAYS=0 \
    bash "$ROOT/scripts/backup-full.sh" 2>&1
)"

if printf '%s' "$output" | grep -q 'SUPER_SECRET'; then
    echo "ERRO: conteúdo do .env foi impresso no log do backup." >&2
    exit 1
fi

full="$(find "$TMP/backups" -maxdepth 1 -type d -name 'monitoria-dev-*' | head -n 1)"
[[ -n "$full" ]] || { echo "ERRO: diretório de backup não criado." >&2; exit 1; }
[[ -f "$full/manifest.json" ]] || { echo "ERRO: manifest.json ausente." >&2; exit 1; }
[[ -f "$full/storage-app.tar.gz" ]] || { echo "ERRO: storage-app.tar.gz ausente." >&2; exit 1; }
[[ -f "$full/env.backup" ]] || { echo "ERRO: env.backup ausente." >&2; exit 1; }

grep -q '"sha256"' "$full/manifest.json" || { echo "ERRO: manifest sem SHA-256." >&2; exit 1; }
grep -q '"dry_run": true' "$full/manifest.json" || { echo "ERRO: manifest sem marca dry_run." >&2; exit 1; }

dry_output="$(RESTORE_DRY_RUN=1 bash "$ROOT/scripts/restore-full.sh" --target "$TMP/restore-dry" "$full" 2>&1)"
printf '%s' "$dry_output" | grep -q 'dry-run: checksums válidos'

RESTORE_CONFIRM=yes bash "$ROOT/scripts/restore-full.sh" --files-only --target "$TMP/restore" "$full" >/dev/null

[[ -f "$TMP/restore/storage/app/test.pdf" ]] || { echo "ERRO: PDF não restaurado." >&2; exit 1; }
head -c 4 "$TMP/restore/storage/app/test.pdf" | grep -q '%PDF' || { echo "ERRO: PDF restaurado inválido." >&2; exit 1; }
grep -q 'SUPER_SECRET=nao_deve_aparecer' "$TMP/restore/.env" || { echo "ERRO: .env não restaurado." >&2; exit 1; }

# Checksum adulterado deve falhar antes de qualquer restauração.
printf '\nadulterado\n' >> "$full/storage-app.tar.gz"
if RESTORE_DRY_RUN=1 bash "$ROOT/scripts/restore-full.sh" --target "$TMP/restore-bad" "$full" >/dev/null 2>&1; then
    echo "ERRO: restore aceitou checksum inválido." >&2
    exit 1
fi

echo "OK: backup-full/restore-full validados em diretório temporário."
