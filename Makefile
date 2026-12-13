PHP ?= php
MAGO ?= vendor/bin/mago
KALY_TESTS ?= vendor/bin/kaly-tests
DOCKER_COMPOSE ?= docker compose -f compose.test.yml

.PHONY: help install check test test-suite test-assertions test-no-assertions test-unit test-unit-no-assertions test-schema-blog test-schema-postgres test-dx026 format format-check lint analyze bench bench-provisioning example-blog example-typed-blog test-docker docker-down

help:
	@echo make install              Install Composer dependencies
	@echo make check                Run format/lint/analyze and unit tests
	@echo make test                 Run format/lint/analyze and the default SQLite suite
	@echo make test-suite           Run only kaly-tests with the default configuration
	@echo make test-assertions      Run the default suite with zend.assertions=1
	@echo make test-no-assertions   Run the default suite with zend.assertions=-1
	@echo make test-docker          Run the disposable SQLite/PostgreSQL/MySQL matrix
	@echo make docker-down          Stop the disposable Docker matrix services
	@echo make format               Rewrite PHP files with Mago

install:
	composer install

check: format-check lint analyze test-unit

test: format-check lint analyze test-suite

test-suite:
	$(PHP) $(KALY_TESTS)

test-assertions:
	$(PHP) -d zend.assertions=1 $(KALY_TESTS)

test-no-assertions:
	$(PHP) -d zend.assertions=-1 $(KALY_TESTS)

test-unit:
	$(PHP) $(KALY_TESTS) --tests=tests/unit

test-unit-no-assertions:
	$(PHP) -d zend.assertions=-1 $(KALY_TESTS) --tests=tests/unit

test-schema-blog:
	$(PHP) $(KALY_TESTS) --tests=tests/schema-blog

test-schema-postgres:
	$(PHP) scripts/test-blog-postgres.php

test-dx026:
	$(PHP) experiments/dx-026/generate.php --check
	$(PHP) experiments/dx-026/verify.php

format:
	$(PHP) $(MAGO) fmt

format-check:
	$(PHP) $(MAGO) fmt --check

lint:
	$(PHP) $(MAGO) lint --minimum-report-level warning

analyze:
	$(PHP) $(MAGO) analyze

bench:
	$(PHP) benchmarks/boot.php

bench-provisioning:
	$(PHP) experiments/provisioning/benchmark.php

example-blog:
	$(PHP) examples/blog.php

example-typed-blog:
	$(PHP) examples/typed-blog.php

test-docker:
	$(DOCKER_COMPOSE) run --rm --build php
	$(DOCKER_COMPOSE) down

docker-down:
	$(DOCKER_COMPOSE) down
