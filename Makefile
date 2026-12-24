.DEFAULT_GOAL := help
.PHONY: help env up provision down reset wp lint test

help: ## List the targets
	@grep -E '^[a-z]+:.*##' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

env: ## Create .env with random secrets (never overwrites)
	bin/make-env.sh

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

lint: env ## Check the configuration
	docker compose config -q

test: ## Run all checks
	$(MAKE) lint
	tests/make-env.test.sh
	$(MAKE) up
	$(MAKE) provision
	tests/provision.test.sh
	npx playwright test
