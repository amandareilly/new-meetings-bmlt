COMMIT := $(shell git rev-parse --short=8 HEAD)
ZIP_FILENAME := $(or $(ZIP_FILENAME), $(shell basename "$$PWD").zip)
BUILD_DIR := $(or $(BUILD_DIR),"build")
# Folder inside the zip, so WordPress installs it as wp-content/plugins/new-meetings-bmlt whatever the zip is
# called. ZIP_PREFIX= (empty) builds a flat zip, which bmlt-wordpress-deploy's deploy-wordpress.sh expects.
ZIP_PREFIX ?= new-meetings-bmlt/
VENDOR_AUTOLOAD := vendor/autoload.php
COMPOSE_TEST := docker compose -f docker-compose.test.yml

help:  ## Print the help documentation
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m %s\n", $$1, $$2}'

.PHONY: build
build:  ## Build
	git archive --format=zip --prefix=$(ZIP_PREFIX) --output=${ZIP_FILENAME} $(COMMIT)
	mkdir -p ${BUILD_DIR} && mv ${ZIP_FILENAME} ${BUILD_DIR}/

.PHONY: clean
clean:  ## clean
	rm -rf build dist

$(VENDOR_AUTOLOAD):
	composer install --prefer-dist --no-progress

.PHONY: composer
composer: $(VENDOR_AUTOLOAD) ## Runs composer install

.PHONY: lint
lint: composer ## PHP Lint (phpcs + core purity check)
	vendor/squizlabs/php_codesniffer/bin/phpcs
	bash bin/check-core-purity.sh

.PHONY: lint-fix
lint-fix: composer ## PHP Lint Fix
	vendor/squizlabs/php_codesniffer/bin/phpcbf

.PHONY: dev
dev:  ## Docker up
	docker compose up

.PHONY: test-unit
test-unit:  ## Run the pure unit suite (local PHP, else php:8.0-cli in Docker)
ifeq ($(shell command -v php 2> /dev/null),)
	docker run --rm -v "$(CURDIR)":/app -w /app php:8.0-cli vendor/bin/phpunit -c phpunit-unit.xml
else
	vendor/bin/phpunit -c phpunit-unit.xml
endif

.PHONY: test
test:  ## Run the integration suites in Docker: default, crouton group, multisite group
	$(COMPOSE_TEST) run --rm --build test --exclude-group crouton,ms-required
	$(COMPOSE_TEST) run --rm -e NM_WITH_CROUTON=1 test --group crouton
	$(COMPOSE_TEST) run --rm -e WP_TESTS_MULTISITE=1 test --group ms-required
	$(COMPOSE_TEST) down

.PHONY: test-clean
test-clean:  ## Remove test containers and images
	$(COMPOSE_TEST) down --rmi local --volumes

.PHONY: fixtures
fixtures:  ## Capture live BMLT fixtures (needs curl and jq; run on a machine that can reach the root server)
	bash bin/capture-fixtures.sh

.PHONY: fixtures-derived
fixtures-derived:  ## Rebuild tests/fixtures/derived from tests/fixtures/live
	php bin/build-fixtures.php

.PHONY: fixture-checks
fixture-checks:  ## Print the capture "checks" block from the committed live fixtures (no network)
	php bin/fixture-checks.php
