import re

import pytest
from playwright.sync_api import expect

from support.manifest import BASE_URL


@pytest.mark.p1
def test_cen_a11y_001_html_landmarks_e_idioma(page_as):
    page = page_as("admin")
    response = page.goto(BASE_URL, wait_until="domcontentloaded")

    assert response.status == 200
    expect(page.locator("html")).to_have_attribute("lang", "pt-BR")
    expect(page.locator("#main-content")).to_be_visible()
    expect(page.locator('a[href="#main-content"]')).to_have_count(1)
    expect(page.locator('nav[aria-label="Menu principal"]')).to_be_visible()
    expect(page.get_by_role("heading", name="Sistema de Monitoria")).to_be_visible()


@pytest.mark.p1
def test_cen_a11y_002_tabela_e_modal_acessiveis(page_as, manifest):
    page = page_as("admin")
    page.goto(
        f"{BASE_URL}/schoolclasses?periodoId={manifest['terms']['open']['id']}",
        wait_until="domcontentloaded",
    )

    table = page.locator("table").first
    expect(table).to_be_visible()
    expect(table.locator("thead")).to_be_visible()
    assert table.locator("th").first.get_attribute("scope") == "col"

    modal = page.locator("#chooseSchoolTermModal")
    expect(modal).to_have_attribute("role", "dialog")
    expect(modal).to_have_attribute("aria-modal", "true")
    expect(modal).to_have_attribute("aria-labelledby", "chooseSchoolTermModalLabel")

    icon_link = page.get_by_role("button", name="Escolher Semestre")
    expect(icon_link).to_have_attribute("aria-label", "Escolher Semestre")


@pytest.mark.p0
def test_modal_devolve_foco_ao_acionador(page_as, manifest):
    page = page_as("admin")
    page.goto(
        f"{BASE_URL}/schoolclasses?periodoId={manifest['terms']['open']['id']}",
        wait_until="domcontentloaded",
    )

    page.wait_for_selector("html[data-modal-focus='ready']")

    trigger = page.locator("#btn-chooseSchoolTermModal")
    expect(trigger).to_be_visible()
    expect(trigger).to_have_attribute("data-toggle", "modal")

    trigger.focus()
    expect(trigger).to_be_focused()
    page.keyboard.press("Enter")

    modal = page.locator("#chooseSchoolTermModal")
    expect(modal).to_be_visible()
    expect(modal).to_have_attribute("tabindex", "-1")
    expect(page.locator("#chooseSchoolTermModal select#periodoId-choose")).to_be_visible()
    expect(page.locator("#chooseSchoolTermModal").get_by_role("button", name="Buscar")).to_be_visible()
    expect(modal).to_be_focused()

    page.keyboard.press("Escape")

    expect(modal).to_be_hidden()
    expect(trigger).to_be_focused()



@pytest.mark.p1
def test_cen_a11y_003_pagina_404_em_portugues(page_as):
    page = page_as("admin")
    response = page.goto(f"{BASE_URL}/rota-inexistente-a11y", wait_until="domcontentloaded")

    assert response.status == 404
    expect(page.locator("html")).to_have_attribute("lang", "pt-BR")
    expect(page.get_by_role("heading", name="Página não encontrada")).to_be_visible()
    expect(page.get_by_role("link", name="Voltar para a página inicial")).to_be_visible()


@pytest.mark.p1
def test_cen_a11y_004_limites_e_mensagem_real_de_validacao(page_as):
    page = page_as("admin")
    page.goto(f"{BASE_URL}/schoolterms/create", wait_until="domcontentloaded")

    file_input = page.locator("#public_notice_file")
    expect(file_input).to_have_attribute("accept", "application/pdf")
    expect(page.locator("body")).to_contain_text("PDF (até 1 MB)")
    expect(page.locator("#year")).to_be_visible()
    expect(page.locator("input#started_at")).to_have_attribute("placeholder", "dd/mm/aaaa")

    # Desabilita a validação nativa apenas neste envio para exercitar a
    # mensagem real devolvida pelo Form Request no servidor.
    page.locator("#public_notice_file").evaluate("input => { input.form.noValidate = true; }")
    page.get_by_role("button", name="Cadastrar").click()
    page.wait_for_load_state("domcontentloaded")

    expect(page.locator("body")).to_contain_text("O campo ano é obrigatório.")
