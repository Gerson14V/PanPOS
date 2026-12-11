<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\ConfiguracionSistema;
use App\Models\Departamento;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\Usuario;
use App\Models\Venta;
use App\Services\BackupService;
use App\Services\ProcesoSegundoPlano;
use App\Services\ReporteExcelDiarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Errores encontrados y corregidos en CajaPOS que también tenía PanPOS (ver docs/REVISION_BACKPORT.md). */
class BackportCajaPosTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Usuario::create(['nombre' => 'Admin', 'username' => 'admin', 'password' => '1234', 'rol' => 'admin', 'activo' => true]);
        Sanctum::actingAs($this->admin);
    }

    private function producto(array $extra = []): Producto
    {
        $dep = Departamento::firstOrCreate(['nombre' => 'Panadería Propia']);

        return Producto::create($extra + ['departamento_id' => $dep->id, 'codigo_barras' => '01', 'nombre' => 'Pan',
            'precio_compra' => 100, 'precio_venta' => 500, 'controlar_stock' => true, 'stock_actual' => 10, 'stock_minimo' => 0]);
    }

    private function abrirTurno(): int
    {
        return $this->postJson('/api/turnos/abrir', ['monto_inicial' => 10000])->assertStatus(201)->json('id');
    }

    private function fiar(int $turno, Cliente $cliente, Producto $prod, int $cantidad, string $clave): int
    {
        return $this->postJson('/api/ventas', [
            'idempotency_key' => $clave, 'turno_id' => $turno, 'cliente_id' => $cliente->id, 'estado' => 'completada',
            'items' => [['producto_id' => $prod->id, 'cantidad' => $cantidad]],
            'pagos' => [['metodo_pago' => 'credito', 'monto' => $cantidad * (float) $prod->precio_venta]],
        ])->assertStatus(201)->json('id');
    }

    // CajaPOS bfe245e
    public function test_no_se_puede_anular_un_fiado_que_ya_tiene_abonos(): void
    {
        $prod = $this->producto();
        $cliente = Cliente::create(['nombre' => 'Kristel']);
        $turno = $this->abrirTurno();
        $venta = $this->fiar($turno, $cliente, $prod, 2, 'fiado-1');
        $this->postJson("/api/clientes/{$cliente->id}/operacion-credito", [
            'turno_id' => $turno, 'tipo' => 'abono_cliente', 'metodo_pago' => 'efectivo', 'monto' => 400, 'concepto' => 'Abono',
        ])->assertStatus(201);

        $this->postJson("/api/ventas/{$venta}/anular", ['motivo_anulacion' => 'Error'])
            ->assertStatus(422)->assertJsonValidationErrors('venta');

        // Nada cambió: ni la venta, ni la deuda, ni las existencias
        $this->assertSame('completada', Venta::find($venta)->estado);
        $this->assertEquals(600.0, (float) $cliente->fresh()->saldo_deudor);
        $this->assertSame(8, (int) $prod->fresh()->stock_actual);
    }

    // CajaPOS bfe245e: si las otras deudas cubren los abonos, la anulación sí procede
    public function test_se_puede_anular_un_fiado_si_los_abonos_quedan_cubiertos_por_otras_deudas(): void
    {
        $prod = $this->producto();
        $cliente = Cliente::create(['nombre' => 'Kristel']);
        $turno = $this->abrirTurno();
        $this->fiar($turno, $cliente, $prod, 2, 'fiado-1');
        $segundo = $this->fiar($turno, $cliente, $prod, 1, 'fiado-2');
        $this->postJson("/api/clientes/{$cliente->id}/operacion-credito", [
            'turno_id' => $turno, 'tipo' => 'abono_cliente', 'metodo_pago' => 'efectivo', 'monto' => 400, 'concepto' => 'Abono',
        ])->assertStatus(201);

        $this->postJson("/api/ventas/{$segundo}/anular", ['motivo_anulacion' => 'Error'])->assertStatus(200);

        $this->assertEquals(600.0, (float) $cliente->fresh()->saldo_deudor);
    }

    // CajaPOS 09c3b08
    public function test_ranking_de_proveedores_incluye_productos_y_proveedores_eliminados_con_ventas(): void
    {
        $dos = Departamento::create(['nombre' => 'Dos Pinos']);
        $leche = $this->producto(['departamento_id' => $dos->id, 'codigo_barras' => '20', 'nombre' => 'Leche']);
        $pan = $this->producto();
        $turno = $this->abrirTurno();
        foreach ([[$leche, 'v-leche'], [$pan, 'v-pan']] as [$prod, $clave]) {
            $this->postJson('/api/ventas', [
                'idempotency_key' => $clave, 'turno_id' => $turno, 'estado' => 'completada',
                'items' => [['producto_id' => $prod->id, 'cantidad' => 1]],
                'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 500]],
            ])->assertStatus(201);
        }
        // Se elimina la leche (tiene ventas: queda inactiva) y luego su proveedor (sin productos activos)
        $this->deleteJson("/api/productos/{$leche->id}")->assertStatus(200);
        $this->deleteJson("/api/departamentos/{$dos->id}")->assertStatus(200);

        $reporte = $this->getJson('/api/reportes/ventas-periodo')->assertStatus(200)->json();

        $this->assertEquals(1000.0, (float) $reporte['ventas_totales']);
        $this->assertEquals(1000.0, array_sum(array_column($reporte['ranking_proveedores'], 'total_ventas')), 'El ranking debe cuadrar con el total vendido');
        $dosPinos = collect($reporte['ranking_proveedores'])->firstWhere('departamento', 'Dos Pinos');
        $this->assertNotNull($dosPinos);
        $this->assertSame(1, $dosPinos['unidades_vendidas']);
    }

    // CajaPOS d788dc6
    public function test_rutas_con_public_en_el_nombre_se_aceptan_y_las_de_la_carpeta_publica_no(): void
    {
        $this->putJson('/api/configuracion', ['configuraciones' => ['ruta_respaldo_usb' => 'C:\\Users\\Public\\Respaldos_PanPOS']])
            ->assertStatus(200)->assertJsonPath('ruta_respaldo_usb', 'C:\\Users\\Public\\Respaldos_PanPOS');

        foreach ([public_path('respaldos'), public_path(), storage_path('app/../../public/x'), 'D:\\Respaldos\\..\\otra'] as $ruta) {
            $this->putJson('/api/configuracion', ['configuraciones' => ['ruta_respaldo_local' => $ruta]])
                ->assertStatus(422)->assertJsonValidationErrors('ruta_respaldo_local');
        }
    }

    // CajaPOS d788dc6
    public function test_si_una_ruta_es_invalida_no_se_guarda_ningun_cambio(): void
    {
        $this->putJson('/api/configuracion', ['configuraciones' => [
            'nombre_negocio' => 'Nombre nuevo',
            'ruta_respaldo_local' => public_path('respaldos'),
        ]])->assertStatus(422);

        $this->assertNull(ConfiguracionSistema::where('clave', 'nombre_negocio')->value('valor'));
    }

    // CajaPOS 7bd0b89
    public function test_no_se_desactiva_por_put_un_cliente_con_deuda(): void
    {
        $cliente = Cliente::create(['nombre' => 'Kristel', 'saldo_deudor' => 1500]);

        $this->putJson("/api/clientes/{$cliente->id}", ['activo' => false])->assertStatus(422)->assertJsonValidationErrors('activo');

        $this->assertTrue((bool) $cliente->fresh()->activo);
        $sinDeuda = Cliente::create(['nombre' => 'Sin deuda']);
        $this->putJson("/api/clientes/{$sinDeuda->id}", ['activo' => false])->assertStatus(200);
    }

    // CajaPOS 7bd0b89
    public function test_no_se_desactiva_por_put_un_usuario_con_turno_abierto_ni_uno_mismo(): void
    {
        Usuario::create(['nombre' => 'Otro admin', 'username' => 'admin2', 'password' => '1234', 'rol' => 'admin', 'activo' => true]);
        $cajera = Usuario::create(['nombre' => 'Cajera', 'username' => 'cajera', 'password' => '1234', 'rol' => 'cajero', 'activo' => true]);
        TurnoCaja::create(['usuario_id' => $cajera->id, 'fecha_apertura' => now(), 'estado' => 'abierto', 'monto_inicial' => 0]);

        $this->putJson("/api/usuarios/{$cajera->id}", ['activo' => false])->assertStatus(422)->assertJsonValidationErrors('activo');
        $this->putJson("/api/usuarios/{$this->admin->id}", ['activo' => false])->assertStatus(422)->assertJsonValidationErrors('activo');

        $this->assertTrue((bool) $cajera->fresh()->activo);
        $this->assertTrue((bool) $this->admin->fresh()->activo);
    }

    // CajaPOS 38b67c1
    public function test_usuarios_sin_espacios_ni_duplicados_por_mayusculas(): void
    {
        $this->postJson('/api/usuarios', ['nombre' => '  María  ', 'username' => '  maria ', 'password' => '1234', 'rol' => 'cajero'])
            ->assertStatus(201)->assertJsonPath('username', 'maria')->assertJsonPath('nombre', 'María');

        // "Maria" o "ADMIN" chocarían al ingresar, que no distingue mayúsculas
        $this->postJson('/api/usuarios', ['nombre' => 'Otra', 'username' => 'Maria', 'password' => '1234', 'rol' => 'cajero'])
            ->assertStatus(422)->assertJsonValidationErrors('username');
        $maria = Usuario::where('username', 'maria')->first();
        $this->putJson("/api/usuarios/{$maria->id}", ['username' => 'ADMIN'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->putJson("/api/usuarios/{$maria->id}", ['nombre' => '   '])->assertStatus(422)->assertJsonValidationErrors('nombre');
        $this->putJson("/api/usuarios/{$maria->id}", ['username' => ' Maria2 '])->assertStatus(200)->assertJsonPath('username', 'Maria2');
    }

    // CajaPOS 71ab260
    public function test_entradas_con_listas_responden_422_y_no_500(): void
    {
        $turno = $this->abrirTurno();
        $prod = $this->producto();

        $this->putJson('/api/configuracion', ['configuraciones' => ['nombre_negocio' => ['lista']]])->assertStatus(422);
        $this->getJson('/api/ventas?estado[]=completada')->assertStatus(422);
        $this->getJson('/api/turnos?fecha[]=2026-12-10')->assertStatus(422);
        foreach (['turno_id' => [$turno], 'cliente_id' => [1], 'venta_en_espera_id' => [1]] as $campo => $valor) {
            $this->postJson('/api/ventas', [
                'turno_id' => $turno, 'estado' => 'completada', $campo => $valor,
                'items' => [['producto_id' => $prod->id, 'cantidad' => 1]],
                'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 500]],
            ])->assertStatus(422);
        }
        $this->postJson('/api/ventas', [
            'turno_id' => $turno, 'estado' => 'completada',
            'items' => [['producto_id' => [$prod->id], 'cantidad' => 1]],
            'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 500]],
        ])->assertStatus(422);
    }

    // CajaPOS 52ef229
    public function test_tickets_en_espera_descartados_al_cerrar_no_cuentan_como_anulaciones(): void
    {
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo')->andReturn(['archivo' => 'x', 'ruta_local' => 'x', 'copiado_usb' => false]);
        $this->mock(ReporteExcelDiarioService::class)->shouldReceive('actualizarArchivoMaestro')->andReturn(['guardado' => true, 'ruta' => 'x']);
        $prod = $this->producto();
        $turno = $this->abrirTurno();
        $this->postJson('/api/ventas', ['turno_id' => $turno, 'estado' => 'en_espera', 'items' => [['producto_id' => $prod->id, 'cantidad' => 1]]])->assertStatus(201);
        $cobrada = $this->postJson('/api/ventas', [
            'idempotency_key' => 'v1', 'turno_id' => $turno, 'estado' => 'completada',
            'items' => [['producto_id' => $prod->id, 'cantidad' => 1]], 'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 500]],
        ])->json('id');
        $this->postJson("/api/ventas/{$cobrada}/anular", ['motivo_anulacion' => 'Error de cobro'])->assertStatus(200);

        $this->postJson("/api/turnos/{$turno}/cerrar", ['total_efectivo_contado' => 10000])->assertStatus(200);

        // Solo la venta cobrada y anulada es una anulación; el ticket en espera solo se descartó
        $this->getJson("/api/turnos/{$turno}/resumen")->assertJsonPath('anulaciones.cantidad', 1)->assertJsonPath('anulaciones.lista.0.id', $cobrada);
        $this->getJson('/api/turnos/corte-dia')->assertJsonPath('anulaciones.cantidad', 1);
        $this->getJson('/api/reportes/ventas-periodo')->assertJsonPath('anulaciones.cantidad', 1);
        $this->assertSame(2, Venta::where('estado', 'anulada')->count(), 'El ticket descartado sigue guardado como anulado');
    }

    // CajaPOS 0cad869
    public function test_ticket_en_espera_viejo_guardado_otra_vez_en_espera_toma_la_fecha_de_hoy(): void
    {
        $prod = $this->producto();
        Carbon::setTestNow('2026-12-09 18:00:00');
        $turno = $this->abrirTurno();
        $espera = $this->postJson('/api/ventas', ['turno_id' => $turno, 'estado' => 'en_espera', 'items' => [['producto_id' => $prod->id, 'cantidad' => 1]]])
            ->assertJsonPath('numero_dia', 1)->json('id');

        Carbon::setTestNow('2026-12-10 08:00:00');
        $this->postJson('/api/ventas', ['turno_id' => $turno, 'estado' => 'en_espera', 'venta_en_espera_id' => $espera,
            'items' => [['producto_id' => $prod->id, 'cantidad' => 2]]])->assertStatus(201)->assertJsonPath('numero_dia', 1);

        // Con el número de hoy va la fecha de hoy: si no, quedaba un #1 de ayer repetido
        $this->assertSame('2026-12-10', Venta::find($espera)->created_at->toDateString());
        Carbon::setTestNow();
    }

    // CajaPOS d2c3985
    public function test_mensajes_de_validacion_de_archivos_en_espanol(): void
    {
        $this->spy(ProcesoSegundoPlano::class);

        $this->postJson('/api/productos-csv/subir', ['archivo' => 'no es un archivo'])
            ->assertStatus(422)->assertJsonPath('errors.archivo.0', 'El campo archivo debe ser un archivo.');
        $this->assertSame('La confirmación de contraseña no coincide.', __('validation.confirmed', ['attribute' => 'contraseña']));
    }

    // CajaPOS 458108f
    public function test_la_base_sembrada_no_trae_la_ruta_de_respaldos_del_equipo_donde_se_armo(): void
    {
        $this->seed();

        // Vacío = storage/app/backups de cada instalación (BackupService ya lo resuelve así)
        $this->assertSame('', ConfiguracionSistema::where('clave', 'ruta_respaldo_local')->value('valor'));
    }
}
