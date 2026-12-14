.DEFAULT_GOAL := help

# Containers run with the host user to keep file ownership on mounted volumes
export UID := $(shell id -u)
export GID := $(shell id -g)

DC = docker compose

.PHONY: help test docs docs-build docs-translations

help: ## Show available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

test: ## Run the test suite (PHP_VERSION=8.5 make test for another version)
	$(DC) run --rm php vendor/bin/phpunit

docs: ## Serve the documentation site on http://localhost:4321/Eyrie/
	$(DC) run --rm --service-ports docs sh -c "npm ci && npm run dev -- --host 0.0.0.0"

docs-build: ## Build the documentation site and check its links
	$(DC) run --rm docs sh -c "npm ci && npm run build"

docs-translations: ## List the translations to update after a change of their English page
	$(DC) run --rm --no-deps --env GITHUB_ACTIONS docs node scripts/check-translations.mjs
