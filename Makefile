.PHONY: up down build sh test check-runtime-env test-front lint migrate db-bootstrap logs ci

COMPOSE = docker compose
APP     = $(COMPOSE) exec -T app
# Conteneur ponctuel portant le compte migrateur (absent des conteneurs app/queue/scheduler).
TOOLS   = $(COMPOSE) run --rm --no-deps -T tools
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

test: check-runtime-env
	$(TOOLS) php artisan test

# Les conteneurs d'execution ne doivent ni porter DB_MIGRATOR_PASSWORD ni enregistrer la connexion pgsql_migrator.
check-runtime-env:
	@for s in app queue scheduler; do \
	  $(COMPOSE) exec -T $$s sh -c 'test -z "$$DB_MIGRATOR_PASSWORD"' || { echo "ERREUR : $$s porte DB_MIGRATOR_PASSWORD"; exit 1; }; \
	done
	@$(APP) php -r 'require "vendor/autoload.php"; $$a = require "bootstrap/app.php"; $$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); exit(config("database.connections.pgsql_migrator") === null ? 0 : 1);' \
	  || { echo "ERREUR : pgsql_migrator est enregistree dans le conteneur app"; exit 1; }
	@echo "runtime : aucun compte migrateur"

test-front:
	$(NODE) sh -c "npm ci && npm test"

lint:
	$(APP) ./vendor/bin/pint --test

# Migrations via le compte proprietaire (le compte applicatif n'a pas le droit de DDL).
migrate:
	$(TOOLS) php artisan migrate --force --database=pgsql_migrator

# Cree/met a jour les comptes SQL sur un cluster existant (idempotent) ; migrate ensuite.
# Si le conteneur postgres date d'avant l'ajout de DB_APP_PASSWORD : `docker compose up -d postgres` d'abord.
db-bootstrap:
	$(COMPOSE) exec -T postgres sh /docker-entrypoint-initdb.d/02-bootstrap-roles.sh

logs:
	$(COMPOSE) logs -f --tail=100

ci: lint test test-front
