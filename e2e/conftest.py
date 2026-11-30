import os

import pytest

from support import db
from support.auth import login_as
from support.manifest import load_manifest


def _reset_per_test() -> bool:
    return os.environ.get("E2E_DB_RESET_PER_TEST", "1").lower() not in {"0", "false", "no"}


@pytest.fixture(scope="session")
def _seeded_snapshot():
    """Fotografia do banco recém-semeado, capturada uma vez por sessão."""
    return db.snapshot()


@pytest.fixture(autouse=True)
def _reset_database(_seeded_snapshot):
    """Restaura o banco antes de cada teste (reset por teste, sem banco mutável)."""
    if _reset_per_test():
        db.restore(_seeded_snapshot)
    yield


def pytest_collection_modifyitems(config, items):
    """P0 não pode ser desabilitado de forma estática (DTC-013)."""
    for item in items:
        if not item.get_closest_marker("p0"):
            continue
        if item.get_closest_marker("skip") or item.get_closest_marker("skipif") or item.get_closest_marker("xfail"):
            raise pytest.UsageError(f"P0 proibido com skip/xfail: {item.nodeid}")


@pytest.hookimpl(hookwrapper=True)
def pytest_runtest_makereport(item, call):
    """Converte skip/xfail dinâmico de P0 em falha explícita."""
    outcome = yield
    report = outcome.get_result()

    if report.skipped and item.get_closest_marker("p0"):
        report.outcome = "failed"
        report.wasxfail = ""
        report.longrepr = f"P0 proibido: skip/xfail em {item.nodeid}"


@pytest.fixture(scope="session")
def manifest() -> dict:
    return load_manifest()


@pytest.fixture
def page_as(browser, manifest):
    """Fábrica de páginas autenticadas por papel/`codpes` do manifesto."""
    contexts = []

    def _open(role_or_codpes):
        if isinstance(role_or_codpes, str) and role_or_codpes in manifest["users"]:
            codpes = manifest["users"][role_or_codpes]["codpes"]
        else:
            codpes = str(role_or_codpes)

        context = browser.new_context()
        page = context.new_page()
        login_as(page, codpes)
        contexts.append(context)
        return page

    yield _open

    for context in contexts:
        context.close()


@pytest.fixture
def anonymous_page(browser):
    context = browser.new_context()
    page = context.new_page()
    yield page
    context.close()


@pytest.fixture
def temp():
    """Coleta instruções de limpeza para dados criados por um teste."""
    cleanups: list[tuple[str, tuple]] = []
    yield cleanups
    for sql, params in reversed(cleanups):
        try:
            db.execute(sql, params)
        except Exception:
            pass
