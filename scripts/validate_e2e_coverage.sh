#!/usr/bin/env bash
# Valida a matriz E2E: 243 CEN-*, todos implemented, e cada nodeid executável.
#
# Modos:
#   (padrão)             valida a rastreabilidade estática da matriz.
#   --executed           exige que cada nodeid E2E seja de fato coletado pelo
#                        pytest (executado após o build da imagem E2E no CI).
#   --junit <arquivo>    valida a coleta JUnit do PHPUnit: cada nodeid PHPUnit
#                        mapeado na matriz deve ter sido executado e não pode
#                        estar marcado como skipped.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
coverage="$root/e2e/coverage.yaml"
errors=0
executed=0
junit=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --executed)
      executed=1
      shift
      ;;
    --junit)
      junit="${2:?--junit exige um caminho de arquivo}"
      shift 2
      ;;
    *)
      echo "Uso: $0 [--executed] [--junit <arquivo.xml>]" >&2
      exit 2
      ;;
  esac
done

if [[ ! -f "$coverage" ]]; then
  echo "coverage.yaml não encontrado: $coverage" >&2
  exit 1
fi

total="$(grep -c '^  - cen: CEN-' "$coverage" || true)"
legacy="$(grep -c '^  - cen: CEN-UI-LEGACY-' "$coverage" || true)"
core=$((total - legacy))
legacy_nodeids="$(awk '/^  - cen: / { cen=$3 } /^    nodeid: "/ { if (cen ~ /^CEN-UI-LEGACY-/) print cen }' "$coverage" | wc -l)"
implemented="$(grep -c '^    status: implemented$' "$coverage" || true)"
planned="$(grep -c '^    status: planned$' "$coverage" || true)"

echo "CENs: $core; UI legada: $legacy (nodeids: $legacy_nodeids); implemented: $implemented; planned: $planned"
if [[ "$core" -ne 243 ]]; then
  echo "ERRO: esperados 243 CENs, encontrados $core" >&2
  errors=$((errors + 1))
fi
if [[ "$legacy" -ne 10 ]]; then
  echo "ERRO: esperados 10 CEN-UI-LEGACY, encontrados $legacy" >&2
  errors=$((errors + 1))
fi
if [[ "$legacy_nodeids" -ne 10 ]]; then
  echo "ERRO: esperados 10 nodeids de CEN-UI-LEGACY, encontrados $legacy_nodeids" >&2
  errors=$((errors + 1))
fi
if [[ "$planned" -ne 0 ]]; then
  echo "ERRO: há $planned cenário(s) ainda como planned" >&2
  errors=$((errors + 1))
fi

pairs="$(mktemp)"
trap 'rm -f "$pairs"' EXIT

