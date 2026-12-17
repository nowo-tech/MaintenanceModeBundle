# Makefile for Maintenance Mode Bundle
# All dev targets use the root docker-compose.yml.

COMPOSE_FILE := docker-compose.yml
# Prefer Compose V2 plugin (GitHub Actions / modern Docker Desktop); fall back to docker-compose V1 (REQ-MAKE-010).
COMPOSE_BIN := $(shell docker compose version >/dev/null 2>&1 && echo "docker compose" || echo "docker-compose")
COMPOSE     := $(COMPOSE_BIN) -f $(COMPOSE_FILE)
SERVICE_PHP := php

.PHONY: help up down down-dev build shell install ensure-up test test-coverage test-with-db test-coverage-with-db coverage-php-percent cs-check cs-fix qa clean release-check release-check-demos demo-smoke composer-sync rector rector-dry phpstan igor update validate assets setup-hooks check-no-cursor-coauthor strip-cursor-coauthor-from-history validate-translations coverage-check check-twig-extra check-open-prs check-no-raw-html-form check-spec-inventory ensure-up-db test-e2e demo-screenshots

help:
	@echo "Maintenance Mode Bundle - Development Commands"
	@echo ""
	@echo "Usage: make <target>"
	@echo ""
	@echo "Targets:"
	@echo "  up            Start Docker container"
	@echo "  down          Stop Docker container"
	@echo "  down-dev      Stop root $(COMPOSE) (dev) and remove orphans"
	@echo "  build         Rebuild Docker image (no cache)"
	@echo "  shell         Open shell in container"
	@echo "  install       Install Composer dependencies"
	@echo "  assets        No-op (no frontend in this bundle)"
	@echo "  test          Run PHPUnit tests (starts container if needed)"
	@echo "  test-coverage Run tests with code coverage (starts container if needed)"
	@echo "  test-with-db  Doctrine backend suite (group databases) on the MySQL and PostgreSQL services (REQ-TEST-005)"
	@echo "  test-coverage-with-db  Same suite with text coverage (REQ-TEST-005)"
	@echo "  coverage-check Fail if PHP Lines coverage is under 100%"
	@echo "  cs-check      Check code style"
	@echo "  cs-fix        Fix code style"
	@echo "  rector        Apply Rector refactoring"
	@echo "  rector-dry    Run Rector in dry-run mode"
	@echo "  phpstan       Run PHPStan static analysis"
	@echo "  igor          Run Igor worker-state audit (REQ-CS-008)"
	@echo "  validate-translations  YAML syntax + key parity (en/es/it/fr/pt/de/nl)"
	@echo "  qa            Run all QA checks (cs-check + test)"
	@echo "  release-check Pre-release: ensure-up, co-author/open-PR/Twig/Spec Kit inventory checks, cs-fix, cs-check, rector-dry, phpstan, igor, validate-translations, coverage-check, demos"
	@echo "  check-open-prs Fail if unresolved open GitHub PRs remain (REQ-REL-003)"
	@echo "  check-no-raw-html-form No raw <form>/<input> in Twig (REQ-TWIG-005)"
	@echo "  check-spec-inventory Fail if specs/001-baseline/code-inventory.md does not map every src/ file (REQ-SPECKIT-001)"
	@echo "  demo-smoke    REQ-TEST-011: boot demo + HTTP 200 (make -C demo demo-smoke)"
	@echo "  test-e2e      REQ-DEMO-013: Playwright e2e against demo/symfony8"
	@echo "  demo-screenshots REQ-DEMO-013: refresh docs/images/demo/*.webp"
	@echo "  setup-hooks   Install git hooks (.githooks — REQ-MAKE-006 / REQ-GIT-001)"
	@echo "  check-no-cursor-coauthor  Fail if Cursor co-author trailers exist in history"
	@echo "  strip-cursor-coauthor-from-history  Rewrite history to remove Cursor trailers"
	@echo "  composer-sync Validate composer.json and align composer.lock (no install)"
	@echo "  clean         Remove vendor and cache"
	@echo "  update        Update composer.lock (composer update)"
	@echo "  update-deps   Update bundle + all demos (REQ-MAKE-008)"
	@echo "  validate      Run composer validate --strict"
	@echo ""
	@echo "Demos: make -C demo (when demos exist)"
	@echo ""

