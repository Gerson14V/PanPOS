<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\ConfiguracionSistema;
use App\Models\Departamento;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\Usuario;
use App\Services\BackupService;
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
}
