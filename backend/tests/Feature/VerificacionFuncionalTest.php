<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\ConfiguracionSistema;
use App\Models\Departamento;
use App\Models\MovimientoCaja;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\Usuario;
use App\Models\Venta;
use App\Services\BackupService;
use App\Services\ReporteExcelDiarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Errores encontrados en la verificación funcional completa (docs/INFORME_VERIFICACION.md). */
class VerificacionFuncionalTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Usuario::create(['nombre' => 'Admin', 'username' => 'admin', 'password' => '1234', 'rol' => 'admin', 'activo' => true]);
        Sanctum::actingAs($this->admin);
    }

    public function test_usuario_enviado_como_lista_responde_422_y_no_500(): void
    {
        $this->postJson('/api/usuarios', ['nombre' => 'Luis', 'username' => ['luis'], 'password' => '1234', 'rol' => 'cajero'])
            ->assertStatus(422)->assertJsonValidationErrors('username');
        $this->putJson("/api/usuarios/{$this->admin->id}", ['username' => ['admin']])
            ->assertStatus(422)->assertJsonValidationErrors('username');
        $this->assertSame(1, Usuario::count());
    }

    public function test_desactivar_un_proveedor_con_productos_activos_por_put_se_rechaza_como_al_eliminarlo(): void
    {
        $dep = Departamento::create(['nombre' => 'Dos Pinos']);
        Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '01', 'nombre' => 'Leche', 'precio_compra' => 1,
            'precio_venta' => 2, 'controlar_stock' => false, 'stock_actual' => 0, 'stock_minimo' => 0]);

        $this->putJson("/api/departamentos/{$dep->id}", ['activo' => false])->assertStatus(422)->assertJsonValidationErrors('proveedor');
        $this->assertTrue((bool) $dep->fresh()->activo);
        $this->putJson("/api/departamentos/{$dep->id}", ['nombre' => 'Dos Pinos S.A.'])->assertOk(); // renombrar sigue igual
    }

    public function test_usuario_desactivado_no_puede_ingresar(): void
    {
        Usuario::create(['nombre' => 'Ex', 'username' => 'ex', 'password' => '1234', 'rol' => 'cajero', 'activo' => false]);
        $this->postJson('/api/auth/login', ['username' => 'ex', 'password' => '1234'])
            ->assertStatus(422)->assertJsonPath('errors.credenciales.0', 'Esta cuenta de usuario fue eliminada o desactivada.');
    }

    public function test_mas_de_10_ingresos_por_minuto_se_frenan(): void
    {
        foreach (range(1, 10) as $_) {
            $this->postJson('/api/auth/login', ['username' => 'admin', 'password' => 'mala'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['username' => 'admin', 'password' => '1234'])->assertStatus(429);
    }

    public function test_excel_diario_bloqueado_no_impide_cerrar_el_turno_y_avisa(): void
    {
        $carpeta = storage_path('framework/testing/excel_bloqueado');
        File::ensureDirectoryExists($carpeta);
        file_put_contents("$carpeta/Ventas_Diarias_PanPOS.xls", 'abierto en Excel');
        chmod("$carpeta/Ventas_Diarias_PanPOS.xls", 0444);
        chmod($carpeta, 0555); // como un archivo abierto en Excel: no se puede reemplazar
        ConfiguracionSistema::updateOrCreate(['clave' => 'ruta_excel_maestro'], ['valor' => $carpeta]);
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo')->andReturn(['archivo' => 'x.sqlite', 'copiado_usb' => false]);
        $turno = TurnoCaja::create(['usuario_id' => $this->admin->id, 'numero_dia' => 1, 'fecha_apertura' => now(), 'estado' => 'abierto', 'monto_inicial' => 0]);

        try {
            $r = $this->postJson("/api/turnos/{$turno->id}/cerrar", ['total_efectivo_contado' => 0])->assertOk();
            $this->assertSame('cerrado', $turno->fresh()->estado);
            $this->assertFalse($r->json('excel_diario.guardado'));
            $this->assertNotEmpty($r->json('advertencias'));
            $this->assertSame('abierto en Excel', file_get_contents("$carpeta/Ventas_Diarias_PanPOS.xls"));
        } finally {
            chmod($carpeta, 0755);
            File::deleteDirectory($carpeta);
        }
    }

    public function test_consultas_filtros_y_reportes(): void
    {
        $dep = Departamento::create(['nombre' => 'Panadería Propia']);
        foreach (range(1, 99) as $i) {
            Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'nombre' => "P$i",
                'precio_compra' => 1, 'precio_venta' => 2, 'controlar_stock' => $i === 1, 'stock_actual' => 0, 'stock_minimo' => 0]);
        }
        // Códigos cortos 01-99 agotados: no sugiere ninguno
        $this->getJson('/api/productos/sugerir-codigo-corto')->assertOk()->assertJsonPath('codigo_sugerido', null);
        // Sin existencias: solo los que controlan existencia y están en 0
        $this->assertCount(1, $this->getJson('/api/productos?bajo_stock=1')->json());
        // Clientes con deuda
        Cliente::create(['nombre' => 'Debe', 'saldo_deudor' => 100]);
        Cliente::create(['nombre' => 'No debe']);
        $this->assertSame(['Debe'], array_column($this->getJson('/api/clientes?con_deuda=1')->json(), 'nombre'));
        // Reporte con el rango al revés se ordena solo; día futuro sin datos
        $this->getJson('/api/reportes/ventas-periodo?desde=2026-12-31&hasta=2026-12-01')->assertOk();
        $this->getJson('/api/turnos/corte-dia?fecha='.now()->addDay()->toDateString())->assertOk()->assertJsonPath('sin_datos', true);
        $this->getJson('/api/turnos?fecha=2026-13-45')->assertStatus(422);
        $this->getJson('/api/turnos/fechas-disponibles')->assertOk();
        $this->getJson('/api/inventario/movimientos')->assertOk();
    }

    private function cajaConProducto(int $stock = 5): array
    {
        $dep = Departamento::create(['nombre' => 'Abarrotes']);
        $prod = Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '7441', 'nombre' => 'Coca', 'precio_compra' => 500,
            'precio_venta' => 1000, 'controlar_stock' => true, 'stock_actual' => $stock, 'stock_minimo' => 0]);
        $turno = $this->postJson('/api/turnos/abrir', ['monto_inicial' => 2000])->assertCreated()->json('id');

        return [$prod, $turno];
    }

    public function test_existencias_insuficientes_por_la_api_y_eliminar_producto_sin_ventas(): void
    {
        [$prod, $turno] = $this->cajaConProducto(2);
        $this->postJson('/api/ventas', ['turno_id' => $turno, 'items' => [['producto_id' => $prod->id, 'cantidad' => 3]],
            'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 3000]]])
            ->assertStatus(422)->assertJsonPath('errors.items.0', 'Sin existencias suficientes de "Coca". Disponible: 2, solicitado: 3.');
        $this->assertSame(2, $prod->fresh()->stock_actual);

        $this->postJson("/api/productos/{$prod->id}/stock", ['tipo' => 'entrada', 'cantidad' => 1])->assertOk();
        $this->deleteJson("/api/productos/{$prod->id}")->assertOk();
        $this->assertNull($prod->fresh(), 'sin ventas se borra, con su kardex');
        $this->assertSame(0, MovimientoInventario::count());
    }

    public function test_prestamo_mayor_que_la_gaveta_y_abono_repetido_por_reintento(): void
    {
        [, $turno] = $this->cajaConProducto();
        $cliente = Cliente::create(['nombre' => 'Ana']);
        $prestamo = fn (float $monto, string $clave) => $this->postJson("/api/clientes/{$cliente->id}/operacion-credito", ['turno_id' => $turno,
            'tipo' => 'prestamo_cliente', 'metodo_pago' => 'efectivo', 'monto' => $monto, 'concepto' => 'Préstamo', 'idempotency_key' => $clave]);
        $prestamo(2000.01, 'p1')->assertStatus(422)->assertJsonValidationErrors('monto');
        $prestamo(1500, 'p2')->assertCreated();
        $abono = fn () => $this->postJson("/api/clientes/{$cliente->id}/operacion-credito", ['turno_id' => $turno,
            'tipo' => 'abono_cliente', 'metodo_pago' => 'sinpe', 'monto' => 500, 'concepto' => 'Abono', 'idempotency_key' => 'a1']);
        $abono()->assertCreated();
        $abono()->assertCreated(); // reintento con la misma clave: no se cobra dos veces
        $this->assertSame(1000.0, (float) $cliente->fresh()->saldo_deudor);
        $this->assertSame(1, MovimientoCaja::where('tipo', 'abono_cliente')->count());
    }

    public function test_anular_dos_veces_o_una_venta_de_un_turno_cerrado_se_rechaza(): void
    {
        [$prod, $turno] = $this->cajaConProducto();
        $venta = fn () => $this->postJson('/api/ventas', ['turno_id' => $turno, 'items' => [['producto_id' => $prod->id, 'cantidad' => 1]],
            'pagos' => [['metodo_pago' => 'tarjeta', 'monto' => 1000]]])->assertCreated()->json('id');
        $v1 = $venta();
        $v2 = $venta();
        $this->postJson("/api/ventas/{$v1}/anular", ['motivo_anulacion' => 'Error'])->assertOk();
        $this->postJson("/api/ventas/{$v1}/anular", ['motivo_anulacion' => 'Otra vez'])->assertStatus(422);
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo')->andReturn(['archivo' => 'x', 'copiado_usb' => false]);
        $this->mock(ReporteExcelDiarioService::class)->shouldReceive('actualizarArchivoMaestro')->andReturn(['guardado' => true, 'archivo' => 'x.xls', 'html' => '']);
        $this->postJson("/api/turnos/{$turno}/cerrar", ['total_efectivo_contado' => 2000])->assertOk();
        $this->postJson("/api/ventas/{$v2}/anular", ['motivo_anulacion' => 'Tarde'])->assertStatus(422);
        $this->assertSame('completada', Venta::find($v2)->estado);
        $this->assertSame(4, $prod->fresh()->stock_actual);
    }

    public function test_editar_cliente_por_la_api_con_tildes_y_espacios(): void
    {
        $cliente = Cliente::create(['nombre' => 'Ana']);
        $this->putJson("/api/clientes/{$cliente->id}", ['nombre' => '  Ana María Peña  ', 'telefono' => ' 8888-1234 ', 'notas' => 'Paga los "viernes"'])
            ->assertOk()->assertJsonPath('nombre', 'Ana María Peña')->assertJsonPath('telefono', '8888-1234');
        $this->putJson("/api/clientes/{$cliente->id}", ['nombre' => ''])->assertStatus(422)->assertJsonValidationErrors('nombre');
        $this->putJson("/api/clientes/{$cliente->id}", ['nombre' => str_repeat('ñ', 151)])->assertStatus(422);
        $this->assertSame('Ana María Peña', $cliente->fresh()->nombre);
    }
}
