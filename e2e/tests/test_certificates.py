import re

import pytest
from playwright.sync_api import expect

from support.db import fetch_one
from support.manifest import BASE_URL


def _csrf(page):
    page.goto(f"{BASE_URL}/")
    return page.locator('meta[name="csrf-token"]').first.get_attribute("content")


@pytest.mark.p0
def test_admin_lista_atestados_do_periodo_aberto(page_as):
    page = page_as("admin")
    page.goto(f"{BASE_URL}/certificates")

    expect(page.get_by_role("heading", name="Atestado de Monitoria")).to_be_visible()
    table = page.locator("table")
    expect(table).to_contain_text("Aluno Monitor Ativo E2E")
    expect(table.get_by_role("button", name="Gerar Atestado").first).to_be_visible()


@pytest.mark.p1
def test_aluno_sem_monitoria_recebe_aviso(page_as):
    page = page_as("aluno_sem_historico")
    page.goto(f"{BASE_URL}/certificates")
    expect(page.locator("body")).to_contain_text("Você não realizou nenhuma monitoria")


@pytest.mark.p0
def test_cen_certificate_001_admin_lista_nao_desligados(page_as):
    page = page_as("admin")
    page.goto(f"{BASE_URL}/certificates")
    body = page.locator("body").inner_text()
    assert "Aluno Monitor Ativo E2E" in body
    assert "Aluno Sem Historico E2E" not in body


@pytest.mark.p0
def test_cen_certificate_002_aluno_lista_apenas_proprias(page_as):
    page = page_as("aluno_monitor")
    page.goto(f"{BASE_URL}/certificates")
    body = page.locator("body").inner_text()
    assert "MAC0202" in body
    assert "MAC0303" not in body

    page = page_as("aluno_concluido")
    page.goto(f"{BASE_URL}/certificates")
    body = page.locator("body").inner_text()
    assert "MAC0303" in body
    assert "MAC0202" not in body


@pytest.mark.p2
def test_cen_certificate_003_sem_papel_e_sem_historico_negado(page_as):
    page = page_as("servidor_sem_papel")
    assert page.goto(f"{BASE_URL}/certificates").status == 403


@pytest.mark.p1
def test_cen_certificate_004_aluno_sem_monitoria_avisa(page_as):
    page = page_as("aluno_sem_historico")
    page.goto(f"{BASE_URL}/certificates")
    expect(page.locator("body")).to_contain_text("Você não realizou nenhuma monitoria")


@pytest.mark.p0
def test_cen_certificate_005_request_exige_propriedade(page_as, manifest):
    page = page_as("aluno_com_historico")
    token = _csrf(page)

    response = page.request.post(
        f"{BASE_URL}/certificates/{manifest['selections']['ativo']['id']}/request",
        form={"_token": token},
    )
    assert response.status == 403

    response = page.request.post(
        f"{BASE_URL}/certificates/{manifest['selections']['ativo']['id']}/generate",
        form={"_token": token},
    )
    assert response.status == 403


def _download_certificate(page, response):
    payload = response.json()
    assert payload["state"] == "gerando"

    return page.request.get(f"{BASE_URL}/certificates/download/{payload['id']}")


@pytest.mark.p0
def test_cen_certificate_006_generate_concluido_gera_pdf(page_as, manifest):
    page = page_as("admin")
    token = _csrf(page)
    response = page.request.post(
        f"{BASE_URL}/certificates/{manifest['selections']['concluido']['id']}/generate",
        form={"_token": token},
    )
    assert response.status == 200

    download = _download_certificate(page, response)
    assert "pdf" in (download.headers.get("content-type") or "")
    assert download.body().startswith(b"%PDF")
    assert "atestado_160004.pdf" in (download.headers.get("content-disposition") or "")


@pytest.mark.p0
def test_cen_certificate_007_generate_ativo_gera_pdf(page_as, manifest):
    page = page_as("admin")
    token = _csrf(page)
    response = page.request.post(
        f"{BASE_URL}/certificates/{manifest['selections']['ativo']['id']}/generate",
        form={"_token": token},
    )
    assert response.status == 200

    download = _download_certificate(page, response)
    assert "pdf" in (download.headers.get("content-type") or "")
    assert download.body().startswith(b"%PDF")
    assert "atestado_160002.pdf" in (download.headers.get("content-disposition") or "")


@pytest.mark.p0
def test_cen_certificate_008_aluno_solicita_atestado_com_protocolo(page_as, manifest):
    page = page_as("aluno_concluido")
    page.goto(f"{BASE_URL}/certificates")
    expect(page.get_by_role("button", name="Solicitar Atestado").first).to_be_visible()

    token = page.locator('meta[name="csrf-token"]').first.get_attribute("content")
    response = page.request.post(
        f"{BASE_URL}/certificates/{manifest['selections']['concluido']['id']}/request",
        form={"_token": token},
    )
    assert response.status == 200

    row = fetch_one(
        "select protocol, status from certificate_requests where selection_id = %s order by id desc limit 1",
        (manifest["selections"]["concluido"]["id"],),
    )
    assert row is not None
    assert re.match(r"^\d{8}-[A-Z0-9]{10}$", row["protocol"])
    assert row["status"] == "enviado"

    page.goto(f"{BASE_URL}/certificates")
    expect(page.locator("body")).to_contain_text(row["protocol"])
