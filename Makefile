.PHONY: up down build sh test test-front lint migrate logs ci

COMPOSE = docker compose
APP     = $(COMPOSE) exec -T app
NODE    = $(COMPOSE) run --rm --no-deps -T frontend

up:
	$(COMPOSE) up -d

down:
	$(COMPOSE) down

build:
	$(COMPOSE) build
	$(COMPOSE) run --rm --no-deps -T frontend sh -c "npm ci && npm run build"

sh:
	$(COMPOSE) exec app sh

test:
	$(APP) php artisan test

test-front:
	$(NODE) sh -c "npm ci && npm test"

lint:
	$(APP) ./vendor/bin/pint --test

migrate:
	$(APP) php artisan migrate --force

logs:
	$(COMPOSE) logs -f --tail=100

ci: lint test test-front
