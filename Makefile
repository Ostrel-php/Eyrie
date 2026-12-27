.DEFAULT_GOAL := help

# Containers run with the host user to keep file ownership on mounted volumes
export UID := $(shell id -u)
export GID := $(shell id -g)

DC = docker compose

# Runtime used by up, lint, test and smoke: fpm, frankenphp or frankenphp-worker
RUNTIME ?= fpm
UP_SERVICES = $(if $(filter fpm,$(RUNTIME)),fpm nginx,$(RUNTIME))
SMOKE_URL = $(if $(filter fpm,$(RUNTIME)),http://localhost:8081/,$(if $(filter frankenphp,$(RUNTIME)),http://localhost:8082/,http://localhost:8083/worker.php))
PHP = $(DC) exec -T --user $(UID):$(GID) $(RUNTIME)

.PHONY: help up down install install-lowest lint cs cs-fix stan deps bc qa test test-sqlite test-sqlite-lowest test-mysql test-mariadb test-mongodb smoke smoke-worker bench bench-documents shop shop-compare shop-bench shop-down recipe coverage docs docs-build docs-api docs-translations

help: ## Show available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

up: ## Start the database and the runtime (RUNTIME=fpm|frankenphp|frankenphp-worker, PHP_VERSION=8.4|8.5|8.6)
	$(DC) up --detach --build --wait db $(UP_SERVICES)

down: ## Stop the stack
	$(DC) --profile '*' down --remove-orphans

install: ## Install Composer dependencies
	$(DC) run --rm --no-deps php composer install --no-interaction --no-progress

install-lowest: ## Install the lowest versions of the dependencies allowed by composer.json
	$(DC) run --rm --no-deps php composer update --prefer-lowest --no-interaction --no-progress

lint: ## Check the syntax of the code with the PHP version of the runtime
	$(PHP) sh -c "find src -name '*.php' -print0 | xargs -0 -n1 php -l"

cs: ## Check the coding standard
	$(PHP) vendor/bin/php-cs-fixer check --diff

cs-fix: ## Fix the coding standard
	$(PHP) vendor/bin/php-cs-fixer fix

stan: ## Run static analysis
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G

deps: ## Check that every package used by the code is declared in composer.json
	$(PHP) vendor/bin/composer-require-checker check --config-file=composer-require-checker.json composer.json

# The optional integrations (Symfony, Laravel, Ostrel) are in require-dev: their classes must be found
bc: ## Report the breaks of the public API since the last tag (PHP 8.4 or 8.5)
	$(PHP) composer install --working-dir=tools/bc-check --no-interaction --no-progress
	$(PHP) tools/bc-check/check.sh $(BC_ARGS)

qa: lint cs stan deps test test-sqlite ## Run all quality checks

test: ## Run the test suite in the runtime container
	$(PHP) vendor/bin/phpunit

test-sqlite: ## Run the test suite on SQLite, in the version of PHP
	$(DC) exec -T --user $(UID):$(GID) --env DB_DSN=sqlite::memory: $(RUNTIME) vendor/bin/phpunit

test-mysql: ## Run the test suite on MySQL (MYSQL_VERSION=8.4|9.7)
	$(DC) up --detach --wait mysql
	$(DC) exec -T --user $(UID):$(GID) --env DB_DSN='mysql:host=mysql;dbname=eyrie;charset=utf8mb4' --env DB_USER=root --env DB_PASSWORD=eyrie $(RUNTIME) vendor/bin/phpunit $(TEST_ARGS)

test-mariadb: ## Run the test suite on MariaDB (MARIADB_VERSION=10.11|11.4|11.8|12.3)
	$(DC) up --detach --wait mariadb
	$(DC) exec -T --user $(UID):$(GID) --env DB_DSN='mysql:host=mariadb;dbname=eyrie;charset=utf8mb4' --env DB_USER=root --env DB_PASSWORD=eyrie $(RUNTIME) vendor/bin/phpunit $(TEST_ARGS)

MONGODB_URL = 'mongodb://mongodb:27017/?replicaSet=rs0'

test-mongodb: ## Run the tests of the document mapper (MONGODB_VERSION=8.0|9.0)
	$(DC) up --detach --wait mongodb
	$(DC) exec -T --user $(UID):$(GID) --env MONGODB_URL=$(MONGODB_URL) $(RUNTIME) vendor/bin/phpunit tests/Document $(TEST_ARGS)

# The image of Debian 12 has the lowest supported version of SQLite, and no pdo_pgsql extension
test-sqlite-lowest: ## Run the database tests on SQLite 3.40
	docker run --rm --user $(UID):$(GID) --volume $(CURDIR):/app --workdir /app --env DB_DSN=sqlite::memory: --env HOME=/tmp php:8.4-cli-bookworm vendor/bin/phpunit --cache-directory=/tmp/phpunit --filter 'IntegrationTest|Sqlite|ConnectionFactoryTest|OstrelBridgeTest'

smoke: ## Check that the runtime answers a query over HTTP
	curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-all-errors '$(SMOKE_URL)?min=30' | grep '"users":\[{"id":1,"email":"admin@example.com"}'

smoke-worker: ## Check that no state leaks between requests in worker mode, and that memory stays stable
	tests/Worker/smoke.sh

bench: ## Compare Eyrie with Doctrine ORM on the same PostgreSQL tables (bench schema)
	$(DC) run --rm php composer install --working-dir=bench/doctrine --no-interaction --no-progress --quiet
	$(DC) run --rm php php bench/doctrine/run.php

bench-documents: ## Compare the document mapper with Doctrine MongoDB ODM on the same collections
	$(DC) up --detach --wait mongodb
	$(DC) run --rm --no-deps php composer install --working-dir=bench/documents --no-interaction --no-progress --quiet
	$(DC) run --rm --no-deps --env MONGODB_URL=$(MONGODB_URL) php php bench/documents/run.php

# The same Symfony application written with Eyrie and with Doctrine: bench/shop/README.md
SHOP = $(DC) --file bench/shop/compose.yaml
SIZE ?= 1

shop: ## Start both applications on http://localhost:8091 and 8092, with 5.5 million rows (SIZE=10: ten times more)
	$(SHOP) run --rm php sh -ec 'for app in eyrie doctrine; do (cd $$app && composer install --no-dev --optimize-autoloader --no-interaction --no-progress); done; eyrie/bin/console eyrie:migrations:run'
	$(SHOP) exec -T db psql --username=shop --dbname=shop --quiet --set=size=$(SIZE) --file=/data/seed.sql
	$(SHOP) up --detach --build
	$(SHOP) restart eyrie-fpm doctrine-fpm eyrie-worker doctrine-worker
	$(SHOP) restart nginx

shop-compare: ## Check that both applications give the same answers
	$(SHOP) up --detach
	$(SHOP) run --rm php php compare.php

shop-bench: ## Compare their performance, one server at a time (ROUNDS=5, BENCH_ARGS="--only=export"): about 20 minutes
	bench/shop/bench.sh $(BENCH_ARGS)

shop-down: ## Remove both applications and their data
	$(SHOP) down --volumes

recipe: ## Compile the Flex recipe into var/recipes, to publish in Ostrel-php/eyrie-recipes
	$(PHP) sh -c "rm -rf var/recipes && php recipe/compile.php var/recipes"

docs: ## Serve the documentation site on http://localhost:4321/Eyrie/
	$(DC) run --rm --service-ports docs sh -c "npm ci && npm run dev -- --host 0.0.0.0"

docs-build: ## Build the documentation site and check its links
	$(DC) run --rm docs sh -c "npm ci && npm run build"

# One run per database, then merged: the code of a dialect only runs on its database
COVERAGE_MIN ?= 92
COVER = $(DC) run --rm --user $(UID):$(GID) $(1) php php -d pcov.enabled=1 vendor/bin/phpunit --no-progress --coverage-php var/coverage/$(2).cov
MYSQL_ENV = --env DB_USER=root --env DB_PASSWORD=eyrie --env DB_DSN='mysql:host=$(1);dbname=eyrie;charset=utf8mb4'

coverage: ## Measure the code coverage on the four databases and MongoDB: var/coverage/html, and a failure under COVERAGE_MIN percent
	rm -rf var/coverage && mkdir -p var/coverage
	$(DC) up --detach --wait db mysql mariadb
	$(call COVER,,pgsql)
	$(call COVER,--env DB_DSN=sqlite::memory:,sqlite)
	$(call COVER,$(call MYSQL_ENV,mysql),mysql)
	$(call COVER,$(call MYSQL_ENV,mariadb),mariadb)
	$(DC) up --detach --wait mongodb
	$(call COVER,--env MONGODB_URL=$(MONGODB_URL),mongodb) tests/Document
	$(DC) run --rm --no-deps --user $(UID):$(GID) php vendor/bin/phpcov merge --html var/coverage/html --clover var/coverage/clover.xml var/coverage
	$(DC) run --rm --no-deps --user $(UID):$(GID) php php tools/coverage/badge.php var/coverage/clover.xml var/coverage/coverage.json $(COVERAGE_MIN)

docs-api: ## Write the API reference, docs/api, from the docblocks of the public classes
	$(PHP) php tools/api-docs/generate.php

docs-translations: ## List the translations to update after a change of their English page
	$(DC) run --rm --no-deps --env GITHUB_ACTIONS docs node scripts/check-translations.mjs
