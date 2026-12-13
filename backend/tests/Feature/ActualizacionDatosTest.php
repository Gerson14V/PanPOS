<?php

namespace Tests\Feature;

use App\Models\TurnoCaja;
use App\Models\Usuario;
use App\Services\BackupService;
use App\Services\ReporteExcelDiarioService;
use App\Services\TurnoCajaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Prueba de actualización: una base como la de una panadería en uso (4 meses de ventas, turnos,
 * fiados, abonos, préstamos, anulaciones y tickets en espera descartados) con el esquema de la
 * versión instalada; se aplican las migraciones nuevas y se verifica que no se pierde ni cambia
 * ningún dato y que todo sigue funcionando. Usa un archivo SQLite temporal, no la base de memoria.
 */
class ActualizacionDatosTest extends TestCase
{
    /** Primera migración que la caja instalada (1.1.9 a 1.2.1) todavía no tiene. */
    private const PRIMERA_MIGRACION_NUEVA = '2026_12_11_000002_add_efectivo_dejado_caja_to_turnos_caja';

    private string $archivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->archivo = storage_path('framework/testing/actualizacion_'.uniqid().'.sqlite');
        File::ensureDirectoryExists(dirname($this->archivo));
        touch($this->archivo);
        // El Excel diario va a una carpeta temporal propia (si la ruta no existe se escribiría como archivo)
        File::ensureDirectoryExists(storage_path('framework/testing/excel_actualizacion'));
        config(['database.connections.sqlite.database' => $this->archivo]);
        DB::purge('sqlite');
        DB::statement('PRAGMA journal_mode = WAL');
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        foreach (glob($this->archivo.'*') ?: [] as $f) {
            @unlink($f);
        }
        File::deleteDirectory(storage_path('framework/testing/respaldos_actualizacion'));
        File::deleteDirectory(storage_path('framework/testing/excel_actualizacion'));
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Huella de cada tabla con las columnas que existían antes de migrar. */
    private function huellas(array $columnasPorTabla): array
    {
        $h = [];
        foreach ($columnasPorTabla as $tabla => $columnas) {
            $filas = DB::table($tabla)->select($columnas)->orderBy($columnas[0])->get()->map(fn ($f) => (array) $f)->all();
            $h[$tabla] = [count($filas), md5(json_encode($filas))];
        }

        return $h;
    }

