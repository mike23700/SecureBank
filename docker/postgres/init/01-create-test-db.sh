#!/bin/sh
# Cree la base de test a la premiere initialisation du volume.
set -e
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres <<-SQL
    CREATE DATABASE securebank_test OWNER "$POSTGRES_USER";
SQL
