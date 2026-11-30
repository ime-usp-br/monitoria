import argparse
import json
import os
import sys
from urllib.parse import quote_plus

os.environ.setdefault("MPLCONFIGDIR", "/tmp/matplotlib")
os.environ.setdefault("XDG_CACHE_HOME", "/tmp/.cache")
os.makedirs("/tmp/.cache", exist_ok=True)

try:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    import seaborn as sns
    import pandas as pd
    import pymysql
    import sqlalchemy as db
    from dotenv import load_dotenv

    load_dotenv()
    sns.set()

    # Semântica oficial de "monitor eleito" (RGN-010): apenas Ativo e Concluído.
    # As grafias legadas são aceitas durante a transição do schema.
    ELECTED_STATUSES = ["Ativo", "Concluído", "Concluido"]
    PENDING_STATUSES = ["Aguardando Confirmação", "Selecionado"]
    REFUSED_STATUSES = ["Recusado"]

    def write_summary(output_path, term_id, frame=None):
        """Grava a série oficial usada nos gráficos para verificação e auditoria."""
        if frame is None:
            frame = pd.DataFrame(columns=["sitatl", "Departamento", "school_term_id"])

        scoped = frame
        if "school_term_id" in frame.columns and not frame.empty:
            scoped = frame[frame["school_term_id"] == term_id]

        def count(statuses):
            if "sitatl" not in scoped.columns or scoped.empty:
                return 0
            return int(scoped["sitatl"].isin(statuses).sum())

        by_department = {}
        if "Departamento" in scoped.columns and not scoped.empty:
            for department, group in scoped.groupby("Departamento"):
                by_department[str(department)] = {
                    "elected": int(group["sitatl"].isin(ELECTED_STATUSES).sum()),
                    "pending": int(group["sitatl"].isin(PENDING_STATUSES).sum()),
                    "refused": int(group["sitatl"].isin(REFUSED_STATUSES).sum()),
                }

        summary = {
            "school_term_id": int(term_id),
            "series": {
                "elected": ELECTED_STATUSES,
                "pending": PENDING_STATUSES,
                "refused": REFUSED_STATUSES,
            },
            "totals": {
                "elected": count(ELECTED_STATUSES),
                "pending": count(PENDING_STATUSES),
                "refused": count(REFUSED_STATUSES),
            },
            "by_department": by_department,
        }

        with open(os.path.join(output_path, "monitorias_summary.json"), "w", encoding="utf-8") as handle:
            json.dump(summary, handle, ensure_ascii=False, indent=2)

    parser = argparse.ArgumentParser(description="Gera os gráficos do relatório semestral.")
    parser.add_argument("school_term_id", type=int, help="Identificador numérico do período letivo.")
    parser.add_argument("--output-dir", required=False, default=None, help="Diretório de saída isolado.")
    args = parser.parse_args()

    st_id = args.school_term_id

    if args.output_dir:
        path = os.path.abspath(args.output_dir)
        if ".." in path.split(os.sep):
            raise ValueError("O diretório de saída não pode conter '..'.")
    else:
        path = os.path.join(os.environ.get("BASE_PATH", ""), "storage", "app", "graphs")

    os.makedirs(path, exist_ok=True)
    if not path.endswith(os.sep):
        path += os.sep

    engine = db.create_engine("mysql+pymysql://%s:%s@%s:%s/%s" % (
        quote_plus(os.environ.get("DB_USERNAME", "")),
        quote_plus(os.environ.get("DB_PASSWORD", "")),
        os.environ.get("DB_HOST"),
        os.environ.get("DB_PORT"),
        os.environ.get("DB_DATABASE")
    ))

    st_frame = pd.read_sql(db.text("select * from school_terms where id=:id"), engine, params={"id": st_id})
    if st_frame.empty:
        raise ValueError("Período letivo %s não encontrado." % st_id)
    st = st_frame.iloc[0].to_dict()

    sts = pd.read_sql("select * from school_terms", engine)
    selections = pd.read_sql("select * from selections", engine)
    scs = pd.read_sql("select * from school_classes", engine)
    departments = pd.read_sql("select * from departments", engine)

    if selections.empty:
        fig, ax = plt.subplots(figsize=(10, 7))
        ax.text(0.5, 0.5, "Sem dados", ha="center", va="center", fontsize=24)
        ax.axis("off")
        plt.savefig(path + "monitorias_por_departamento.jpg")
        plt.close(fig)

        fig, ax = plt.subplots(figsize=(10, 7))
        ax.text(0.5, 0.5, "Sem dados", ha="center", va="center", fontsize=24)
        ax.axis("off")
        plt.savefig(path + "monitorias_pie_" + str(st_id) + ".jpg")
        plt.close(fig)
        write_summary(path, st_id)
        sys.exit(0)

    selections = pd.merge(selections, scs.loc[:, ["id", "department_id"]], left_on="school_class_id", right_on="id")
    selections = pd.merge(selections, departments.loc[:, ["id", "nomabvset"]], left_on="department_id", right_on="id").rename(columns={"nomabvset": "Departamento"})
    selections["school_term_id"] = selections["school_term_id"].astype("category")
    selections["Departamento"] = selections["Departamento"].astype("category")

    write_summary(path, st_id, selections)

    monitorias_por_departamento = selections[selections["sitatl"].isin(ELECTED_STATUSES)].groupby(["school_term_id", "Departamento"], observed=True).count().rename(columns={"id_x": "Monitorias"}).loc[:, ["Monitorias"]]
    monitorias_por_departamento = monitorias_por_departamento.reset_index()
    monitorias_por_departamento = pd.merge(sts.loc[:, ["id", "year", "period"]], monitorias_por_departamento, left_on="id", right_on="school_term_id").loc[:, ["year", "period", "Monitorias", "Departamento"]]
    monitorias_por_departamento["Semestre"] = monitorias_por_departamento[["year", "period"]].apply(lambda x: str(x["year"]) + " " + x["period"].split(" ")[0] + " Sem", axis=1)
    monitorias_por_departamento = monitorias_por_departamento.loc[:, ["Departamento", "Monitorias", "Semestre"]]
    monitorias_por_departamento = pd.concat([
        monitorias_por_departamento,
        pd.DataFrame([["MAC", 0, "2022 1° Sem"], ["MAE", 0, "2022 1° Sem"], ["MAT", 0, "2022 1° Sem"], ["MAP", 0, "2022 1° Sem"]], columns=["Departamento", "Monitorias", "Semestre"])
    ], ignore_index=True)
    monitorias_por_departamento.sort_values(by=["Semestre"], inplace=True)
    mac = monitorias_por_departamento[monitorias_por_departamento["Departamento"] == "MAC"].reset_index(drop=True)
    mat = monitorias_por_departamento[monitorias_por_departamento["Departamento"] == "MAT"].reset_index(drop=True)
    map_ = monitorias_por_departamento[monitorias_por_departamento["Departamento"] == "MAP"].reset_index(drop=True)
    mae = monitorias_por_departamento[monitorias_por_departamento["Departamento"] == "MAE"].reset_index(drop=True)

    fig, ax = plt.subplots(figsize=(10, 7))
    plt.title("Monitorias por Departamento")
    plt.setp(ax.xaxis.get_majorticklabels(), rotation=-45, ha="left")
    plt.ylabel("Monitorias")
    plt.xlabel("Semestres")
    ax.bar(mat["Semestre"], mat["Monitorias"], label="MAT")
    ax.bar(mac["Semestre"], mac["Monitorias"], label="MAC", bottom=mat["Monitorias"])
    ax.bar(mae["Semestre"], mae["Monitorias"], label="MAE", bottom=mat["Monitorias"] + mac["Monitorias"])
    ax.bar(map_["Semestre"], map_["Monitorias"], label="MAP", bottom=mat["Monitorias"] + mac["Monitorias"] + mae["Monitorias"])
    ax.legend()
    fig.subplots_adjust(bottom=0.2)
    plt.savefig(path + "monitorias_por_departamento.jpg")
    plt.close(fig)

    courses = pd.read_sql(db.text("select * from courses where schoolterm_id=:id"), engine, params={"id": st_id})
    courses = courses.loc[:, ~courses.columns.duplicated()]

    pie_name = "monitorias_pie_" + str(st_id) + ".jpg"

    if courses.empty:
        fig, ax = plt.subplots(figsize=(10, 7))
        ax.text(0.5, 0.5, "Sem dados", ha="center", va="center", fontsize=24)
        ax.axis("off")
        plt.savefig(path + pie_name)
        plt.close(fig)
    else:
        courses["Tipo"] = courses["nomcur"].astype(str).apply(lambda value: "Pós Graduação" if "Doutorado" in value or "Mestrado" in value else "Graduação")
        courses["Local"] = courses["sglund"].astype(str).apply(lambda value: "IME" if value == "IME" else "Fora do IME")
        courses_grouped = courses.groupby(["Tipo", "Local"], observed=True).count().loc[:, ["id"]].rename(columns={"id": "Monitorias"}).reset_index()
        courses_grouped = courses_grouped.loc[:, ~courses_grouped.columns.duplicated()]
        courses_grouped["label"] = courses_grouped["Tipo"].astype(str) + " " + courses_grouped["Local"].astype(str)
        outside = courses_grouped["Local"].astype(str).str.contains("Fora")
        courses_grouped.loc[~outside, "label"] = courses_grouped.loc[~outside, "Tipo"].astype(str) + " no " + courses_grouped.loc[~outside, "Local"].astype(str)

        fig, ax = plt.subplots(figsize=(10, 7))
        plt.title("Perfil dos Monitores no " + st["period"] + " de " + str(st["year"]))
        plt.pie(courses_grouped["Monitorias"], labels=courses_grouped["label"], autopct="%1.1f%%", shadow=True)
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
