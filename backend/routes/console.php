<?php

use App\Services\ProductosCsvService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lo lanza Configuración > Productos: importar / exportar como proceso aparte
Artisan::command('panpos:productos-csv {accion} {usuario?}', function (ProductosCsvService $productosCsv, string $accion, ?string $usuario = null) {
    if (! in_array($accion, ['exportar', 'analizar', 'aplicar'], true)) {
        $this->error('Acción inválida: use exportar, analizar o aplicar.');

        return 1;
    }

    $tarea = $productosCsv->ejecutar($accion, $usuario ? (int) $usuario : null);
    if ($tarea['estado'] === 'error') {
        $this->error($tarea['error']);

        return 1;
    }
    $this->info("Tarea {$accion} terminada.");

    return 0;
})->purpose('Exportar, analizar o aplicar la importación del catálogo de productos en CSV');
