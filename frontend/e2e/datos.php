<?php

// Datos base de las pruebas de punta a punta (se carga con `artisan tinker` sobre la base de e2e/.tmp).
use App\Models\Cliente;
use App\Models\ConfiguracionSistema;
use App\Models\Departamento;
use App\Models\Producto;
use App\Models\Usuario;

$tmp = __DIR__.'/.tmp';
foreach ([
    'ruta_respaldo_local' => "$tmp/respaldos",
    'ruta_respaldo_usb' => '',
    'ruta_excel_maestro' => "$tmp/excel",
    'impresion_escpos_activa' => '0',
    'fondo_inicial_sugerido' => '10000',
] as $clave => $valor) {
    ConfiguracionSistema::updateOrCreate(['clave' => $clave], ['valor' => $valor]);
}

Usuario::create(['nombre' => 'Cajera Ana', 'username' => 'cajera', 'password' => 'cajera123', 'rol' => 'cajero', 'activo' => true]);

$coca = Departamento::where('nombre', 'Coca-Cola')->first();
Producto::create(['departamento_id' => $coca->id, 'codigo_barras' => '7441001', 'nombre' => 'Coca Cola 600ml',
    'precio_compra' => 600, 'precio_venta' => 1000, 'controlar_stock' => true, 'stock_actual' => 5, 'stock_minimo' => 0]);
Cliente::create(['nombre' => 'José Núñez', 'telefono' => '8888-0000']);
