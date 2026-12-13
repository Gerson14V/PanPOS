#!/usr/bin/env bash
# Pruebas de punta a punta: deja una base SQLite de prueba nueva en e2e/.tmp (nunca la de desarrollo).
set -euo pipefail
E2E="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
T="$E2E/.tmp"
mkdir -p "$T/respaldos" "$T/excel" "$T/usb"
rm -f "$T"/database.sqlite*
touch "$T/database.sqlite"
cd "$E2E/../../backend"
export DB_CONNECTION=sqlite DB_DATABASE="$T/database.sqlite" CACHE_STORE=array
php artisan migrate:fresh --seed --force --no-interaction >/dev/null
php artisan tinker --execute="require '$E2E/datos.php';" >/dev/null