    private function cargarMesesDeDatos(): array
    {
        mt_srand(2026);
        $ahora = now();
        $usuarios = [
            DB::table('usuarios')->insertGetId(['nombre' => 'Dueño', 'username' => 'admin', 'password' => bcrypt('admin123'), 'rol' => 'admin', 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]),
            DB::table('usuarios')->insertGetId(['nombre' => 'Cajera Mañana', 'username' => 'manana', 'password' => bcrypt('1234'), 'rol' => 'cajero', 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]),
            DB::table('usuarios')->insertGetId(['nombre' => 'Cajero Tarde', 'username' => 'tarde', 'password' => bcrypt('1234'), 'rol' => 'cajero', 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]),
        ];
        foreach (['nombre_negocio' => 'Panadería', 'fondo_inicial_sugerido' => '20000', 'ruta_respaldo_local' => '', 'ruta_excel_maestro' => storage_path('framework/testing/excel_actualizacion')] as $c => $v) {
            DB::table('configuracion_sistema')->insert(['clave' => $c, 'valor' => $v, 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
        $deps = collect(['Panadería Propia', 'Repostería', 'Coca-Cola', 'Dos Pinos', 'Abarrotes', 'Bimbo'])
            ->map(fn ($n) => DB::table('departamentos')->insertGetId(['nombre' => $n, 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]));
        $productos = [];
        for ($i = 1; $i <= 40; $i++) {
            $controla = $i > 15;
            $precio = [300, 500, 650, 900, 1200, 1500, 2350][$i % 7];
            $productos[] = ['id' => DB::table('productos')->insertGetId([
                'departamento_id' => $deps[$i % 6], 'codigo_barras' => $i <= 15 ? sprintf('%02d', $i) : '744'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
                'nombre' => "Producto $i ñandú \"$i\"", 'precio_compra' => round($precio * 0.6, 2), 'precio_venta' => $precio,
                'controlar_stock' => $controla, 'stock_actual' => $controla ? 500 : 0, 'stock_minimo' => $i % 4, 'mostrar_boton_rapido' => $i <= 8,
                'activo' => $i !== 40, 'created_at' => $ahora, 'updated_at' => $ahora]), 'precio' => $precio, 'costo' => round($precio * 0.6, 2)];
        }
        $clientes = collect(range(1, 20))->map(fn ($i) => DB::table('clientes')->insertGetId(['nombre' => "Cliente $i Peña", 'telefono' => "8888-00$i", 'saldo_deudor' => 0, 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]))->all();

        $ticket = 0;
        $inicio = now()->subDays(120)->startOfDay();
        for ($d = 0; $d < 120; $d++) {
            $dia = $inicio->copy()->addDays($d);
            $numeroDia = 0;
            foreach ([[6, 13], [13, 20]] as $n => [$abre, $cierra]) {
                $apertura = $dia->copy()->setTime($abre, 0);
                $cierre = $dia->copy()->setTime($cierra, 0);
                $fondo = 20000;
                $turno = DB::table('turnos_caja')->insertGetId(['usuario_id' => $usuarios[1 + $n], 'numero_dia' => $n + 1, 'fecha_apertura' => $apertura,
                    'fecha_cierre' => $cierre, 'estado' => 'cerrado', 'monto_inicial' => $fondo, 'created_at' => $apertura, 'updated_at' => $cierre]);
                $efectivo = $fondo;
                for ($v = 0; $v < 15; $v++) {
                    $hora = $apertura->copy()->addMinutes(20 * $v + mt_rand(0, 15));
                    $ticket++;
                    $numeroDia++;
                    $estado = mt_rand(1, 40) === 1 ? 'anulada' : (mt_rand(1, 60) === 1 ? 'en_espera_descartada' : 'completada');
                    $total = 0;
                    $lineas = [];
                    foreach (range(1, mt_rand(1, 3)) as $_) {
                        $p = $productos[mt_rand(0, 38)];
                        $cant = mt_rand(1, 4);
                        $total += $cant * $p['precio'];
                        $lineas[] = [$p, $cant];
                    }
                    $metodo = ['efectivo', 'efectivo', 'efectivo', 'tarjeta', 'sinpe', 'credito', 'mixto'][mt_rand(0, 6)];
                    $cliente = in_array($metodo, ['credito', 'mixto'], true) ? $clientes[mt_rand(0, 19)] : null;
                    $venta = DB::table('ventas')->insertGetId(['numero_ticket' => $ticket, 'numero_dia' => $numeroDia, 'idempotency_key' => "k$ticket", 'turno_id' => $turno,
                        'usuario_id' => $usuarios[1 + $n], 'cliente_id' => $cliente, 'total' => $total,
                        'estado' => $estado === 'en_espera_descartada' ? 'anulada' : $estado,
                        'motivo_anulacion' => $estado === 'anulada' ? 'Cliente se arrepintió' : ($estado === 'en_espera_descartada' ? TurnoCajaService::MOTIVO_ESPERA_DESCARTADA : null),
                        'anulada_por_usuario_id' => $estado === 'completada' ? null : $usuarios[1 + $n], 'fecha_anulacion' => $estado === 'completada' ? null : $hora,
                        'created_at' => $hora, 'updated_at' => $hora]);
                    foreach ($lineas as [$p, $cant]) {
                        DB::table('detalle_ventas')->insert(['venta_id' => $venta, 'producto_id' => $p['id'], 'descripcion_producto' => 'x', 'cantidad' => $cant,
                            'costo_unitario_historico' => $p['costo'], 'precio_unitario' => $p['precio'], 'subtotal' => $cant * $p['precio']]);
                    }
                    if ($estado === 'en_espera_descartada') {
                        continue;
                    }
                    $pagos = $metodo === 'mixto'
                        ? [['efectivo', round($total / 2, 2)], ['credito', $total - round($total / 2, 2)]]
                        : [[$metodo, $total]];
                    foreach ($pagos as [$m, $monto]) {
                        DB::table('pagos_venta')->insert(['venta_id' => $venta, 'metodo_pago' => $m, 'monto' => $monto,
                            'monto_recibido' => $m === 'efectivo' ? $monto : null, 'vuelto_entregado' => $m === 'efectivo' ? 0 : null]);
                        if ($m === 'efectivo' && $estado === 'completada') {
                            $efectivo += $monto;
                        }
                    }
                }
                foreach ([['entrada', 'efectivo', 1000], ['salida', 'efectivo', -500], ['abono_cliente', 'sinpe', 0], ['abono_cliente', 'efectivo', 300], ['prestamo_cliente', 'efectivo', -200]] as $k => [$tipo, $metodo, $efecto]) {
                    if (($d + $k) % 3 !== 0) {
                        continue;
                    }
                    $hora = $apertura->copy()->addHours(2)->addMinutes($k);
                    DB::table('movimientos_caja')->insert(['turno_id' => $turno, 'usuario_id' => $usuarios[1 + $n],
                        'cliente_id' => str_contains($tipo, 'cliente') ? $clientes[($d + $k) % 20] : null, 'tipo' => $tipo, 'metodo_pago' => $metodo,
                        'monto' => abs($efecto) ?: 250, 'concepto' => "Movimiento $tipo", 'idempotency_key' => "m$turno-$k", 'created_at' => $hora]);
                    $efectivo += $metodo === 'efectivo' ? $efecto : 0;
                }
                $contado = $efectivo + [0, -100, 50][mt_rand(0, 2)];
                DB::table('turnos_caja')->where('id', $turno)->update(['total_efectivo_esperado' => $efectivo, 'total_efectivo_contado' => $contado, 'diferencia_arqueo' => $contado - $efectivo]);
            }
        }
        // Saldos de los clientes según el libro (fiados + préstamos − abonos), como los deja la caja
        foreach ($clientes as $c) {
            $fiado = (float) DB::table('pagos_venta')->join('ventas', 'ventas.id', '=', 'pagos_venta.venta_id')
                ->where('ventas.cliente_id', $c)->where('ventas.estado', 'completada')->where('metodo_pago', 'credito')->sum('monto');
            $mov = DB::table('movimientos_caja')->where('cliente_id', $c)->selectRaw("SUM(CASE WHEN tipo='prestamo_cliente' THEN monto ELSE -monto END) s")->value('s');
            DB::table('clientes')->where('id', $c)->update(['saldo_deudor' => max(0, round($fiado + (float) $mov, 2))]);
        }

        return $usuarios;
    }

    public function test_actualizar_una_base_con_meses_de_datos_no_pierde_ni_cambia_nada_y_sigue_funcionando(): void
    {
        Carbon::setTestNow('2026-12-12 21:00:00');
        Artisan::call('migrate', ['--force' => true]);
        $nuevas = DB::table('migrations')->where('migration', '>=', self::PRIMERA_MIGRACION_NUEVA)->count();
        $this->assertGreaterThan(0, $nuevas);
        Artisan::call('migrate:rollback', ['--step' => $nuevas, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('turnos_caja', 'efectivo_dejado_caja'), 'esquema de la versión instalada');

        $usuarios = $this->cargarMesesDeDatos();
        $tablas = collect(['usuarios', 'configuracion_sistema', 'departamentos', 'productos', 'clientes', 'turnos_caja', 'ventas',
            'detalle_ventas', 'pagos_venta', 'movimientos_caja', 'movimientos_inventario'])
            ->mapWithKeys(fn ($t) => [$t => Schema::getColumnListing($t)])->all();
        $antes = $this->huellas($tablas);
        $ventasPorDia = DB::table('ventas')->where('estado', 'completada')->selectRaw('substr(created_at,1,10) f, SUM(total) t')->groupBy('f')->pluck('t', 'f')->map(fn ($v) => round((float) $v, 2))->all();
        $this->assertGreaterThan(3000, $antes['ventas'][0], 'meses de ventas');

        $inicio = microtime(true);
        Artisan::call('migrate', ['--force' => true]);
        $segundos = microtime(true) - $inicio;

        // Ningún dato perdido ni cambiado; las columnas nuevas quedan vacías en lo guardado
        $this->assertSame($antes, $this->huellas($tablas));
        $this->assertSame(0, DB::table('turnos_caja')->whereNotNull('efectivo_dejado_caja')->orWhereNotNull('diferencia_apertura')->count());
        $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        $this->assertLessThan(10, $segundos, 'la migración es rápida aun con meses de datos');

        // Reportes y cortes sobre la historia: mismas ventas que antes de migrar
        Sanctum::actingAs(Usuario::find($usuarios[0]));
        $periodo = $this->getJson('/api/reportes/ventas-periodo?desde='.array_key_first($ventasPorDia).'&hasta='.array_key_last($ventasPorDia))->assertOk();
        $this->assertSame(round(array_sum($ventasPorDia), 2), round((float) $periodo->json('ventas_totales'), 2));
        foreach (array_slice(array_keys($ventasPorDia), 0, 120, true) as $i => $fecha) {
            if ($i % 17 !== 0) {
                continue;
            }
            $corte = $this->getJson("/api/turnos/corte-dia?fecha=$fecha")->assertOk();
            $this->assertSame($ventasPorDia[$fecha], round((float) $corte->json('ventas_totales'), 2), "corte del $fecha");
            // Diferencia del día = suma de los turnos; contado = el del último cierre
            $turnos = TurnoCaja::whereDate('fecha_apertura', $fecha)->orderBy('fecha_cierre')->get();
            $this->assertSame(round((float) $turnos->sum('diferencia_arqueo'), 2), round((float) $corte->json('turno.diferencia_arqueo'), 2));
            $this->assertSame(round((float) $turnos->last()->total_efectivo_contado, 2), round((float) $corte->json('turno.total_efectivo_contado'), 2));
        }
        $html = (new ReporteExcelDiarioService(app(TurnoCajaService::class)))->generarHtmlMaestro();
        $this->assertSame(count($ventasPorDia), substr_count($html, '<tr>') - 2, 'una fila por día en el Excel diario');

        // La caja sigue funcionando: abrir, vender, fiar, abonar, anular y cerrar con lo dejado en caja
        $turno = $this->postJson('/api/turnos/abrir', ['monto_inicial' => 15000])->assertCreated()->json('id');
        $prod = DB::table('productos')->where('controlar_stock', true)->where('activo', true)->first();
        $cliente = DB::table('clientes')->first();
        $venta = $this->postJson('/api/ventas', ['turno_id' => $turno, 'cliente_id' => $cliente->id, 'items' => [['producto_id' => $prod->id, 'cantidad' => 2]],
            'pagos' => [['metodo_pago' => 'credito', 'monto' => 2 * (float) $prod->precio_venta]]])->assertCreated();
        $this->assertSame(1, $venta->json('numero_dia'), 'el número del día empieza en 1');
        $this->postJson("/api/ventas/{$venta->json('id')}/anular", ['motivo_anulacion' => 'Prueba'])->assertOk();
        $this->postJson("/api/turnos/{$turno}/movimientos", ['tipo' => 'entrada', 'metodo_pago' => 'efectivo', 'monto' => 500, 'concepto' => 'Monedas'])->assertCreated();
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo')->andReturn(['archivo' => 'x', 'copiado_usb' => false]);
        $this->postJson("/api/turnos/{$turno}/cerrar", ['total_efectivo_contado' => 15500, 'efectivo_dejado_caja' => 10000])->assertOk()
            ->assertJsonPath('turno.diferencia_arqueo', '0.00');
        $siguiente = $this->postJson('/api/turnos/abrir', ['monto_inicial' => 10000])->assertCreated()->json('id');
        $this->assertSame('0.00', TurnoCaja::find($siguiente)->getRawOriginal('diferencia_apertura') === null ? null : number_format((float) TurnoCaja::find($siguiente)->diferencia_apertura, 2));
    }

    public function test_respaldo_real_de_la_base_migrada_se_puede_abrir_con_todos_los_datos(): void
    {
        Artisan::call('migrate', ['--force' => true]);
        $this->cargarMesesDeDatos();
        $carpeta = storage_path('framework/testing/respaldos_actualizacion');
        DB::table('configuracion_sistema')->updateOrInsert(['clave' => 'ruta_respaldo_local'], ['valor' => $carpeta]);
        $respaldo = app(BackupService::class)->generarRespaldo('cierre_turno');
        $copia = new \PDO('sqlite:'.$carpeta.'/'.$respaldo['archivo']);
        $this->assertSame(DB::table('ventas')->count(), (int) $copia->query('SELECT COUNT(*) FROM ventas')->fetchColumn());
        $this->assertSame(DB::table('turnos_caja')->count(), (int) $copia->query('SELECT COUNT(*) FROM turnos_caja')->fetchColumn());
    }
}
