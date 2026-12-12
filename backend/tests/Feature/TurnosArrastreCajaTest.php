<?php

namespace Tests\Feature;

use App\Models\Departamento;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\BackupService;
use App\Services\ReporteExcelDiarioService;
use App\Services\TurnoCajaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * El efectivo que queda en caja al cerrar un turno es la apertura del siguiente:
 * se arrastra, no se suma otra vez.
 */
class TurnosArrastreCajaTest extends TestCase
{
    use RefreshDatabase;

    private Producto $pan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 08:00:00');
        Sanctum::actingAs(Usuario::create(['nombre' => 'Admin', 'username' => 'admin', 'password' => '1234', 'rol' => 'admin', 'activo' => true]));
        $dep = Departamento::create(['nombre' => 'Panadería Propia']);
        $this->pan = Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '01', 'nombre' => 'Pan',
            'precio_compra' => 50, 'precio_venta' => 100, 'controlar_stock' => false, 'stock_actual' => 0, 'stock_minimo' => 0]);

        // Cerrar un turno respalda la base y escribe el Excel: se simulan para no tocar archivos reales
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo')
            ->andReturn(['archivo' => 'prueba.sqlite', 'ruta_local' => '/tmp/prueba.sqlite', 'copiado_usb' => false, 'fecha' => now()->toDateTimeString()]);
        $this->mock(ReporteExcelDiarioService::class)->shouldReceive('actualizarArchivoMaestro')
            ->andReturn(['guardado' => true, 'ruta' => '/tmp/prueba.xls', 'archivo' => 'prueba.xls', 'html' => '']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function abrir(float $apertura): int
    {
        return $this->postJson('/api/turnos/abrir', ['monto_inicial' => $apertura])->assertStatus(201)->json('id');
    }

    private function venderEfectivo(int $turno, int $panes): void
    {
        $this->postJson('/api/ventas', [
            'idempotency_key' => uniqid('v', true), 'turno_id' => $turno, 'estado' => 'completada',
            'items' => [['producto_id' => $this->pan->id, 'cantidad' => $panes]],
            'pagos' => [['metodo_pago' => 'efectivo', 'monto' => $panes * 100]],
        ])->assertStatus(201);
    }

    /** Venta en efectivo de un artículo común con precio libre (céntimos y montos grandes). */
    private function venderComun(int $turno, float $precio): int
    {
        return $this->postJson('/api/ventas', [
            'idempotency_key' => uniqid('c', true), 'turno_id' => $turno, 'estado' => 'completada',
            'items' => [['descripcion_producto' => 'Queque', 'cantidad' => 1, 'precio_unitario' => $precio]],
            'pagos' => [['metodo_pago' => 'efectivo', 'monto' => $precio]],
        ])->assertStatus(201)->json('id');
    }

    private function cerrar(int $turno, float $contado): void
    {
        $this->postJson("/api/turnos/{$turno}/cerrar", ['total_efectivo_contado' => $contado])->assertStatus(200);
    }

    private function corteDia(string $fecha)
    {
        return $this->getJson("/api/turnos/corte-dia?fecha={$fecha}")->assertStatus(200);
    }

    private function assertMonto(float $esperado, mixed $valor, string $que = ''): void
    {
        $this->assertSame(round($esperado, 2), round((float) $valor, 2), $que);
    }

    public function test_corte_del_dia_no_suma_dos_veces_el_efectivo_que_pasa_de_un_turno_al_siguiente(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);   // +500
        $this->cerrar($t1, 10500);       // cuadra exacto

        Carbon::setTestNow('2026-12-11 14:00:00');
        $t2 = $this->abrir(10500);       // los mismos 10 500 que quedaron en la gaveta
        $this->venderEfectivo($t2, 7);   // +700

        // Cada turno por separado está bien
        $this->assertEquals(11200.0, (float) $this->getJson("/api/turnos/{$t2}/resumen")->json('gaveta_efectivo.efectivo_esperado'));

        $dia = $this->getJson('/api/turnos/corte-dia?fecha=2026-12-11')->assertStatus(200);
        $this->assertEquals(10000.0, (float) $dia->json('gaveta_efectivo.monto_inicial'), 'Efectivo al iniciar el día');
        $this->assertEquals(11200.0, (float) $dia->json('gaveta_efectivo.efectivo_esperado'), 'Esperado en caja del día');

        $this->cerrar($t2, 11200);
        $dia = $this->getJson('/api/turnos/corte-dia?fecha=2026-12-11')->assertStatus(200);
        $this->assertEquals(11200.0, (float) $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertEquals(11200.0, (float) $dia->json('turno.total_efectivo_contado'), 'Contado al final del día');
        $this->assertEquals(0.0, (float) $dia->json('turno.diferencia_arqueo'));
        $this->assertEquals(1200.0, (float) $dia->json('ventas_totales'), 'Las ventas no cambian');
    }

    public function test_tres_turnos_con_retiro_intermedio_faltante_y_sobrante_cuadran_en_el_dia(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);       // esperado 10 500
        $this->cerrar($t1, 10400);           // faltante −100

        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8000);            // 2 400 se retiraron a caja fuerte al cerrar el turno 1
        $this->venderEfectivo($t2, 10);      // esperado 9 000
        $this->cerrar($t2, 9050);            // sobrante +50

        Carbon::setTestNow('2026-12-11 17:00:00');
        $t3 = $this->abrir(9050);            // sin retiro
        $this->venderComun($t3, 250.50);     // esperado 9 300,50
        $this->cerrar($t3, 9300.50);         // exacto

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(10000, $dia->json('gaveta_efectivo.monto_inicial'), 'inicio');
        $this->assertMonto(1750.50, $dia->json('gaveta_efectivo.ventas_efectivo'));
        $this->assertMonto(2400, $dia->json('gaveta_efectivo.retiros_cierre_turnos'), 'retiros');
        $this->assertMonto(9350.50, $dia->json('gaveta_efectivo.efectivo_esperado'), 'esperado del día');
        $this->assertMonto(9300.50, $dia->json('turno.total_efectivo_contado'), 'contado del último cierre');
        // La diferencia del día es la suma de las de cada turno, y también contado − esperado
        $this->assertMonto(-50, $dia->json('turno.diferencia_arqueo'));
        $this->assertMonto(-50, (float) $dia->json('turno.total_efectivo_contado') - (float) $dia->json('gaveta_efectivo.efectivo_esperado'));
        // Cada turno conserva su propio cálculo
        $this->assertSame([-100.0, 50.0, 0.0], array_map('floatval', array_column($dia->json('turnos_del_dia'), 'diferencia_arqueo')));
        $this->assertMonto(1750.50, $dia->json('ventas_totales'));
    }

    public function test_corte_del_dia_y_excel_diario_dan_los_mismos_totales(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10400);
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8000);
        $this->venderComun($t2, 1234.56);
        $this->cerrar($t2, 9234.56);

        $dia = $this->corteDia('2026-12-11');
        $html = (new ReporteExcelDiarioService(app(TurnoCajaService::class)))->generarHtmlMaestro();
        preg_match('#11/12/2026</td>\s*<td class="monto">₡([\d,.]+)</td>\s*<td class="monto">₡([\d,.]+)</td>\s*<td[^>]*>\s*([A-Z]+)\s*\((?:[-+]?₡)([\d,.]+)\)#u', $html, $fila);
        $this->assertCount(5, $fila, 'Fila del día en el Excel');
        $num = fn (string $s) => (float) str_replace(',', '', $s);

        $this->assertMonto($num($fila[1]), $dia->json('ventas_totales'), 'ventas');
        $this->assertMonto($num($fila[2]), $dia->json('turno.total_efectivo_contado'), 'efectivo contado');
        $this->assertSame('FALTANTE', $fila[3]);
        $this->assertMonto(-$num($fila[4]), $dia->json('turno.diferencia_arqueo'), 'diferencia');
    }

    public function test_turno_que_cruza_la_medianoche_y_cierra_al_dia_siguiente(): void
    {
        Carbon::setTestNow('2026-12-10 20:00:00');
        $t1 = $this->abrir(5000);
        $this->venderEfectivo($t1, 3);           // 5 300 a la medianoche
        Carbon::setTestNow('2026-12-11 01:00:00');
        $this->venderEfectivo($t1, 2);           // esperado 5 500
        Carbon::setTestNow('2026-12-11 06:00:00');
        $this->cerrar($t1, 5500);
        Carbon::setTestNow('2026-12-11 07:00:00');
        $t2 = $this->abrir(5500);
        $this->venderEfectivo($t2, 1);

        $ayer = $this->corteDia('2026-12-10');
        $this->assertMonto(5000, $ayer->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(5300, $ayer->json('gaveta_efectivo.efectivo_esperado'));
        $ayer->assertJsonPath('turno.estado', 'sin_cierre');

        $hoy = $this->corteDia('2026-12-11');
        $this->assertMonto(5300, $hoy->json('gaveta_efectivo.monto_inicial'), 'lo que había a la medianoche');
        $this->assertMonto(0, $hoy->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(5600, $hoy->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(5600, $this->getJson("/api/turnos/{$t2}/resumen")->json('gaveta_efectivo.efectivo_esperado'));
    }

    public function test_primer_turno_del_sistema_con_apertura_en_cero_y_sin_ventas(): void
    {
        $t1 = $this->abrir(0);
        $this->cerrar($t1, 0);

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(0, $dia->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(0, $dia->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(0, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(0, $dia->json('turno.total_efectivo_contado'));
        $this->assertMonto(0, $dia->json('turno.diferencia_arqueo'));
        $this->assertMonto(0, $dia->json('ventas_totales'));
    }

    public function test_venta_anulada_no_cuenta_en_el_esperado_del_dia(): void
    {
        $t1 = $this->abrir(10000);
        $venta = $this->venderComun($t1, 500);
        $this->postJson("/api/ventas/{$venta}/anular", ['motivo_anulacion' => 'Se devolvió el dinero'])->assertStatus(200);
        $this->cerrar($t1, 10000);
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(10000);
        $this->venderComun($t2, 300);

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(10000, $dia->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(300, $dia->json('gaveta_efectivo.ventas_efectivo'));
        $this->assertMonto(10300, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $dia->assertJsonPath('anulaciones.cantidad', 1);
    }

    public function test_montos_grandes_con_centimos(): void
    {
        $t1 = $this->abrir(50000000.25);
        $this->venderComun($t1, 12345678.90);
        $this->cerrar($t1, 62345679.15);
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(345679.15);              // 62 000 000 a caja fuerte
        $this->venderComun($t2, 0.05);

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(50000000.25, $dia->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(62000000, $dia->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(345679.20, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(345679.20, $this->getJson("/api/turnos/{$t2}/resumen")->json('gaveta_efectivo.efectivo_esperado'));
    }

    public function test_corte_de_cada_turno_no_cambia(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10400);
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8000);
        $this->venderEfectivo($t2, 1);

        $r1 = $this->getJson("/api/turnos/{$t1}/resumen");
        $this->assertMonto(10000, $r1->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(10500, $r1->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertNull($r1->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(-100, $r1->json('turno.diferencia_arqueo'));
        $r2 = $this->getJson("/api/turnos/{$t2}/resumen");
        $this->assertMonto(8000, $r2->json('gaveta_efectivo.monto_inicial'));
        $this->assertMonto(8100, $r2->json('gaveta_efectivo.efectivo_esperado'));
    }
}
