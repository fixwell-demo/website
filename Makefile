.DEFAULT_GOAL := help
.PHONY: help env deps up provision down reset wp export-templates lint test test-php test-php-integration image test-image

help: ## List the targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  %-17s %s\n", $$1, $$2}'

env: ## Create .env with random secrets (never overwrites)
	bin/make-env.sh

# Stamp files: reinstall only when a lockfile changes.
vendor/.installed: composer.json composer.lock
	composer install --no-interaction --no-progress
	@touch $@

node_modules/.installed: package.json package-lock.json
	npm ci
	@touch $@

PLUGIN_DIR := wp-content/plugins/fixwell-connect

$(PLUGIN_DIR)/vendor/.installed: $(PLUGIN_DIR)/composer.json $(PLUGIN_DIR)/composer.lock
	composer install --working-dir=$(PLUGIN_DIR) --no-interaction --no-progress
	@touch $@

# CI adds --with-deps, which installs the browser's system packages.
PLAYWRIGHT_INSTALL_ARGS ?=

deps: vendor/.installed node_modules/.installed $(PLUGIN_DIR)/vendor/.installed ## Install the development tools
	npx playwright install $(PLAYWRIGHT_INSTALL_ARGS) chromium

up: env $(PLUGIN_DIR)/vendor/.installed ## Start WordPress, the database and the mock receiver
	docker compose up -d --wait db wordpress mock-receiver

provision: ## Install and configure the site
	docker compose run --rm wpcli bash /provision/provision.sh

down: ## Stop the stack, keep the data
	docker compose down

reset: env ## Delete all data, then start and provision again
	docker compose down -v
	$(MAKE) up
	$(MAKE) provision

wp: ## Run WP-CLI: make wp cmd="plugin list"
	docker compose run --rm wpcli wp $(cmd)

export-templates: ## Write the Elementor pages back to provision/elementor/templates
	@set -e; slugs="$$(awk -F '\t' '$$4 == "elementor" { print $$1 }' provision/content/pages.tsv)"; \
	for slug in $$slugs; do \
		file="provision/elementor/templates/$$slug.json"; \
		json="$$(docker compose --progress quiet run --rm -T wpcli \
			wp eval-file /provision/elementor/export.php "$$slug")"; \
		printf '%s\n' "$$json" >"$$file"; \
		echo "exported $$file"; \
	done

lint: env vendor/.installed ## Check the PHP, the shell scripts and the Compose file
	vendor/bin/phpcs
	docker run --rm -v "$(CURDIR)/bin:/mnt/bin:ro" -v "$(CURDIR)/provision:/mnt/provision:ro" \
		-v "$(CURDIR)/tests:/mnt/tests:ro" -v "$(CURDIR)/deploy:/mnt/deploy:ro" \
		koalaman/shellcheck:v0.12.0 bin/*.sh provision/*.sh tests/*.sh deploy/*.sh
	docker compose config -q

# PHPUnit 9 exits 0 when it finds no tests: require a summary that counts at least one.
define run_tests
status=0; out="$$($(1))" || status=$$?; printf '%s\n' "$$out"; [ $$status -eq 0 ] || exit $$status; \
	printf '%s\n' "$$out" | grep -Eq '^(OK \(|Tests: )[1-9]' || { echo 'No tests ran.' >&2; exit 1; }
endef

test-php: $(PLUGIN_DIR)/vendor/.installed ## Run the plugin's PHP tests (needs the stack: make up)
	cd $(PLUGIN_DIR) && $(call run_tests,vendor/bin/phpunit --testsuite unit)
	$(MAKE) test-php-integration

# The WordPress test library empties the tables it uses, so it gets a database of its own (the name
# is also in tests/integration/wp-tests-config.php). It is created when missing and then kept, next
# to the site's database in the db volume. The root password is only read inside the db container.
TEST_DB := wordpress_test

test-php-integration: $(PLUGIN_DIR)/vendor/.installed
	@running="$$(docker compose ps --status running --services)"; \
	for service in db wordpress; do \
		echo "$$running" | grep -qx "$$service" || { echo "The stack is not running: run 'make up' first." >&2; exit 1; }; \
	done
	@set -eu; \
	user="$$(docker compose exec -T db sh -c 'printf %s "$$MARIADB_USER"')"; \
	echo "CREATE DATABASE IF NOT EXISTS $(TEST_DB); GRANT ALL PRIVILEGES ON $(TEST_DB).* TO '$$user'@'%';" \
		| docker compose exec -T db sh -c 'MYSQL_PWD="$$MARIADB_ROOT_PASSWORD" exec mariadb -uroot'; \
	FIXWELL_RUNS_SCHEMA="$$(cat contracts/runs.schema.json)"; export FIXWELL_RUNS_SCHEMA; \
	$(call run_tests,docker compose run --rm -T --no-deps -e FIXWELL_RUNS_SCHEMA -w /var/www/html/$(PLUGIN_DIR) wpcli \
		php vendor/bin/phpunit --testsuite integration --bootstrap tests/integration/bootstrap.php)

test: deps ## Run all checks
	$(MAKE) lint
	tests/make-env.test.sh
	node --test tests/showcase.test.mjs
	node --test tests/contracts.test.mjs
	$(MAKE) up
	$(MAKE) test-php
	$(MAKE) provision
	tests/provision.test.sh
	port="$$(sed -n 's/^MOCK_RECEIVER_PORT=//p' .env)"; \
	WP_HOME="$$(sed -n 's/^WP_HOME=//p' .env)" MOCK_RECEIVER_URL="http://127.0.0.1:$${port:-8081}" \
		npx playwright test

# CI sets the commit SHA.
IMAGE_TAG ?= local

image: ## Build the production image
	docker build -f deploy/Dockerfile -t ghcr.io/fixwell-demo/website:$(IMAGE_TAG) .

test-image: image ## Start the production image and check it (needs node_modules)
	tests/deploy.test.sh
