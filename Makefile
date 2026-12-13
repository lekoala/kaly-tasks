PHP ?= php
COMPOSER_BIN ?= composer
MAGO ?= vendor/bin/mago
PHPSTAN ?= vendor/bin/phpstan
PHPUNIT ?= vendor/bin/phpunit
DOCKER_COMPOSE ?= docker compose

.PHONY: help install update check test test-suite test-sqlite phpunit phpstan lint format format-check bench bench-reserve docker-up docker-down

help:
	@echo make install       Install Composer dependencies
	@echo make update        Update Composer dependencies
	@echo make check         Run format/lint/static analysis
	@echo make test          Run the full gate against the configured stores
	@echo make test-sqlite   Run the PHPUnit suite with only SQLite
	@echo make bench         Run the latency benchmark
	@echo make bench-reserve Run the multi-queue reservation benchmark
	@echo make docker-up     Start the PostgreSQL/MySQL test services
	@echo make docker-down   Stop the Docker test services
	@echo make format        Rewrite PHP files with Mago

install:
	$(COMPOSER_BIN) install --no-interaction --no-progress --prefer-dist

update:
	$(COMPOSER_BIN) update --no-interaction --no-progress --prefer-dist

check: format-check lint phpstan

test: format-check lint phpstan test-suite

test-suite:
	$(PHP) -d zend.assertions=1 $(PHPUNIT)

test-sqlite:
	KALY_TASKS_PGSQL_DSN="" KALY_TASKS_MYSQL_DSN="" $(PHP) -d zend.assertions=1 $(PHPUNIT)

phpunit: test-suite

phpstan:
	$(PHP) $(PHPSTAN) analyse src tests --memory-limit=-1

lint:
	$(PHP) $(MAGO) lint --minimum-report-level warning

format:
	$(PHP) $(MAGO) fmt

format-check:
	$(PHP) $(MAGO) fmt --check

bench:
	$(PHP) bench/run.php

bench-reserve:
	$(PHP) bench/reserve.php

docker-up:
	$(DOCKER_COMPOSE) up -d

docker-down:
	$(DOCKER_COMPOSE) down
