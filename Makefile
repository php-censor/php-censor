PHP?=php8.4
COMPOSER=/usr/local/bin/composer
COMPOSE_TEST_FILE=docker-compose.test.yml
MYSQL_TEST_PORT?=33061
POSTGRESQL_TEST_PORT?=54321

php-info:
	@echo "Default PHP version: $(PHP) (Run with custom PHP version: make install PHP=php8.5).\n";

list: php-info ## List
	@sed -rn 's/^([a-zA-Z_-]+):.*?## (.*)$$/"\1" "\2"/p' < $(MAKEFILE_LIST) | xargs printf "%-20s%s\n"

install: php-info ## Install dependencies (make install PHP=php8.5)
	@if [ ! -d "vendor" ]; then $(PHP) $(COMPOSER) install; fi;

install-force: php-info ## Force install dependencies (make install PHP=php8.5)
	$(PHP) $(COMPOSER) install

update: php-info ## Update dependencies
	@$(PHP) $(COMPOSER) update

tests-unit: php-info install ## Run PHPUnit unit tests without database tests
	$(PHP) vendor/bin/phpunit --configuration=phpunit.xml.dist

tests-unit-coverage: php-info install ## Run PHPUnit unit tests without database tests
	$(PHP) vendor/bin/phpunit --configuration=phpunit.xml.dist --coverage-text --coverage-html=tests/runtime/coverage

tests: php-info install up-test-dbs ## Run all PHPUnit tests including database tests (starts MySQL and PostgreSQL in Docker)
	SKIP_DB_TESTS=0 MYSQL_PORT=$(MYSQL_TEST_PORT) POSTGRESQL_PORT=$(POSTGRESQL_TEST_PORT) $(PHP) vendor/bin/phpunit --configuration=phpunit.xml.dist

tests-coverage: php-info install up-test-dbs ## Run all PHPUnit tests including database tests (starts MySQL and PostgreSQL in Docker)
	SKIP_DB_TESTS=0 MYSQL_PORT=$(MYSQL_TEST_PORT) POSTGRESQL_PORT=$(POSTGRESQL_TEST_PORT) $(PHP) vendor/bin/phpunit --configuration=phpunit.xml.dist --coverage-text --coverage-html=tests/runtime/coverage

up-test-dbs: ## Start test databases (MySQL and PostgreSQL) in Docker
	@MYSQL_TEST_PORT=$(MYSQL_TEST_PORT) POSTGRESQL_TEST_PORT=$(POSTGRESQL_TEST_PORT) docker compose --file "docker/$(COMPOSE_TEST_FILE)" up --detach --wait

down-test-dbs: ## Stop test databases (MySQL and PostgreSQL) in Docker and remove their data
	@docker compose --file "docker/$(COMPOSE_TEST_FILE)" down --volumes

mutation-test: php-info install ## Run Infection mutation tests
	$(PHP) vendor/bin/infection --threads=4 --show-mutations -vvv

code-style-fix: php-info install ## Fix code style
	$(PHP) vendor/bin/php-cs-fixer fix --allow-risky=yes --diff

psalm: php-info install ## Run Psalm check
	$(PHP) vendor/bin/psalm --config=psalm.xml.dist --show-info=false

rector: php-info install ## Run Rector check
	$(PHP) vendor/bin/rector --dry-run --clear-cache

rector-fix: php-info install ## Run Rector fix
	$(PHP) vendor/bin/rector --clear-cache

run-worker: php-info install ## Run PHP Censor worker
	$(PHP) bin/console php-censor:worker -v

.PHONY: php-info list install install-force update tests-unit tests-unit-coverage tests tests-coverage up-test-dbs down-test-dbs mutation-test code-style-fix psalm rector rector-fix run-worker
.DEFAULT_GOAL := list
