<?php

namespace Tests\Feature;

use App\Models\Departamento;
use App\Models\Producto;
use App\Models\TurnoCaja;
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

    /** $dejado: lo que queda en la gaveta para el turno siguiente (sin enviar: todo lo contado). */
    private function cerrar(int $turno, float $contado, ?float $dejado = null): void
    {
        $this->postJson("/api/turnos/{$turno}/cerrar", ['total_efectivo_contado' => $contado]
            + ($dejado === null ? [] : ['efectivo_dejado_caja' => $dejado]))->assertStatus(200);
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
        $this->cerrar($t1, 10400, 8000);     // faltante −100; 2 400 a la caja fuerte

        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8000);            // abre con lo que se dejó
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
        $this->cerrar($t1, 10400, 8000);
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
        $this->cerrar($t1, 62345679.15, 345679.15); // 62 000 000 a caja fuerte
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(345679.15);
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

    public function test_el_cierre_guarda_lo_dejado_en_caja_sin_cambiar_esperado_ni_diferencia(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10450, 6000);   // faltante −50; 4 450 a la caja fuerte

        $turno = TurnoCaja::find($t1);
        $this->assertMonto(10500, $turno->total_efectivo_esperado);
        $this->assertMonto(10450, $turno->total_efectivo_contado);
        $this->assertMonto(-50, $turno->diferencia_arqueo);
        $this->assertMonto(6000, $turno->efectivo_dejado_caja);
        $this->getJson("/api/turnos/{$t1}/resumen")->assertJsonPath('turno.efectivo_dejado_caja', '6000.00');

        // Sin enviar lo dejado: se deja todo lo contado (no hay retiro)
        $t2 = $this->abrir(6000);
        $this->cerrar($t2, 6000);
        $this->assertMonto(6000, TurnoCaja::find($t2)->efectivo_dejado_caja);
    }

    public function test_no_se_puede_dejar_en_caja_mas_de_lo_contado_ni_un_monto_negativo(): void
    {
        $t1 = $this->abrir(10000);
        $this->postJson("/api/turnos/{$t1}/cerrar", ['total_efectivo_contado' => 10000, 'efectivo_dejado_caja' => 10000.01])
            ->assertStatus(422)->assertJsonPath('errors.efectivo_dejado_caja.0', 'No se puede dejar en caja más de lo contado.');
        $this->postJson("/api/turnos/{$t1}/cerrar", ['total_efectivo_contado' => 10000, 'efectivo_dejado_caja' => -1])
            ->assertStatus(422)->assertJsonValidationErrors('efectivo_dejado_caja');
        $this->assertSame('abierto', TurnoCaja::find($t1)->estado, 'El turno sigue abierto: no se guardó nada');

        // Dejar cero (todo a la caja fuerte) sí se puede
        $this->cerrar($t1, 10000, 0);
        $this->assertMonto(0, TurnoCaja::find($t1)->efectivo_dejado_caja);
    }

    public function test_turno_cerrado_no_se_vuelve_a_cerrar_ni_cambia_lo_guardado(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 2);
        $this->cerrar($t1, 10200, 5000);
        $antes = TurnoCaja::find($t1)->only(['estado', 'fecha_cierre', 'total_efectivo_esperado', 'total_efectivo_contado', 'diferencia_arqueo', 'efectivo_dejado_caja']);

        $this->postJson("/api/turnos/{$t1}/cerrar", ['total_efectivo_contado' => 1, 'efectivo_dejado_caja' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('turno');
        $this->postJson("/api/turnos/{$t1}/movimientos", ['tipo' => 'entrada', 'metodo_pago' => 'efectivo', 'monto' => 100, 'concepto' => 'x'])
            ->assertStatus(422);
        $this->assertEquals($antes, TurnoCaja::find($t1)->only(array_keys($antes)));
        $this->getJson('/api/turnos/activo')->assertJsonPath('turno_activo', null);
    }

    public function test_turno_en_curso_se_continua_al_volver_a_abrir_el_programa(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 3);
        // Al reabrir, la caja consulta el turno abierto y sigue en él (no crea otro)
        $this->getJson('/api/turnos/activo')->assertJsonPath('turno_activo.id', $t1);
        $this->postJson('/api/turnos/abrir', ['monto_inicial' => 10300])->assertStatus(422);
        $this->venderEfectivo($t1, 2);
        $this->assertMonto(10500, $this->getJson("/api/turnos/{$t1}/resumen")->json('gaveta_efectivo.efectivo_esperado'));
    }

    public function test_turnos_viejos_sin_dato_de_lo_dejado_toman_la_apertura_siguiente_sin_alertas(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10400);
        TurnoCaja::whereKey($t1)->update(['efectivo_dejado_caja' => null]); // como un cierre anterior a este cambio
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8000);
        $this->venderEfectivo($t2, 1);

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(2400, $dia->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(0, $dia->json('gaveta_efectivo.diferencias_apertura_turnos'));
        // 10 000 + 600 − 2 400: el faltante de −100 del turno 1 queda en la diferencia del día, no en el esperado
        $this->assertMonto(8200, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertNull($dia->json('turnos_del_dia.0.efectivo_dejado_caja'));
    }

    public function test_apertura_distinta_a_lo_dejado_cuadra_el_dia_y_no_toca_ventas_ni_diferencias(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10500, 9000);       // exacto; 1 500 a la caja fuerte
        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8500);              // dejaron 9 000 pero el cajero entrante contó 8 500
        $this->venderEfectivo($t2, 2);
        $this->cerrar($t2, 8700);              // su turno cuadra exacto

        $dia = $this->corteDia('2026-12-11');
        $this->assertMonto(1500, $dia->json('gaveta_efectivo.retiros_cierre_turnos'));
        $this->assertMonto(-500, $dia->json('gaveta_efectivo.diferencias_apertura_turnos'));
        // 10 000 + 700 − 1 500 − 500 = 8 700: lo que hay en la gaveta
        $this->assertMonto(8700, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(8700, $dia->json('turno.total_efectivo_contado'));
        $this->assertMonto(0, $dia->json('turno.diferencia_arqueo'), 'la apertura distinta no es faltante de ningún turno');
        $this->assertMonto(700, $dia->json('ventas_totales'));
    }

    public function test_la_apertura_guarda_la_diferencia_con_lo_dejado_por_el_turno_anterior(): void
    {
        $t1 = $this->abrir(10000);
        $this->venderEfectivo($t1, 5);
        $this->cerrar($t1, 10500, 9000);

        // La caja recibe lo dejado para prellenar la apertura
        $this->getJson('/api/turnos/activo')->assertJsonPath('turno_activo', null)->assertJsonPath('efectivo_dejado_anterior', 9000);

        Carbon::setTestNow('2026-12-11 12:00:00');
        $t2 = $this->abrir(8500);
        $this->assertMonto(-500, TurnoCaja::find($t2)->diferencia_apertura);
        $this->getJson('/api/turnos/activo')->assertJsonPath('turno_activo.id', $t2)->assertJsonPath('efectivo_dejado_anterior', null);

        // Aparte de las ventas y del sobrante/faltante de cada turno
        $this->venderEfectivo($t2, 2);
        $r2 = $this->getJson("/api/turnos/{$t2}/resumen");
        $this->assertMonto(-500, $r2->json('turno.diferencia_apertura'));
        $this->assertMonto(200, $r2->json('ventas_totales'));
        $this->assertMonto(8700, $r2->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(0, TurnoCaja::find($t1)->diferencia_arqueo);

        $dia = $this->corteDia('2026-12-11');
        $this->assertNull($dia->json('turnos_del_dia.0.diferencia_apertura'), 'primer turno del sistema: sin alerta');
        $this->assertMonto(-500, $dia->json('turnos_del_dia.1.diferencia_apertura'));
        $this->assertMonto(-500, $dia->json('gaveta_efectivo.diferencias_apertura_turnos'));
    }

    public function test_apertura_igual_a_lo_dejado_queda_en_cero_y_con_centimos(): void
    {
        $t1 = $this->abrir(1000);
        $this->venderComun($t1, 234.56);
        $this->cerrar($t1, 1234.56);              // deja todo
        $t2 = $this->abrir(1234.56);
        $this->assertMonto(0, TurnoCaja::find($t2)->diferencia_apertura);
        $this->cerrar($t2, 1234.56);
        $t3 = $this->abrir(1234.50);              // seis céntimos menos
        $this->assertMonto(-0.06, TurnoCaja::find($t3)->diferencia_apertura);
    }

    public function test_sin_turno_anterior_o_si_no_guardo_lo_dejado_no_hay_alerta(): void
    {
        $this->getJson('/api/turnos/activo')->assertJsonPath('efectivo_dejado_anterior', null);
        $t1 = $this->abrir(10000);
        $this->assertNull(TurnoCaja::find($t1)->diferencia_apertura, 'primer turno del sistema');

        $this->cerrar($t1, 10000);
        TurnoCaja::whereKey($t1)->update(['efectivo_dejado_caja' => null]); // cierre anterior a este cambio
        $this->getJson('/api/turnos/activo')->assertJsonPath('efectivo_dejado_anterior', null);
        $t2 = $this->abrir(7000);
        $this->assertNull(TurnoCaja::find($t2)->diferencia_apertura, 'turno viejo sin dato: sin alerta');
    }

    public function test_varios_turnos_del_dia_con_alertas_de_apertura_y_montos_grandes(): void
    {
        $t1 = $this->abrir(0);                                  // primer turno, apertura en cero
        $this->venderComun($t1, 30000000);
        $this->cerrar($t1, 30000000, 1000000);                  // 29 000 000 a la caja fuerte
        Carbon::setTestNow('2026-12-11 10:00:00');
        $t2 = $this->abrir(1000100);                            // +100 respecto a lo dejado
        $this->cerrar($t2, 1000100, 1000100);
        Carbon::setTestNow('2026-12-11 14:00:00');
        $t3 = $this->abrir(999999.99);                          // −100,01
        $this->cerrar($t3, 999999.99);

        $dia = $this->corteDia('2026-12-11');
        $this->assertSame([null, 100.0, -100.01], array_map(fn ($v) => $v === null ? null : round((float) $v, 2), array_column($dia->json('turnos_del_dia'), 'diferencia_apertura')));
        $this->assertMonto(-0.01, $dia->json('gaveta_efectivo.diferencias_apertura_turnos'));
        $this->assertMonto(29000000, $dia->json('gaveta_efectivo.retiros_cierre_turnos'));
        // 0 + 30 000 000 − 29 000 000 − 0,01 = 999 999,99: lo que quedó contado al final
        $this->assertMonto(999999.99, $dia->json('gaveta_efectivo.efectivo_esperado'));
        $this->assertMonto(999999.99, $dia->json('turno.total_efectivo_contado'));
        $this->assertMonto(0, $dia->json('turno.diferencia_arqueo'));
        $this->assertMonto(30000000, $dia->json('ventas_totales'));
    }
}
