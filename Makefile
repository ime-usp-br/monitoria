SHELL := /bin/bash

COMPOSE ?= docker compose
COMPOSE_FILE ?= docker-compose.yml
TEST_COMPOSE_FILE ?= docker-compose.test.yml
COMPOSE_PROJECT_NAME ?= monitoria
CONFIG_ENV_FILE ?= .env.example

# Release imutável (DOS-021 / DTC-010).
GIT_SHA ?= $(shell git rev-parse HEAD 2>/dev/null || echo 0000000000000000000000000000000000000000)
RELEASE_TAG ?= sha-$(GIT_SHA)
IMAGE_REGISTRY ?= $(shell grep -E '^IMAGE_REGISTRY=' $(CONFIG_ENV_FILE) 2>/dev/null | tail -n1 | cut -d= -f2-)
IMAGE_TAG ?= $(RELEASE_TAG)
APP_IMAGE ?= monitoria-app
WEB_IMAGE ?= monitoria-web
RELEASE_ATTESTATIONS ?= 0
DEPLOY_ENV ?= dev
WEB_NETWORK ?= web

DEPLOY_COMPOSE = $(COMPOSE) -p $(COMPOSE_PROJECT_NAME) -f $(COMPOSE_FILE)
TEST_COMPOSE = $(COMPOSE) -f $(TEST_COMPOSE_FILE)

.PHONY: help build up down ps logs migrate seed test test-p0 health config config-test \
        prod-check shell db-check backup-db restore-db backup-full restore-full backup-rto scheduler-logs scheduler-status \
        release deploy rollback deploy-network iac-check

help:
	@echo "Alvos disponíveis:"
	@echo "  make up           Sobe a stack única de aplicação (docker-compose.yml)"
	@echo "  make down         Derruba a stack de aplicação"
	@echo "  make migrate      Roda migrations no serviço app"
	@echo "  make seed         Roda seeders (bloqueado em prod)"
	@echo "  make test         Executa a suíte isolada (docker-compose.test.yml)"
	@echo "  make test-p0      Subconjunto P0 com fila database e worker (DOS-024)"
	@echo "  make logs         Acompanha logs dos serviços"
	@echo "  make ps           Status dos serviços"
	@echo "  make health       Valida liveness (/up) e readiness (/ready) via nginx"
	@echo "  make config       Valida docker compose config (usa .env.example)"
	@echo "  make config-test  Valida docker-compose.test.yml"
	@echo "  make prod-check   Verifica o contrato de deploy"
	@echo "  make release      Publica imagem imutável sha-<commit> e manifesto"
	@echo "  make deploy       Deploy registrado da tag imutável (IMAGE_TAG=sha-...)"
	@echo "  make rollback     Rollback registrado (TO=sha-<commit-anterior>)"
	@echo "  make deploy-network  Cria/garante a rede externa web (IaC mínimo)"
	@echo "  make iac-check    Verifica pré-condições do host (IaC mínimo)"
	@echo "  make shell        Shell no container app"
	@echo "  make db-check     Valida a conexão com o banco externo"
	@echo "  make backup-db    Executa scripts/backup-db.sh"
	@echo "  make restore-db   Executa scripts/restore-db.sh (FILE=...)"
	@echo "  make backup-full  Backup completo cifrado (banco + storage/app, sem .env)"
	@echo "  make restore-full Restore completo (DIR=storage/backups/<pacote>.tar.gz.enc)"
	@echo "  make backup-rto   Drill de restore com medição de RTO/RPO e evidência datada"
	@echo "  make scheduler-logs   Acompanha logs do serviço scheduler"
	@echo "  make scheduler-status Status/health do serviço scheduler"
	@echo ""
	@echo "Variáveis: CONFIG_ENV_FILE=.env para validar o ambiente local."

build:
	$(DEPLOY_COMPOSE) build

up:
	$(DEPLOY_COMPOSE) up -d --build

down:
	$(DEPLOY_COMPOSE) down --remove-orphans

ps:
	$(DEPLOY_COMPOSE) ps

logs:
	$(DEPLOY_COMPOSE) logs -f --tail=200

migrate:
	$(DEPLOY_COMPOSE) exec -T app php artisan migrate --force

seed:
	$(DEPLOY_COMPOSE) exec -T app sh -c 'if [ "$${DEPLOY_ENV}" = "prod" ]; then echo "Seed bloqueado em produção." >&2; exit 1; fi; php artisan db:seed --force'

