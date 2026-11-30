import os

import pymysql


def connect():
    return pymysql.connect(
        host=os.environ.get("E2E_DB_HOST", "db"),
        port=int(os.environ.get("E2E_DB_PORT", "3306")),
        user=os.environ.get("E2E_DB_USER", "e2e"),
        password=os.environ.get("E2E_DB_PASSWORD", "e2e"),
        database=os.environ.get("E2E_DB_NAME", "monitoria_e2e"),
        cursorclass=pymysql.cursors.DictCursor,
        autocommit=True,
    )


def fetch_one(sql: str, params: tuple = ()):
    with connect() as connection:
        with connection.cursor() as cursor:
            cursor.execute(sql, params)
            return cursor.fetchone()


def fetch_all(sql: str, params: tuple = ()):
    with connect() as connection:
        with connection.cursor() as cursor:
            cursor.execute(sql, params)
            return cursor.fetchall()


def scalar(sql: str, params: tuple = ()):
    row = fetch_one(sql, params)
    if row is None:
        return None
    return next(iter(row.values()))


def execute(sql: str, params: tuple = ()):
    with connect() as connection:
        with connection.cursor() as cursor:
            return cursor.execute(sql, params)


def insert(sql: str, params: tuple = ()) -> int:
    with connect() as connection:
        with connection.cursor() as cursor:
            cursor.execute(sql, params)
            return cursor.lastrowid


def delete(sql: str, params: tuple = ()) -> int:
    return execute(sql, params)


def snapshot() -> dict[str, tuple[list[str], list[tuple]]]:
    """Fotografa o estado semeado do banco para restauração por teste.

    O banco E2E é semeado uma única vez pelo serviço ``seed``. Capturamos as
    linhas de todas as tabelas base no início da sessão; cada teste restaura a
    fotografia, de modo que o banco nunca é compartilhado mutável entre testes
    (DOS-024 / DTC-013).
    """
    tables = [
        next(iter(row.values()))
        for row in fetch_all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
    ]

    snapshot: dict[str, tuple[list[str], list[tuple]]] = {}

    with connect() as connection:
        with connection.cursor() as cursor:
            for table in tables:
                # Colunas geradas não podem ser inseridas diretamente; a
                # fotografia carrega apenas as colunas graváveis.
                cursor.execute(
                    "SELECT column_name FROM information_schema.columns "
                    "WHERE table_schema = DATABASE() AND table_name = %s "
                    "AND extra NOT LIKE '%%GENERATED%%' "
                    "AND COALESCE(generation_expression, '') = '' "
                    "ORDER BY ordinal_position",
                    (table,),
                )
                columns = [row["column_name"] for row in cursor.fetchall()]

                quoted = ", ".join(f"`{column}`" for column in columns)
                cursor.execute(f"SELECT {quoted} FROM `{table}`")
                rows = [tuple(row[column] for column in columns) for row in cursor.fetchall()]
                snapshot[table] = (columns, rows)

    return snapshot


def restore(snapshot: dict[str, tuple[list[str], list[tuple]]]) -> None:
    """Substitui o conteúdo atual pelo estado da fotografia."""
    with connect() as connection:
        with connection.cursor() as cursor:
            cursor.execute("SET FOREIGN_KEY_CHECKS = 0")

            try:
                for table in snapshot:
                    cursor.execute(f"TRUNCATE TABLE `{table}`")

                for table, (columns, rows) in snapshot.items():
                    if not rows:
                        continue

                    quoted = ", ".join(f"`{column}`" for column in columns)
                    placeholders = ", ".join(["%s"] * len(columns))
                    cursor.executemany(
                        f"INSERT INTO `{table}` ({quoted}) VALUES ({placeholders})",
                        rows,
                    )
            finally:
                cursor.execute("SET FOREIGN_KEY_CHECKS = 1")
