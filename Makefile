# Developer entrypoints. Every target runs inside the Compose stack so the host
# only needs Docker. Run `make help` for the list.

SHELL := /bin/bash
.DEFAULT_GOAL := help

COMPOSE := docker compose
APP     := $(COMPOSE) exec app
ARTISAN := $(APP) php artisan

.PHONY: help setup up down restart build sh logs ps \
        migrate fresh seed test test-coverage check lint lint-fix stan rector deptrac hooks \n        release-start release-finish changelog server-status restore-drill rollback

help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

setup: ## First-time setup: env file, build, dependencies, key, migrations, git hooks
	@test -f .env || cp .env.example .env
	$(COMPOSE) build
	$(COMPOSE) up -d
	$(APP) composer install --no-interaction
	$(ARTISAN) key:generate --no-interaction
	$(ARTISAN) migrate --no-interaction
	$(ARTISAN) search:configure --no-interaction
	$(MAKE) hooks

up: ## Start the stack in the background
	$(COMPOSE) up -d

down: ## Stop the stack (volumes are kept)
	$(COMPOSE) down

restart: ## Restart application containers
	$(COMPOSE) restart app worker scheduler

build: ## Rebuild images without cache
	$(COMPOSE) build --no-cache

sh: ## Shell into the app container
	$(APP) bash

logs: ## Tail logs of every service
	$(COMPOSE) logs -f --tail=100

ps: ## Show container status
	$(COMPOSE) ps

migrate: ## Run pending migrations and apply search index settings
	$(ARTISAN) migrate --no-interaction
	$(ARTISAN) search:configure --no-interaction

fresh: ## Drop everything, migrate and seed
	$(ARTISAN) migrate:fresh --seed --no-interaction

seed: ## Run seeders
	$(ARTISAN) db:seed --no-interaction

test: ## Run the test suite
	$(ARTISAN) test --parallel

test-coverage: ## Run tests with coverage (pcov)
	$(ARTISAN) test --coverage --min=85

check: lint stan rector deptrac ## Run every quality gate (what CI runs)

lint: ## Check code style
	$(APP) vendor/bin/pint --test

lint-fix: ## Fix code style
	$(APP) vendor/bin/pint

stan: ## Static analysis
	$(APP) vendor/bin/phpstan analyse --memory-limit=1G

rector: ## Rector dry run
	$(APP) vendor/bin/rector process --dry-run

deptrac: ## Module dependency rules
	$(APP) vendor/bin/deptrac analyse --no-progress

hooks: ## Point git at the versioned hooks directory
	git config core.hooksPath .githooks

# --- Releases and servers (docs/releasing.md, docs/deployment.md) -------------
# HOST is the server's SSH destination for the deploy account: deploy@staging.example.com

release-start: ## Cut release/v$(VERSION) from develop: bump, changelog
	@test -n "$(VERSION)" || { echo "usage: make release-start VERSION=1.2.0"; exit 2; }
	scripts/release start $(VERSION)

release-finish: ## Merge release/v$(VERSION) to main, tag, merge back; asks before pushing
	@test -n "$(VERSION)" || { echo "usage: make release-finish VERSION=1.2.0"; exit 2; }
	scripts/release finish $(VERSION)

changelog: ## Preview the changelog since the last tag
	@scripts/changelog unreleased

server-status: ## What runs on a server: make server-status HOST=deploy@host
	@test -n "$(HOST)" || { echo "usage: make server-status HOST=deploy@host"; exit 2; }
	ssh $(HOST) /srv/vendra/bin/status

restore-drill: ## Restore the newest backup into a scratch database and check it: make restore-drill HOST=deploy@host
	@test -n "$(HOST)" || { echo "usage: make restore-drill HOST=deploy@host"; exit 2; }
	ssh $(HOST) /srv/vendra/bin/restore-drill

rollback: ## Put the previous release back: make rollback HOST=deploy@host [TAG=1.1.0]
	@test -n "$(HOST)" || { echo "usage: make rollback HOST=deploy@host [TAG=1.1.0]"; exit 2; }
	ssh $(HOST) /srv/vendra/bin/rollback $(TAG)