test:
	@$(TEST_COMPOSE) run --rm --build test; \
	rc=$$?; \
	$(TEST_COMPOSE) down -v --remove-orphans; \
	exit $$rc

test-p0:
	@$(TEST_COMPOSE) run --rm --build p0; \
	rc=$$?; \
	$(TEST_COMPOSE) down -v --remove-orphans; \
	exit $$rc

health:
	$(DEPLOY_COMPOSE) exec -T web sh /usr/local/bin/healthcheck.sh

config:
	$(COMPOSE) --env-file $(CONFIG_ENV_FILE) -p $(COMPOSE_PROJECT_NAME) -f $(COMPOSE_FILE) config -q
	@echo "OK: $(COMPOSE_FILE) válido com $(CONFIG_ENV_FILE)."

config-test:
	$(TEST_COMPOSE) config -q
	@echo "OK: $(TEST_COMPOSE_FILE) válido."

prod-check:
	bash scripts/check-deploy-contract.sh $(COMPOSE_FILE)

release:
	IMAGE_REGISTRY="$(IMAGE_REGISTRY)" IMAGE_TAG="$(IMAGE_TAG)" \
	APP_IMAGE="$(APP_IMAGE)" WEB_IMAGE="$(WEB_IMAGE)" \
	RELEASE_ATTESTATIONS="$(RELEASE_ATTESTATIONS)" \
	bash deploy/iac/release.sh

deploy:
	@if [ -z "$(IMAGE_TAG)" ]; then echo "Uso: make deploy IMAGE_TAG=sha-<commit>" >&2; exit 2; fi
	IMAGE_REGISTRY="$(IMAGE_REGISTRY)" IMAGE_TAG="$(IMAGE_TAG)" \
	APP_IMAGE="$(APP_IMAGE)" WEB_IMAGE="$(WEB_IMAGE)" \
	DEPLOY_ENV="$(DEPLOY_ENV)" COMPOSE_FILE="$(COMPOSE_FILE)" \
	COMPOSE_PROJECT_NAME="$(COMPOSE_PROJECT_NAME)-$(DEPLOY_ENV)" \
	bash deploy/iac/deploy.sh

rollback:
	@if [ -z "$(TO)" ]; then echo "Uso: make rollback TO=sha-<commit>" >&2; exit 2; fi
	IMAGE_REGISTRY="$(IMAGE_REGISTRY)" DEPLOY_ENV="$(DEPLOY_ENV)" \
	COMPOSE_FILE="$(COMPOSE_FILE)" TO="$(TO)" \
	bash deploy/iac/rollback.sh

deploy-network:
	WEB_NETWORK="$(WEB_NETWORK)" bash deploy/iac/network.sh

iac-check:
	CONFIG_ENV_FILE="$(CONFIG_ENV_FILE)" WEB_NETWORK="$(WEB_NETWORK)" \
	bash deploy/iac/host-preflight.sh

shell:
	$(DEPLOY_COMPOSE) exec app sh

db-check:
	$(DEPLOY_COMPOSE) exec -T app sh -c 'DB_WAIT_TIMEOUT=$${DB_WAIT_TIMEOUT:-15} sh scripts/wait-for-db.sh'

backup-db:
	$(DEPLOY_COMPOSE) exec -T app bash scripts/backup-db.sh

restore-db:
	@if [ -z "$(FILE)" ]; then echo "Uso: make restore-db FILE=storage/backups/arquivo.sql.gz" >&2; exit 2; fi
	$(DEPLOY_COMPOSE) exec app bash scripts/restore-db.sh "$(FILE)"

scheduler-logs:
	$(DEPLOY_COMPOSE) logs -f --tail=200 scheduler

scheduler-status:
	$(DEPLOY_COMPOSE) ps scheduler
	$(DEPLOY_COMPOSE) exec -T scheduler php artisan monitoria:health --scheduler-only

backup-full:
	$(DEPLOY_COMPOSE) exec -T app bash scripts/backup-full.sh

restore-full:
	@if [ -z "$(DIR)" ]; then echo "Uso: make restore-full DIR=storage/backups/<pacote>.tar.gz.enc" >&2; exit 2; fi
	$(DEPLOY_COMPOSE) exec app bash scripts/restore-full.sh "$(DIR)"

backup-rto:
	bash scripts/tests/test_restore_rto.sh
