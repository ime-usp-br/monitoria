#!/bin/sh
# Valida o endpoint real de saúde da aplicação.
#
# Uso:
#   sh scripts/healthcheck.sh
#   sh scripts/healthcheck.sh --deep           # banco, fila, storage e scheduler
#   WEB_PORT=8080 HEALTHCHECK_PATH=/up sh scripts/healthcheck.sh
#
# Pode ser executado no container web ou em qualquer host que consiga alcançar
# a aplicação. Não publica porta e não usa credenciais.

set -eu

DEEP=0
for arg in "$@"; do
    case "$arg" in
        --deep) DEEP=1 ;;
        *) echo "ERRO: opção desconhecida: $arg" >&2; exit 2 ;;
    esac
done

WEB_PORT="${WEB_PORT:-8080}"
HEALTHCHECK_PATH="${HEALTHCHECK_PATH:-/up}"
APPSERVER_URL="${HEALTHCHECK_URL:-http://127.0.0.1:${WEB_PORT}${HEALTHCHECK_PATH}}"

if command -v wget >/dev/null 2>&1; then
    if wget -qO- "$APPSERVER_URL" >/dev/null 2>&1; then
        echo "OK: $APPSERVER_URL respondeu."
    else
        echo "ERRO: healthcheck falhou em $APPSERVER_URL." >&2
        exit 1
    fi
elif command -v curl >/dev/null 2>&1; then
    if curl -fsS --max-time 5 "$APPSERVER_URL" >/dev/null; then
        echo "OK: $APPSERVER_URL respondeu."
    else
        echo "ERRO: healthcheck falhou em $APPSERVER_URL." >&2
        exit 1
    fi
else
    echo "ERRO: nem wget nem curl estão disponíveis para o healthcheck." >&2
    exit 2
fi

if [ "$DEEP" = "1" ]; then
    APP_ROOT="${APP_ROOT:-$(pwd)}"

    if ! command -v php >/dev/null 2>&1 || [ ! -f "$APP_ROOT/artisan" ]; then
        echo "ERRO: --deep exige PHP e artisan (execute no container app)." >&2
        exit 1
    fi

    (cd "$APP_ROOT" && php artisan monitoria:health --deep)
fi
