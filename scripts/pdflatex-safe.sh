#!/usr/bin/env bash
# Wrapper de pdflatex usado pelo LaraTeX.
#
# -no-shell-escape impede \write18. openin_any/openout_any=p restringem a
# leitura/escrita ao diretório de trabalho e ao TEXMF. Como o LaraTeX chama o
# binário com caminho absoluto e -output-directory absoluto, o wrapper entra no
# diretório do .tex e passa o nome relativo, mantendo o modo paranoid.
set -Eeuo pipefail

export openin_any="${openin_any:-p}"
export openout_any="${openout_any:-p}"

args=("$@")
last_index=$((${#args[@]} - 1))
output_dir_index=-1

for i in "${!args[@]}"; do
    if [[ "${args[$i]}" == "-output-directory" ]]; then
        output_dir_index=$((i + 1))
    fi
done

if (( last_index >= 0 )); then
    tex_file="${args[$last_index]}"

    if [[ "$tex_file" == /* && -f "$tex_file" ]]; then
        tex_dir="$(dirname "$tex_file")"
        tex_base="$(basename "$tex_file")"

        if (( output_dir_index >= 0 )) && [[ "${args[$output_dir_index]}" == "$tex_dir" ]]; then
            args[$output_dir_index]="."
        fi

        args[$last_index]="$tex_base"
        cd "$tex_dir"
    fi
fi

exec /usr/bin/pdflatex \
    -no-shell-escape \
    -interaction=nonstopmode \
    -halt-on-error \
    "${args[@]}"
