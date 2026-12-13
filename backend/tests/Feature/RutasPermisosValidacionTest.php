<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdmin;
use App\Models\Cliente;
use App\Models\Departamento;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\Usuario;
use App\Models\Venta;
use App\Services\BackupService;
use App\Services\ProcesoSegundoPlano;
use App\Services\ReporteExcelDiarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Ruta;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Inventario de la API: cada ruta sin sesión, como cajero y como administrador, y cada ruta con
 * datos de forma inesperada (listas, textos largos, negativos): nunca un error 500.
 */
class RutasPermisosValidacionTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLICAS = ['api/sistema/publico', 'api/auth/login'];

    private Usuario $admin;

    private Usuario $cajero;

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Usuario::create(['nombre' => 'Admin', 'username' => 'admin', 'password' => '1234', 'rol' => 'admin', 'activo' => true]);
        $this->cajero = Usuario::create(['nombre' => 'Cajera', 'username' => 'cajera', 'password' => '1234', 'rol' => 'cajero', 'activo' => true]);
        $dep = Departamento::create(['nombre' => 'Panadería Propia']);
        $prod = Producto::create(['departamento_id' => $dep->id, 'codigo_barras' => '01', 'nombre' => 'Pan', 'precio_compra' => 100,
            'precio_venta' => 500, 'controlar_stock' => true, 'stock_actual' => 10, 'stock_minimo' => 0]);
        $cliente = Cliente::create(['nombre' => 'Ana']);
        $turno = TurnoCaja::create(['usuario_id' => $this->admin->id, 'numero_dia' => 1, 'fecha_apertura' => now(), 'estado' => 'abierto', 'monto_inicial' => 10000]);
        $venta = Venta::create(['numero_ticket' => 1, 'numero_dia' => 1, 'turno_id' => $turno->id, 'usuario_id' => $this->admin->id,
            'total' => 500, 'estado' => 'en_espera']);
        $this->ids = ['departamento' => $dep->id, 'producto' => $prod->id, 'cliente' => $cliente->id, 'turno' => $turno->id,
            'venta' => $venta->id, 'usuario' => $this->cajero->id];

        // Ninguna prueba toca archivos reales ni lanza procesos
        $this->mock(BackupService::class)->shouldReceive('generarRespaldo', 'respaldoDiarioSiFalta')
            ->andReturn(['archivo' => 'prueba.sqlite', 'ruta_local' => '/tmp/prueba.sqlite', 'copiado_usb' => false, 'fecha' => now()->toDateTimeString()]);
        $this->mock(ReporteExcelDiarioService::class)->shouldReceive('actualizarArchivoMaestro')
            ->andReturn(['guardado' => true, 'ruta' => '/tmp/prueba.xls', 'archivo' => 'prueba.xls', 'html' => '']);
        $this->mock(ProcesoSegundoPlano::class)->shouldReceive('artisan');
    }

    /** @return list<array{metodo: string, uri: string, admin: bool}> */
    private function rutas(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (Ruta $r) => str_starts_with($r->uri(), 'api/'))
            ->flatMap(fn (Ruta $r) => collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->map(fn ($m) => [
                'metodo' => $m,
                'uri' => preg_replace_callback('/\{(\w+)\}/', fn ($m) => $this->ids[$m[1]], $r->uri()),
                'plantilla' => $r->uri(),
                'admin' => in_array(EnsureAdmin::class, $r->gatherMiddleware(), true),
            ]))->values()->all();
    }

    public function test_hay_50_rutas_inventariadas(): void
    {
        // 50 rutas; las de editar aceptan PUT y PATCH: 53 combinaciones de método y ruta
        $this->assertCount(50, collect($this->rutas())->reject(fn ($r) => $r['metodo'] === 'PATCH'));
        $this->assertCount(53, $this->rutas());
    }

    public function test_sin_sesion_solo_responden_las_rutas_publicas(): void
    {
        foreach ($this->rutas() as $r) {
            $estado = $this->json($r['metodo'], '/'.$r['uri'])->status();
            if (in_array($r['plantilla'], self::PUBLICAS, true)) {
                $this->assertNotSame(401, $estado, "{$r['metodo']} {$r['uri']} debería ser pública");
            } else {
                $this->assertSame(401, $estado, "{$r['metodo']} {$r['uri']} sin sesión");
            }
        }
    }

    public function test_el_cajero_no_entra_a_las_rutas_de_administrador(): void
    {
        Sanctum::actingAs($this->cajero);
        $deAdmin = 0;
        foreach ($this->rutas() as $r) {
            $estado = $this->json($r['metodo'], '/'.$r['uri'])->status();
            if ($r['admin']) {
                $deAdmin++;
                $this->assertSame(403, $estado, "{$r['metodo']} {$r['uri']} como cajero");
            } else {
                $this->assertNotContains($estado, [401, 403, 500], "{$r['metodo']} {$r['uri']} como cajero");
            }
        }
        $this->assertSame(13, $deAdmin);
    }

    public function test_el_administrador_entra_a_todas_las_consultas(): void
    {
        Sanctum::actingAs($this->admin);
        foreach ($this->rutas() as $r) {
            if ($r['metodo'] !== 'GET' || $r['plantilla'] === 'api/productos-csv/descargar') {
                continue;
            }
            $this->json('GET', '/'.$r['uri'])->assertSuccessful();
        }
    }

    /** Datos con forma inesperada: cada campo conocido como lista, texto muy largo o negativo. */
    public static function datosRaros(): array
    {
        $campos = ['turno_id', 'cliente_id', 'producto_id', 'departamento_id', 'venta_en_espera_id', 'monto', 'monto_inicial',
            'tipo', 'metodo_pago', 'concepto', 'nombre', 'username', 'password', 'rol', 'codigo_barras', 'precio_venta',
            'precio_compra', 'cantidad', 'motivo', 'motivo_anulacion', 'items', 'pagos', 'total_efectivo_contado',
            'efectivo_dejado_caja', 'observaciones', 'configuraciones', 'activo', 'controlar_stock', 'stock_actual',
            'stock_minimo', 'mostrar_boton_rapido', 'telefono', 'notas', 'estado', 'idempotency_key', 'fecha', 'desde', 'hasta'];

        return [
            'listas' => [array_fill_keys($campos, ['1', '2'])],
            'listas anidadas' => [array_fill_keys($campos, [['a' => 1]])],
            'textos de 5000 letras' => [array_fill_keys($campos, str_repeat('ñ', 5000))],
            'negativos' => [array_fill_keys($campos, -1)],
            'items y pagos raros' => [['turno_id' => 1, 'items' => [['producto_id' => ['x'], 'cantidad' => ['1']]], 'pagos' => [['metodo_pago' => ['efectivo'], 'monto' => ['1']]], 'configuraciones' => ['nombre_negocio' => ['x']]]],
        ];
    }

    #[DataProvider('datosRaros')]
    public function test_ninguna_ruta_responde_500_ante_datos_raros(array $datos): void
    {
        Sanctum::actingAs($this->admin);
        $fallas = [];
        foreach ($this->rutas() as $r) {
            $respuesta = $r['metodo'] === 'GET'
                ? $this->json('GET', '/'.$r['uri'].'?'.http_build_query($datos))
                : $this->json($r['metodo'], '/'.$r['uri'], $datos);
            if ($respuesta->status() >= 500) {
                $fallas[] = "{$r['metodo']} {$r['uri']}: ".$respuesta->status().' '.substr((string) ($respuesta->json('message') ?? ''), 0, 120);
            }
        }
        $this->assertSame([], $fallas);
    }
}
