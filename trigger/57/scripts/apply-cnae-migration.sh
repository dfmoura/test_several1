#!/usr/bin/env bash
# Aplica migration CNAE/QSA (empresas + parceiros). Rode no host com Docker.
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose exec -T api php artisan migrate --force
docker compose exec -T api php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$cols = Illuminate\Support\Facades\Schema::getColumnListing("parceiros");
foreach (["cnae","cnae_descricao","cnaes_secundarios"] as $c) {
  echo in_array($c, $cols, true) ? "OK parceiros.$c\n" : "MISSING parceiros.$c\n";
}
$colsE = Illuminate\Support\Facades\Schema::getColumnListing("empresas");
foreach (["cnae_descricao","cnaes_secundarios"] as $c) {
  echo in_array($c, $colsE, true) ? "OK empresas.$c\n" : "MISSING empresas.$c\n";
}
'
echo "Pronto — salve o cliente de novo."
