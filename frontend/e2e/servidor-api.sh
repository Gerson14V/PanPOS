#!/usr/bin/env bash
# Backend real para las pruebas de punta a punta (puerto 8020) sobre la base de e2e/.tmp.
# CACHE_STORE=array: el límite de 10 ingresos por minuto no se acumula entre pruebas.
set -euo pipefail
E2E="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
"$E2E/reiniciar-base.sh"
cd "$E2E/../../backend"
exec env DB_CONNECTION=sqlite DB_DATABASE="$E2E/.tmp/database.sqlite" CACHE_STORE=array \
  php -q -S 127.0.0.1:8020 -t public server.php
