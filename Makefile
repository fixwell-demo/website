.DEFAULT_GOAL := help
.PHONY: help env deps up provision down reset wp export-templates lint test image test-image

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

# CI adds --with-deps, which installs the browser's system packages.
PLAYWRIGHT_INSTALL_ARGS ?=

deps: vendor/.installed node_modules/.installed ## Install the development tools
	npx playwright install $(PLAYWRIGHT_INSTALL_ARGS) chromium

up: env ## Start WordPress and the database
	docker compose up -d --wait db wordpress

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
	@if command -v shellcheck >/dev/null 2>&1; then \
		set -x; shellcheck bin/*.sh provision/*.sh tests/*.sh deploy/*.sh; \
	else \
		set -x; docker run --rm -v "$(CURDIR)/bin:/mnt/bin:ro" -v "$(CURDIR)/provision:/mnt/provision:ro" \
			-v "$(CURDIR)/tests:/mnt/tests:ro" -v "$(CURDIR)/deploy:/mnt/deploy:ro" \
			koalaman/shellcheck:v0.12.0 bin/*.sh provision/*.sh tests/*.sh deploy/*.sh; \
	fi
	docker compose config -q

test: deps ## Run all checks
	$(MAKE) lint
	tests/make-env.test.sh
	node --test tests/showcase.test.mjs
	$(MAKE) up
	$(MAKE) provision
	tests/provision.test.sh
	WP_HOME="$$(sed -n 's/^WP_HOME=//p' .env)" npx playwright test

# CI sets the commit SHA.
IMAGE_TAG ?= local

image: ## Build the production image
	docker build -f deploy/Dockerfile -t ghcr.io/fixwell-demo/website:$(IMAGE_TAG) .

test-image: image ## Start the production image and check it (needs node_modules)
	tests/deploy.test.sh