build:
	$(COMPOSE) build --no-cache

up:
	$(COMPOSE) build
	$(COMPOSE) up -d
	@echo "Installing dependencies..."
	$(COMPOSE) exec $(SERVICE_PHP) composer install --no-interaction
	@echo "✅ Container ready!"

down:
	$(COMPOSE) --profile db down

down-dev:
	$(COMPOSE) down --remove-orphans

shell:
	$(COMPOSE) exec $(SERVICE_PHP) sh

install: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer install
	@echo "✅ Dependencies installed."

ensure-up:
	@if ! $(COMPOSE) exec -T $(SERVICE_PHP) true 2>/dev/null; then \
		echo "Starting container (root $(COMPOSE))..."; \
		$(COMPOSE) up -d; \
		sleep 5; \
	fi
	@if [ ! -d vendor ] || [ composer.lock -nt vendor/composer/installed.json ] 2>/dev/null; then \
		echo "Installing / syncing Composer dependencies..."; \
		$(COMPOSE) exec -T $(SERVICE_PHP) composer install --no-interaction; \
	fi

test: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer test

# REQ-TEST-005: the Doctrine backend suite (group `databases`) against the mysql and postgres services of the root
# docker-compose.yml (profile `db`); MAINTENANCE_MODE_TEST_DATABASE_URL selects the server, skipped tests fail the target.
DB_MYSQL_URL := mysql://root@mysql:3306/maintenance_mode?serverVersion=8.4.0&charset=utf8mb4
DB_PGSQL_URL := postgresql://postgres@postgres:5432/maintenance_mode?serverVersion=16&charset=utf8

ensure-up-db: ensure-up
	$(COMPOSE) --profile db up -d --wait mysql postgres

test-with-db: ensure-up-db
	$(COMPOSE) exec -T -e 'MAINTENANCE_MODE_TEST_DATABASE_URL=$(DB_MYSQL_URL)' $(SERVICE_PHP) vendor/bin/phpunit --no-coverage --fail-on-skipped --group databases
	$(COMPOSE) exec -T -e 'MAINTENANCE_MODE_TEST_DATABASE_URL=$(DB_PGSQL_URL)' $(SERVICE_PHP) vendor/bin/phpunit --no-coverage --fail-on-skipped --group databases

test-coverage-with-db: ensure-up-db
	$(COMPOSE) exec -T -e 'MAINTENANCE_MODE_TEST_DATABASE_URL=$(DB_MYSQL_URL)' $(SERVICE_PHP) vendor/bin/phpunit --fail-on-skipped --group databases --coverage-text
	$(COMPOSE) exec -T -e 'MAINTENANCE_MODE_TEST_DATABASE_URL=$(DB_PGSQL_URL)' $(SERVICE_PHP) vendor/bin/phpunit --fail-on-skipped --group databases --coverage-text

test-coverage: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer test-coverage | tee coverage-php.txt
	sh .scripts/php-coverage-percent.sh coverage-php.txt

coverage-check: test-coverage
	@pct=$$(sed 's/\x1B\[[0-9;]*[A-Za-z]//g' coverage-php.txt | awk '/^[[:space:]]*Lines:[[:space:]]+/ { gsub(/%/, "", $$2); print $$2; exit }'); \
	awk -v p="$$pct" 'BEGIN { if (p+0 < 100) { printf "ERROR: PHP Lines coverage %s%% < 100%%\n", p; exit 1 } printf "Coverage check OK: %s%%\n", p }'

validate-translations: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) php .scripts/validate-translations.php

cs-check: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer cs-check

cs-fix: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer cs-fix

rector: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer rector

rector-dry: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer rector-dry

phpstan: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer phpstan

qa: ensure-up
	$(COMPOSE) exec $(SERVICE_PHP) composer qa

update: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer update --no-interaction

