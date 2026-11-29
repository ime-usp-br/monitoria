#!/bin/sh
# Valida liveness e readiness reais da aplicação.
#
# - Liveness (`/up`): nginx + php-fpm + bootstrap do Laravel.
# - Readiness (`/ready`): banco e fila respondendo; `/up` NÃO prova prontidão.
# - `--deep`: além dos endpoints, executa `monitoria:health` (exige PHP/artisan).
#
# O Host enviado é o host permitido por `TrustHosts` (APP_URL ou
# HEALTHCHECK_HOST). Sem ele, o healthcheck interno é rejeitado em produção.
#
# Uso:
#   sh scripts/healthcheck.sh                 # liveness + readiness
#   sh scripts/healthcheck.sh --liveness      # apenas /up
#   sh scripts/healthcheck.sh --readiness     # apenas /ready
#   sh scripts/healthcheck.sh --deep          # endpoints + artisan
#   WEB_PORT=8080 HEALTHCHECK_HOST=app.example sh scripts/healthcheck.sh
#
# Pode ser executado no container web ou em qualquer host que consiga alcançar
# a aplicação. Não publica porta e não usa credenciais.

set -eu

MODE="all"
for arg in "$@"; do
    case "$arg" in
        --deep) MODE="deep" ;;
        --liveness) MODE="liveness" ;;
        --readiness) MODE="readiness" ;;
        *) echo "ERRO: opção desconhecida: $arg" >&2; exit 2 ;;
    esac
done

WEB_PORT="${WEB_PORT:-8080}"
LIVENESS_PATH="${HEALTHCHECK_PATH:-/up}"
READINESS_PATH="${READINESS_PATH:-/ready}"
BASE_URL="${HEALTHCHECK_BASE_URL:-http://127.0.0.1:${WEB_PORT}}"
LIVENESS_URL="${HEALTHCHECK_URL:-${BASE_URL}${LIVENESS_PATH}}"
READINESS_URL="${READINESS_URL:-${BASE_URL}${READINESS_PATH}}"

# Host permitido pelo middleware TrustHosts. Deriva de HEALTHCHECK_HOST ou
# APP_URL; em último caso usa localhost (aceito apenas fora de produção).
HEALTHCHECK_HOST="${HEALTHCHECK_HOST:-}"
if [ -z "$HEALTHCHECK_HOST" ] && [ -n "${APP_URL:-}" ]; then
    HEALTHCHECK_HOST="${APP_URL#*://}"
    HEALTHCHECK_HOST="${HEALTHCHECK_HOST%%/*}"
    HEALTHCHECK_HOST="${HEALTHCHECK_HOST%%:*}"
fi
HEALTHCHECK_HOST="${HEALTHCHECK_HOST:-localhost}"

request() {
    url="$1"
    if command -v wget >/dev/null 2>&1; then
        wget -qO- --header "Host: ${HEALTHCHECK_HOST}" -T 5 "$url" >/dev/null 2>&1
    elif command -v curl >/dev/null 2>&1; then
        curl -fsS --max-time 5 -H "Host: ${HEALTHCHECK_HOST}" "$url" >/dev/null
    else
        echo "ERRO: nem wget nem curl estão disponíveis para o healthcheck." >&2
        return 2
    fi
}

check_liveness() {
    if request "$LIVENESS_URL"; then
        echo "OK: liveness $LIVENESS_URL (Host: ${HEALTHCHECK_HOST})."
    else
        echo "ERRO: liveness falhou em $LIVENESS_URL (Host: ${HEALTHCHECK_HOST})." >&2
        exit 1
    fi
}

check_readiness() {
    if request "$READINESS_URL"; then
        echo "OK: readiness $READINESS_URL (Host: ${HEALTHCHECK_HOST})."
    else
        echo "ERRO: readiness falhou em $READINESS_URL (banco ou fila indisponível)." >&2
        exit 1
    fi
}

case "$MODE" in
    liveness) check_liveness ;;
    readiness) check_readiness ;;
    all)
        check_liveness
        check_readiness
        ;;
    deep)
        check_liveness
        check_readiness
        APP_ROOT="${APP_ROOT:-$(pwd)}"

        if ! command -v php >/dev/null 2>&1 || [ ! -f "$APP_ROOT/artisan" ]; then
            echo "ERRO: --deep exige PHP e artisan (execute no container app)." >&2
            exit 1
        fi

        (cd "$APP_ROOT" && php artisan monitoria:health)
        ;;
esac
