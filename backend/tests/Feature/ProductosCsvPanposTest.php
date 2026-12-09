<?php

namespace Tests\Feature;

use App\Models\Departamento;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\ProcesoSegundoPlano;
use App\Services\ProductosCsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Reglas propias de PanPOS al importar/exportar productos (lo demás viene probado de CajaPOS). */
class ProductosCsvPanposTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $admin;

    private string $almacen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->almacen = storage_path('framework/testing/storage_'.uniqid());
        $this->app->useStoragePath($this->almacen);
        $this->spy(ProcesoSegundoPlano::class);
        $this->admin = Usuario::create(['nombre' => 'Admin', 'username' => 'admin', 'password' => '1234', 'rol' => 'admin', 'activo' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->almacen);
        parent::tearDown();
    }

    private function servicio(): ProductosCsvService
    {
        return app(ProductosCsvService::class);
    }

    private function csv(string ...$filas): string
    {
        return implode(';', ProductosCsvService::ENCABEZADOS)."\n".implode("\n", $filas)."\n";
    }

    public function test_venta_hecha_entre_la_vista_previa_y_aplicar_no_se_deshace(): void
    {
        Sanctum::actingAs($this->admin);
        $dep = Departamento::create(['nombre' => 'Panadería Propia']);
        $pan = Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '01', 'nombre' => 'Pan', 'precio_compra' => 100,
            'precio_venta' => 500, 'controlar_stock' => true, 'stock_actual' => 10, 'stock_minimo' => 0]);
        // Archivo exportado con 10 unidades y precio nuevo
        $csv = $this->csv('01;Pan casero;Panadería Propia;100;600;si;10;0;no;si');
        $this->assertSame('actualizar', $this->servicio()->analizar($csv)['filas'][0]['accion']);

        // Mientras el administrador revisa la vista previa, la caja vende 2
        $turno = $this->postJson('/api/turnos/abrir', ['monto_inicial' => 0])->assertStatus(201)->json('id');
        $this->postJson('/api/ventas', [
            'idempotency_key' => 'venta-durante-importacion', 'turno_id' => $turno, 'estado' => 'completada',
            'items' => [['producto_id' => $pan->id, 'cantidad' => 2]],
            'pagos' => [['metodo_pago' => 'efectivo', 'monto' => 1000]],
        ])->assertStatus(201);

        $this->servicio()->aplicar($csv, $this->admin->id);

        $pan->refresh();
        $this->assertSame(['Pan casero', 600.0, 8], [$pan->nombre, (float) $pan->precio_venta, (int) $pan->stock_actual]);
        // En el kardex solo queda la venta: la importación no hizo ningún ajuste
        $this->assertSame(['venta'], MovimientoInventario::where('producto_id', $pan->id)->pluck('tipo')->all());
    }

    public function test_ida_y_vuelta_exportar_importar_exportar_da_el_mismo_archivo(): void
    {
        $dep = Departamento::create(['nombre' => 'Dos Pinos']);
        $raro = Departamento::create(['nombre' => 'Café; "Tres Ríos" & Cía']);
        Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '0012', 'nombre' => 'Leche 1 L', 'precio_compra' => 750.25,
            'precio_venta' => 1050.5, 'controlar_stock' => true, 'stock_actual' => 24, 'stock_minimo' => 3, 'mostrar_boton_rapido' => true]);
        Producto::create(['departamento_id' => $raro->id, 'codigo_barras' => '=1+1', 'nombre' => "Ñoquis\n\"caseros\"", 'precio_compra' => 0,
            'precio_venta' => 0, 'controlar_stock' => false, 'stock_actual' => 0, 'stock_minimo' => 0, 'activo' => false]);
        $primero = $this->servicio()->exportar();

        MovimientoInventario::query()->delete();
        Producto::query()->delete();
        Departamento::query()->delete();
        $resultado = $this->servicio()->aplicar($primero, $this->admin->id);

        $this->assertSame(2, $resultado['crear']);
        $this->assertSame(2, $resultado['departamentos_nuevos']);
        $this->assertSame($primero, $this->servicio()->exportar(), 'Sin ninguna diferencia');
    }

    public function test_existencia_inicial_va_al_kardex_solo_si_se_controla(): void
    {
        $this->servicio()->aplicar($this->csv(
            '1;Con control;General;0;500;si;5;0;no;si',
            '2;Sin control;General;0;500;no;5;0;no;si',
            '3;Con control en cero;General;0;500;si;0;0;no;si',
        ), $this->admin->id);

        $this->assertSame(5, (int) Producto::where('codigo_barras', '2')->value('stock_actual'));
        $movimientos = MovimientoInventario::with('producto:id,codigo_barras')->get();
        $this->assertSame(['1'], $movimientos->pluck('producto.codigo_barras')->all());
        $this->assertSame(['entrada', 5, $this->admin->id], [$movimientos[0]->tipo, (int) $movimientos[0]->cantidad, (int) $movimientos[0]->usuario_id]);
    }

    public function test_textos_demasiado_largos_se_rechazan_como_en_la_pantalla_de_productos(): void
    {
        $filas = $this->servicio()->analizar($this->csv(
            str_repeat('9', 51).';Pan;General;0;500;si;1;0;no;si',
            '10;'.str_repeat('a', 151).';General;0;500;si;1;0;no;si',
            '11;Pan;'.str_repeat('d', 101).';0;500;si;1;0;no;si',
            '12;'.str_repeat('ñ', 150).';'.str_repeat('é', 100).';0;500;si;1;0;no;si',
        ))['filas'];

        $this->assertStringContainsString('codigo_barras tiene más de 50', implode(' ', $filas[0]['errores']));
        $this->assertStringContainsString('nombre tiene más de 150', implode(' ', $filas[1]['errores']));
        $this->assertStringContainsString('departamento tiene más de 100', implode(' ', $filas[2]['errores']));
        $this->assertSame('crear', $filas[3]['accion'], 'Los límites cuentan caracteres, no bytes');
    }

    public function test_productos_importados_aparecen_en_el_catalogo_de_la_caja(): void
    {
        Sanctum::actingAs(Usuario::create(['nombre' => 'Caja', 'username' => 'caja', 'password' => '1234', 'rol' => 'cajero', 'activo' => true]));
        $this->servicio()->aplicar($this->csv(
            '7441;Baguette;Panadería Propia;250;500;no;0;0;si;si',
            '7442;Viejo;Panadería Propia;250;500;no;0;0;no;no',
        ), $this->admin->id);

        // La caja recarga GET /productos y GET /departamentos al terminar: solo los activos
        $this->getJson('/api/productos')->assertStatus(200)->assertJsonCount(1)
            ->assertJsonPath('0.codigo_barras', '7441')->assertJsonPath('0.mostrar_boton_rapido', true)
            ->assertJsonPath('0.departamento.nombre', 'Panadería Propia');
        $this->getJson('/api/departamentos')->assertJsonPath('0.nombre', 'Panadería Propia');
    }
}
