import pytest
from playwright.sync_api import expect

from support.manifest import BASE_URL


@pytest.mark.p1
def test_cen_privacy_001_pagina_publica(anonymous_page):
    response = anonymous_page.goto(f"{BASE_URL}/privacidade")
    assert response.status == 200
    expect(anonymous_page.get_by_role("heading", name="Aviso de Privacidade")).to_be_visible()
    expect(anonymous_page.locator("body")).to_contain_text("lgpd@usp.br")


@pytest.mark.p1
def test_cen_privacy_002_aviso_nos_campos_livres(anonymous_page, manifest):
    anonymous_page.goto(manifest["urls"]["self_evaluation_signed"])
    body = anonymous_page.locator("body").inner_text()
    assert body.count("Evite inserir dados médicos") == 2