awk '
  /^  - cen: / { cen=$3 }
  /^    nodeid: "/ {
    line=$0
    sub(/^    nodeid: "/, "", line)
    sub(/"$/, "", line)
    print cen "\t" line
  }
' "$coverage" > "$pairs"

while IFS=$'\t' read -r cen nodeid; do
  id="${nodeid%\[chromium\]}"
  file="${id%%::*}"
  test="${id#*::}"

  if [[ ! -f "$root/$file" && ! -f "$root/e2e/$file" ]]; then
    echo "ERRO: $cen aponta para arquivo inexistente: $file" >&2
    errors=$((errors + 1))
    continue
  fi

  # Nome exato do teste, com fronteira de identificador. O casamento por
  # prefixo (`function test_x`) aceitava `test_x_outro` como se fosse o
  # teste mapeado no inventário.
  if [[ "$file" == tests/Feature/* || "$file" == tests/Unit/* ]]; then
    path="$root/$file"
    pattern="function[[:space:]]+${test}[[:space:]]*\\("
  else
    path="$root/e2e/$file"
    pattern="def[[:space:]]+${test}[[:space:]]*\\("
  fi

  if ! grep -Eq "$pattern" "$path"; then
    echo "ERRO: $cen aponta para teste inexistente: $file::$test" >&2
    errors=$((errors + 1))
  fi
done < "$pairs"

# Coleta real do pytest: prova que o nodeid é executável, não apenas nomeado.
if [[ "$executed" -eq 1 ]]; then
  collected="$(mktemp)"
  trap 'rm -f "$pairs" "$collected"' EXIT

  manifest="$root/e2e/artifacts/seed.json"

  if python3 -c 'import pytest' >/dev/null 2>&1; then
    ( cd "$root/e2e" && PYTHONDONTWRITEBYTECODE=1 \
        E2E_MANIFEST="$manifest" python3 -m pytest \
        --collect-only -q -p no:cacheprovider tests ) > "$collected" 2>/dev/null || {
      echo "ERRO: pytest não conseguiu coletar a suíte E2E" >&2
      errors=$((errors + 1))
    }
  elif docker image inspect monitoria_e2e-e2e:latest >/dev/null 2>&1; then
    docker run --rm \
      -e PYTHONDONTWRITEBYTECODE=1 \
      -e E2E_MANIFEST=/e2e-artifacts/seed.json \
      -v "$root/e2e:/e2e:ro" \
      -v "$root/e2e/artifacts:/e2e-artifacts:ro" \
      -w /e2e \
      monitoria_e2e-e2e:latest pytest --collect-only -q -p no:cacheprovider tests \
      > "$collected" 2>/dev/null || {
      echo "ERRO: pytest não conseguiu coletar a suíte E2E" >&2
      errors=$((errors + 1))
    }
  else
    echo "ERRO: pytest indisponível para validar a execução da matriz E2E" >&2
    errors=$((errors + 1))
  fi

  if [[ -s "$collected" ]]; then
    missing="$(python3 - "$pairs" "$collected" <<'PY'
import sys
pairs_path, collected_path = sys.argv[1], sys.argv[2]
collected = set()
for line in open(collected_path, encoding="utf-8"):
    node = line.strip()
    if "::" not in node:
        continue
    node = node.split(" ")[0]
    collected.add(node.replace("[chromium]", ""))
missing = []
for line in open(pairs_path, encoding="utf-8"):
    cen, node = line.rstrip("\n").split("\t", 1)
    file = node.split("::", 1)[0]
    if file.startswith("tests/Feature/"):
        continue
    if node.replace("[chromium]", "") not in collected:
        missing.append(f"{cen}\t{node}")
print("\n".join(missing))
PY
)"
    if [[ -n "$missing" ]]; then
      while IFS=$'\t' read -r cen nodeid; do
        echo "ERRO: $cen não foi coletado pelo pytest: $nodeid" >&2
        errors=$((errors + 1))
      done <<< "$missing"
    fi
  fi
fi

# Coleta JUnit do PHPUnit: prova execução e proíbe skip no que a matriz cobre.
if [[ -n "$junit" ]]; then
  if [[ ! -s "$junit" ]]; then
    echo "ERRO: relatório JUnit ausente ou vazio: $junit" >&2
    errors=$((errors + 1))
  else
    if ! python3 - "$junit" "$pairs" <<'PY'
import sys
import xml.etree.ElementTree as ET

junit_path, pairs_path = sys.argv[1], sys.argv[2]
try:
    root = ET.parse(junit_path).getroot()
except ET.ParseError as exc:
    print(f"ERRO: JUnit inválido: {exc}", file=sys.stderr)
    sys.exit(1)

cases = root.findall(".//testcase")
if not cases:
    print("ERRO: JUnit não contém testcases executados", file=sys.stderr)
    sys.exit(1)

by_class = {}
skipped = []
for case in cases:
    classname = case.get("class", "") or case.get("classname", "").replace(".", "\\")
    name = case.get("name", "")
    by_class.setdefault(classname, set()).add(name)
    if case.find("skipped") is not None:
        skipped.append(f"{classname}::{name}")

if skipped:
    for item in skipped:
        print(f"ERRO: teste marcado como skipped no JUnit: {item}", file=sys.stderr)
    sys.exit(1)

missing = []
for line in open(pairs_path, encoding="utf-8"):
    cen, node = line.rstrip("\n").split("\t", 1)
    file = node.split("::", 1)[0]
    if not (file.startswith("tests/Feature/") or file.startswith("tests/Unit/")):
        continue
    method = node.split("::", 1)[1]
    expected = "Tests\\" + file[len("tests/"):-4].replace("/", "\\")
    names = by_class.get(expected, set())
    if not any(name == method or name.startswith(method + " ") for name in names):
        missing.append(f"{cen}\t{node}")

if missing:
    for item in missing:
        print(f"ERRO: nodeid PHPUnit não executado no JUnit: {item}", file=sys.stderr)
    sys.exit(1)

print(f"OK: {len(cases)} testcases no JUnit, nenhum skipped.")
PY
    then
      errors=$((errors + 1))
    fi
  fi
fi

if [[ "$errors" -ne 0 ]]; then
  echo "FALHA: $errors problema(s) de rastreabilidade" >&2
  exit 1
fi

echo "OK: 243 CENs com nodeids executáveis."