validate: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer validate --strict


check-twig-extra:
	@chmod +x .scripts/check-twig-extra.sh
	@./.scripts/check-twig-extra.sh

# Run Igor worker-state audit (REQ-CS-008)
igor: ensure-up
	$(COMPOSE) exec -T php composer igor
# REQ-MAKE-002: sequential chain, ensure-up first.
release-check:
	@$(MAKE) ensure-up
	@$(MAKE) check-no-cursor-coauthor
	@$(MAKE) check-open-prs
	@$(MAKE) check-twig-extra
	@$(MAKE) check-no-raw-html-form
	@$(MAKE) check-spec-inventory
	@$(MAKE) composer-sync
	@$(MAKE) cs-fix
	@$(MAKE) cs-check
	@$(MAKE) rector-dry
	@$(MAKE) phpstan
	@$(MAKE) igor
	@$(MAKE) validate-translations
	@$(MAKE) coverage-check
	@$(MAKE) release-check-demos

# REQ-REL-003: fail on unresolved open pull requests.
check-open-prs:
	@chmod +x .scripts/check-open-prs.sh
	@GH_REPO=nowo-tech/MaintenanceModeBundle ./.scripts/check-open-prs.sh

# REQ-TWIG-005: no raw <form>/<input>/<textarea>/<select> in bundle views or demo templates.
check-no-raw-html-form:
	@chmod +x .scripts/check-no-raw-html-form.sh
	@./.scripts/check-no-raw-html-form.sh

# REQ-SPECKIT-001: the Spec Kit inventory maps 100% of src/ (rows, no stale rows, totals).
check-spec-inventory:
	@chmod +x .scripts/check-spec-inventory.sh
	@./.scripts/check-spec-inventory.sh

release-check-demos:
	@if [ -f demo/Makefile ]; then $(MAKE) -C demo release-check; else echo "No demo/Makefile — skip release-check-demos"; fi

demo-smoke:
	@if [ -f demo/Makefile ]; then $(MAKE) -C demo demo-smoke; else echo "No demo/Makefile — skip demo-smoke"; fi

# REQ-DEMO-013: Playwright e2e + README screenshots (demo/symfony8)
test-e2e:
	$(MAKE) -C demo/symfony8 test-e2e

demo-screenshots:
	$(MAKE) -C demo/symfony8 demo-screenshots

composer-sync: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) composer validate --strict
	$(COMPOSE) exec -T $(SERVICE_PHP) composer install --no-interaction --prefer-dist

clean: ensure-up
	$(COMPOSE) exec -T $(SERVICE_PHP) sh -c "rm -rf vendor .phpunit.cache coverage coverage.xml .php-cs-fixer.cache"

assets:
	@echo "No frontend assets in this bundle."

check-no-cursor-coauthor:
	@chmod +x .scripts/check-no-cursor-coauthor.sh
	@./.scripts/check-no-cursor-coauthor.sh HEAD

strip-cursor-coauthor-from-history:
	@chmod +x .scripts/strip-cursor-coauthor-from-history.sh
	@./.scripts/strip-cursor-coauthor-from-history.sh main

setup-hooks:
	@chmod +x .githooks/pre-commit 2>/dev/null || true
	@chmod +x .githooks/commit-msg 2>/dev/null || true
	@git config core.hooksPath .githooks
	@echo "✅ Git hooks installed (.githooks — pre-commit + commit-msg for REQ-GIT-001)."


# REQ-MAKE-008: update-deps (REQ-MAKE-008)
BUNDLE_ROOT := $(abspath $(dir $(lastword $(MAKEFILE_LIST))))
# Optional: monorepo helper absent on standalone GitHub Actions checkout (REQ-MAKE-009).
-include $(BUNDLE_ROOT)/../.scripts/Makefile.update-deps.mk

twig-lint: ensure-up
	@$(COMPOSE) exec -T $(SERVICE_PHP) composer twig:lint || $(COMPOSE) exec -T $(SERVICE_PHP) ./vendor/bin/twig-cs-fixer lint --config=.twig-cs-fixer.php
