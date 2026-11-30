import argparse
import json
import os
import sys

os.environ.setdefault("MPLCONFIGDIR", "/tmp/matplotlib")
os.environ.setdefault("XDG_CACHE_HOME", "/tmp/.cache")
os.makedirs("/tmp/.cache", exist_ok=True)

try:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    import pandas as pd
    import seaborn as sns

    sns.set()

    # Semântica oficial de "monitor eleito" (RGN-010): apenas Ativo e Concluído.
    # As grafias legadas são aceitas durante a transição do schema.
    ELECTED_STATUSES = ["Ativo", "Concluído", "Concluido"]
    PENDING_STATUSES = ["Aguardando Confirmação", "Selecionado"]
    REFUSED_STATUSES = ["Recusado"]
    DEPARTMENTS = ["MAC", "MAE", "MAT", "MAP"]

    def load_payload(data_file):
        """Lê o payload produzido pelo DTO PHP. O script nunca consulta o banco."""
        with open(data_file, "r", encoding="utf-8") as handle:
            payload = json.load(handle)

        if not isinstance(payload, dict) or "school_term" not in payload:
            raise ValueError("Arquivo de dados do relatório inválido.")

        return payload

    def write_summary(output_path, payload):
        """Grava a série oficial usada nos gráficos para verificação e auditoria."""
        school_term = payload.get("school_term") or {}
        current = payload.get("current") or {}
        totals = current.get("totals") or {}
        by_department = current.get("by_department") or {}

        summary = {
            "school_term_id": int(school_term.get("id", 0)),
            "series": {
                "elected": ELECTED_STATUSES,
                "pending": PENDING_STATUSES,
                "refused": REFUSED_STATUSES,
            },
            "totals": {
                "elected": int(totals.get("elected", 0)),
                "pending": int(totals.get("pending", 0)),
                "refused": int(totals.get("refused", 0)),
            },
            "by_department": {
                str(department): {
                    "elected": int(values.get("elected", 0)),
                    "pending": int(values.get("pending", 0)),
                    "refused": int(values.get("refused", 0)),
                }
                for department, values in by_department.items()
            },
        }

        with open(os.path.join(output_path, "monitorias_summary.json"), "w", encoding="utf-8") as handle:
            json.dump(summary, handle, ensure_ascii=False, indent=2)

        return summary

    def write_empty_chart(path):
        fig, ax = plt.subplots(figsize=(10, 7))
        ax.text(0.5, 0.5, "Sem dados", ha="center", va="center", fontsize=24)
        ax.axis("off")
        plt.savefig(path)
        plt.close(fig)

    def semester_label(year, period):
        return str(int(year)) + " " + str(period).split(" ")[0] + " Sem"

    parser = argparse.ArgumentParser(description="Gera os gráficos do relatório semestral.")
    parser.add_argument("school_term_id", type=int, help="Identificador numérico do período letivo.")
    parser.add_argument("--output-dir", required=False, default=None, help="Diretório de saída isolado.")
    parser.add_argument(
        "--data-file",
        required=True,
        help="Arquivo JSON com os dados agregados produzidos pelo DTO PHP.",
    )
    args = parser.parse_args()

    st_id = args.school_term_id
    payload = load_payload(args.data_file)

    if args.output_dir:
        path = os.path.abspath(args.output_dir)
        if ".." in path.split(os.sep):
            raise ValueError("O diretório de saída não pode conter '..'.")
    else:
        path = os.path.join(os.environ.get("BASE_PATH", ""), "storage", "app", "graphs")

    os.makedirs(path, exist_ok=True)
    if not path.endswith(os.sep):
        path += os.sep

    summary = write_summary(path, payload)

    history = payload.get("history") or []
    courses = payload.get("courses") or []

    # A existência do gráfico depende apenas da série que ele desenha. O
    # período corrente sem seleções não pode suprimir a série histórica nem
    # o perfil de cursos já entregues no payload (FIS-001).
    if not history:
        write_empty_chart(path + "monitorias_por_departamento.jpg")
    else:
        history_frame = pd.DataFrame(history, columns=["year", "period", "department", "elected"])

        base_rows = [
            {"year": 2022, "period": "1° Semestre", "department": department, "elected": 0}
            for department in DEPARTMENTS
        ]
        history_frame = pd.concat(
            [history_frame, pd.DataFrame(base_rows)],
            ignore_index=True,
        )
        history_frame = (
            history_frame.groupby(["year", "period", "department"], as_index=False)["elected"]
            .sum()
            .sort_values(by=["year", "period"])
        )
        history_frame["Semestre"] = history_frame.apply(
            lambda row: semester_label(row["year"], row["period"]), axis=1
        )

        semesters = list(dict.fromkeys(history_frame["Semestre"]))
        pivot = (
            history_frame.pivot_table(
                index="Semestre",
                columns="department",
                values="elected",
                aggfunc="sum",
                fill_value=0,
            )
            .reindex(semesters)
            .fillna(0)
        )

        for department in DEPARTMENTS:
            if department not in pivot.columns:
                pivot[department] = 0

        fig, ax = plt.subplots(figsize=(10, 7))
        plt.title("Monitorias por Departamento")
        plt.setp(ax.xaxis.get_majorticklabels(), rotation=-45, ha="left")
        plt.ylabel("Monitorias")
        plt.xlabel("Semestres")
        bottom = pd.Series([0] * len(semesters), index=semesters)
        for department in ["MAT", "MAC", "MAE", "MAP"]:
            values = pivot[department].astype(int)
            ax.bar(semesters, values, label=department, bottom=bottom)
            bottom = bottom + values
        ax.legend()
        fig.subplots_adjust(bottom=0.2)
        plt.savefig(path + "monitorias_por_departamento.jpg")
        plt.close(fig)

    pie_name = "monitorias_pie_" + str(st_id) + ".jpg"

    if not courses:
        write_empty_chart(path + pie_name)
    else:
        courses_frame = pd.DataFrame(courses, columns=["tipo", "local", "count"])
        courses_frame = courses_frame.groupby(["tipo", "local"], as_index=False)["count"].sum()

        labels = []
        for _, row in courses_frame.iterrows():
            if str(row["local"]) == "Fora do IME":
                labels.append(str(row["tipo"]) + " " + str(row["local"]))
            else:
                labels.append(str(row["tipo"]) + " no " + str(row["local"]))

        school_term = payload.get("school_term") or {}
        fig, ax = plt.subplots(figsize=(10, 7))
        plt.title(
            "Perfil dos Monitores no "
            + str(school_term.get("period", ""))
            + " de "
            + str(school_term.get("year", ""))
        )
        plt.pie(
            courses_frame["count"],
            labels=labels,
            autopct="%1.1f%%",
            shadow=True,
        )
        plt.savefig(path + pie_name)
        plt.close(fig)

except Exception as ex:
    import traceback

    ex_type, ex_value, ex_traceback = sys.exc_info()

    trace_back = traceback.extract_tb(ex_traceback)

    stack_trace = list()

    for trace in trace_back:
        stack_trace.append("File : %s , Line : %d, Func.Name : %s, Message : %s" % (trace[0], trace[1], trace[2], trace[3]))

    print("Exception type : %s " % ex_type.__name__, file=sys.stderr)
    print("Exception message : %s" % ex_value, file=sys.stderr)
    print("Stack trace : %s" % stack_trace, file=sys.stderr)
    sys.exit(1)
