<?php

namespace App\Services;

use App\Models\Departamento;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Catálogo de productos en CSV: exportar todo y volver a importarlo, también desde
 * el archivo de otro sistema o de Excel (se asigna qué columna es cada campo).
 * Importar actualiza por codigo_barras (sin tocar las existencias de los productos
 * que ya existen), crea los departamentos que falten y primero se analiza (vista previa con errores por fila) antes de aplicar.
 *
 * Las tres tareas corren con `php artisan panpos:productos-csv {accion}` como
 * proceso aparte (el servidor `php -S` atiende una petición a la vez y la caja no
 * debe quedarse esperando); la pantalla consulta su estado en
 * storage/app/importaciones/tarea.json. Portado de CajaPOS.
 */
class ProductosCsvService
{
    public const ENCABEZADOS = [
        'codigo_barras', 'nombre', 'departamento', 'precio_compra', 'precio_venta',
        'controlar_stock', 'stock_actual', 'stock_minimo', 'mostrar_boton_rapido', 'activo',
    ];

    public const OBLIGATORIOS = ['codigo_barras', 'nombre', 'precio_venta'];

    private const BOOLEANOS = ['controlar_stock', 'mostrar_boton_rapido', 'activo'];

    // Valores de un producto nuevo cuando la celda viene vacía (controlar_stock depende de si hay existencias)
    private const POR_DEFECTO = [
        'departamento' => 'General', 'precio_compra' => 0.0, 'stock_actual' => 0, 'stock_minimo' => 0,
        'mostrar_boton_rapido' => false, 'activo' => true,
    ];

    // Títulos de columna habituales en otros sistemas, ya normalizados (sin tildes ni signos)
    private const ALIAS = [
        'codigo_barras' => ['codigo barras', 'codigo', 'cod', 'cod barras', 'codigo producto', 'codigo articulo', 'barcode', 'ean', 'upc', 'sku', 'plu', 'clave', 'referencia', 'ref'],
        'nombre' => ['nombre', 'descripcion', 'articulo', 'producto', 'nombre producto', 'nombre articulo', 'descripcion producto', 'descripcion articulo', 'detalle', 'item'],
        'departamento' => ['departamento', 'categoria', 'familia', 'grupo', 'linea', 'seccion', 'rubro', 'depto', 'proveedor'],
        'precio_compra' => ['precio compra', 'costo', 'costo unitario', 'precio costo', 'costo promedio', 'compra', 'p compra', 'pc'],
        'precio_venta' => ['precio venta', 'precio', 'pvp', 'venta', 'precio publico', 'precio unitario', 'precio detalle', 'precio final', 'p venta', 'pv'],
        'stock_actual' => ['stock actual', 'stock', 'existencia', 'existencias', 'existencia actual', 'cantidad', 'inventario', 'cant', 'unidades', 'disponible'],
        'stock_minimo' => ['stock minimo', 'minimo', 'existencia minima', 'stock min', 'inventario minimo', 'cantidad minima', 'min'],
        'controlar_stock' => ['controlar stock', 'controlar existencia', 'control inventario', 'inventariable'],
        'mostrar_boton_rapido' => ['mostrar boton rapido', 'boton rapido', 'favorito'],
        'activo' => ['activo', 'habilitado'],
    ];

    // Al buscar un alias dentro de un título largo, los campos más específicos van primero
    // ("precio de compra" no debe tomarse como precio de venta)
    private const ORDEN_PARECIDOS = ['precio_compra', 'stock_minimo', 'stock_actual', 'precio_venta', 'codigo_barras', 'nombre', 'departamento'];

    // Si una tarea quedó "en proceso" más de esto, se da por caída (p. ej. se apagó la PC)
    private const SEGUNDOS_TAREA_CAIDA = 120;

    public function __construct(
        private CsvService $csv,
        private ProcesoSegundoPlano $procesos,
        private BackupService $respaldos,
    ) {}

    public function rutaArchivoImportar(): string
    {
        return storage_path('app/importaciones/productos.csv');
    }

    public function rutaExportacion(): string
    {
        return storage_path('app/importaciones/productos_exportados.csv');
    }

    private function rutaAsignacion(): string
    {
        return storage_path('app/importaciones/asignacion.json');
    }

    public function tarea(): ?array
    {
        $ruta = storage_path('app/importaciones/tarea.json');

        return File::exists($ruta) ? json_decode(File::get($ruta), true) : null;
    }

    /**
     * Valida que se pueda empezar y lanza el proceso aparte. $preparar corre
     * antes del lanzamiento (p. ej. guardar el archivo subido).
     */
    public function iniciar(string $accion, ?int $usuarioId = null, ?\Closure $preparar = null): void
    {
        $tarea = $this->tarea();
        if ($tarea && $tarea['estado'] === 'en_proceso'
            && Carbon::parse($tarea['inicio'])->diffInSeconds(now()) < self::SEGUNDOS_TAREA_CAIDA) {
            throw ValidationException::withMessages(['archivo' => 'Ya hay una tarea de productos CSV en proceso. Espere a que termine.']);
        }
        if ($accion === 'aplicar' && ! ($tarea && $tarea['accion'] === 'analizar' && $tarea['estado'] === 'listo'
            && empty($tarea['resultado']['requiere_asignacion'])
            && $tarea['resultado']['resumen']['errores'] === 0 && File::exists($this->rutaArchivoImportar()))) {
            throw ValidationException::withMessages(['archivo' => 'Primero elija el archivo y revise la vista previa sin errores.']);
        }

        if ($preparar) {
            $preparar();
        }
        $this->guardarTarea(['accion' => $accion, 'estado' => 'en_proceso', 'inicio' => now()->toDateTimeString()]);
        $this->procesos->artisan('panpos:productos-csv', $accion, ...($usuarioId ? [(string) $usuarioId] : []));
    }

    /** Archivo nuevo: se olvida la asignación de columnas del anterior y se analiza aparte. */
    public function subir(string $rutaTemporal): void
    {
        $this->iniciar('analizar', null, function () use ($rutaTemporal) {
            File::ensureDirectoryExists(dirname($this->rutaArchivoImportar()));
            File::copy($rutaTemporal, $this->rutaArchivoImportar());
            File::delete($this->rutaAsignacion());
        });
    }

    /**
     * Paso "Asignar columnas": guarda qué columna del archivo es cada campo y vuelve a
     * analizar. $config = ['encabezado' => bool, 'asignacion' => [campo => índice|null]].
     */
    public function reanalizar(array $config): void
    {
        if (! File::exists($this->rutaArchivoImportar())) {
            throw ValidationException::withMessages(['archivo' => 'Primero elija el archivo.']);
        }
        $config = $this->normalizarConfig($config);
        $this->iniciar('analizar', null, fn () => File::put($this->rutaAsignacion(), json_encode($config)));
    }

    /** Lo ejecuta el comando artisan: hace la tarea y deja el resultado (o el error) para la pantalla. */
    public function ejecutar(string $accion, ?int $usuarioId = null): array
    {
        $tarea = ['accion' => $accion, 'estado' => 'listo', 'inicio' => $this->tarea()['inicio'] ?? now()->toDateTimeString()];
        try {
            $tarea['resultado'] = match ($accion) {
                'exportar' => $this->guardarExportacion(),
                'analizar' => $this->analizarArchivoSubido(),
                'aplicar' => $this->aplicarArchivoSubido((int) $usuarioId),
            };
            if ($accion === 'aplicar') {
                File::delete([$this->rutaArchivoImportar(), $this->rutaAsignacion()]);
            }
        } catch (ValidationException $e) {
            $tarea['estado'] = 'error';
            $tarea['error'] = collect($e->errors())->flatten()->first();
        } catch (\Throwable $e) {
            Log::error("Productos CSV ({$accion}): ".$e->getMessage());
            $tarea['estado'] = 'error';
            $tarea['error'] = 'No se pudo completar: '.$e->getMessage();
        }

        $this->guardarTarea($tarea + ['fin' => now()->toDateTimeString()]);

        return $tarea;
    }

    private function guardarTarea(array $tarea): void
    {
        $ruta = storage_path('app/importaciones/tarea.json');
        File::ensureDirectoryExists(dirname($ruta));
        File::put($ruta.'.tmp', json_encode($tarea, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        File::move($ruta.'.tmp', $ruta);
    }

    private function asignacionGuardada(): ?array
    {
        return File::exists($this->rutaAsignacion()) ? json_decode(File::get($this->rutaAsignacion()), true) : null;
    }

    /**
     * Con el formato conocido (el que exporta PanPOS o CajaPOS) o una asignación ya elegida, la vista
     * previa sale de una vez; si no, devuelve lo detectado para el paso "Asignar columnas".
     */
    private function analizarArchivoSubido(): array
    {
        $contenido = File::get($this->rutaArchivoImportar());
        $config = $this->asignacionGuardada();
        if ($config === null) {
            $deteccion = $this->detectar($contenido);
            if ($deteccion['formato'] === null) {
                return [
                    'requiere_asignacion' => true,
                    'deteccion' => $deteccion,
                    'filas' => [],
                    'departamentos_nuevos' => [],
                    'resumen' => ['crear' => 0, 'actualizar' => 0, 'sin_cambios' => 0, 'errores' => 0],
                ];
            }
        }

        return $this->analizar($contenido, $config);
    }

    /**
     * Respaldo de la base antes de tocar el catálogo; luego aplica todo junto.
     * Sin respaldo no se importa: en la caja hay datos reales.
     */
    private function aplicarArchivoSubido(int $usuarioId): array
    {
        try {
            $respaldo = $this->respaldos->generarRespaldo('importacion_csv');
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'archivo' => 'No se pudo respaldar la base de datos antes de importar ('.$e->getMessage().'). No se aplicó ningún cambio.',
            ]);
        }

        return $this->aplicar(File::get($this->rutaArchivoImportar()), $usuarioId, $this->asignacionGuardada())
            + ['respaldo' => $respaldo['archivo']];
    }

    /** Guarda el catálogo para descargarlo (GET productos-csv/descargar). */
    public function guardarExportacion(): array
    {
        $filas = $this->filasExportacion();
        $this->csv->escribir($this->rutaExportacion(), self::ENCABEZADOS, $filas);

        return ['archivo' => 'productos_PanPOS_'.now()->format('Y-m-d_H-i').'.csv', 'productos' => count($filas)];
    }

    public function exportar(): string
    {
        return $this->csv->aTexto(self::ENCABEZADOS, $this->filasExportacion());
    }

    private function filasExportacion(): array
    {
        $productos = Producto::with('departamento:id,nombre')->orderBy('nombre')->get();

        return $productos->map(fn (Producto $p) => [
            $p->codigo_barras,
            $p->nombre,
            $p->departamento?->nombre ?? '',
            (float) $p->precio_compra,
            (float) $p->precio_venta,
            $p->controlar_stock ? 'si' : 'no',
            (int) $p->stock_actual,
            (int) $p->stock_minimo,
            $p->mostrar_boton_rapido ? 'si' : 'no',
            $p->activo ? 'si' : 'no',
        ])->all();
    }

    /**
     * Lo que se sabe del archivo antes de importarlo: codificación, separador, si la
     * primera fila son títulos, sus columnas con ejemplos y la asignación sugerida.
     */
    public function detectar(string $contenido): array
    {
        return $this->inspeccionar($this->csv->leerArchivo($contenido));
    }

    /** $encabezado: lo que eligió el admin; si es null, se adivina. */
    private function inspeccionar(array $archivo, ?bool $encabezado = null): array
    {
        if (! $archivo['filas']) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no tiene productos.']);
        }
        $primera = $archivo['filas'][0]['celdas'];
        $formato = $this->formatoConocido($primera);
        $encabezado ??= $formato !== null || $this->pareceEncabezado($archivo['filas']);
        $datos = array_slice($archivo['filas'], $encabezado ? 1 : 0);

        $cantidad = max(array_map(fn ($f) => count($f['celdas']), array_slice($archivo['filas'], 0, 50)));
        $columnas = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $columnas[] = [
                'indice' => $i,
                'titulo' => $encabezado && ($primera[$i] ?? '') !== '' ? $primera[$i] : 'Columna '.($i + 1),
                'muestra' => array_map(fn ($f) => $f['celdas'][$i] ?? '', array_slice($datos, 0, 3)),
            ];
        }

        return [
            'codificacion' => $archivo['codificacion'],
            'separador' => CsvService::SEPARADORES[$archivo['separador']],
            'encabezado' => $encabezado,
            'formato' => $formato,
            'total_filas' => count($datos),
            'columnas' => $columnas,
            'asignacion' => $encabezado ? $this->asignacionSugerida($primera, $formato) : array_fill_keys(self::ENCABEZADOS, null),
        ];
    }

    /** 'panpos' si trae las columnas que exportan PanPOS y CajaPOS (son las mismas), si no null. */
    private function formatoConocido(array $primera): ?string
    {
        $titulos = array_map(fn ($t) => mb_strtolower($t), $primera);

        return ! array_diff(self::ENCABEZADOS, $titulos) ? 'panpos' : null;
    }

    /** Títulos si alguna celda es un nombre de campo conocido, o si son texto sobre filas con números. */
    private function pareceEncabezado(array $filas): bool
    {
        foreach ($filas[0]['celdas'] as $celda) {
            if ($this->campoPorAlias(self::normalizarTitulo($celda)) !== null) {
                return true;
            }
        }
        $tieneNumero = fn (array $celdas) => (bool) array_filter($celdas, fn ($c) => $c !== '' && CsvService::leerNumero($c) !== null);
        if ($tieneNumero($filas[0]['celdas'])) {
            return false;
        }
        foreach (array_slice($filas, 1, 5) as $fila) {
            if ($tieneNumero($fila['celdas'])) {
                return true;
            }
        }

        return false;
    }

    private function campoPorAlias(string $titulo): ?string
    {
        foreach (self::ALIAS as $campo => $alias) {
            if ($titulo !== '' && in_array($titulo, $alias, true)) {
                return $campo;
            }
        }

        return null;
    }

    /** @return array<string, ?int> campo => índice de columna */
    private function asignacionSugerida(array $titulos, ?string $formato): array
    {
        $asignacion = array_fill_keys(self::ENCABEZADOS, null);
        if ($formato !== null) {
            // Mismos nombres de columna que exporta PanPOS, en cualquier orden
            foreach ($titulos as $i => $titulo) {
                $campo = mb_strtolower($titulo);
                if (array_key_exists($campo, $asignacion) && $asignacion[$campo] === null) {
                    $asignacion[$campo] = $i;
                }
            }

            return $asignacion;
        }

        $normalizados = array_map(fn ($t) => self::normalizarTitulo($t), $titulos);
        // 1) Título igual a un nombre conocido
        foreach ($normalizados as $i => $titulo) {
            $campo = $this->campoPorAlias($titulo);
            if ($campo !== null && $asignacion[$campo] === null) {
                $asignacion[$campo] = $i;
            }
        }
        // 2) Título que contiene un nombre conocido ("Precio de venta ₡", "Cantidad en bodega")
        foreach (self::ORDEN_PARECIDOS as $campo) {
            if ($asignacion[$campo] !== null) {
                continue;
            }
            $alias = self::ALIAS[$campo];
            usort($alias, fn ($a, $b) => strlen($b) <=> strlen($a));
            foreach ($alias as $nombre) {
                foreach ($normalizados as $i => $titulo) {
                    if (! in_array($i, $asignacion, true) && str_contains(" {$titulo} ", " {$nombre} ")) {
                        $asignacion[$campo] = $i;

                        continue 3;
                    }
                }
            }
        }

        return $asignacion;
    }

    private static function sinTildes(string $texto): string
    {
        return strtr(mb_strtolower(trim($texto)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }

    private static function normalizarTitulo(string $titulo): string
    {
        $texto = str_replace('ñ', 'n', self::sinTildes($titulo));
        $palabras = array_diff(explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', $texto))), ['de', 'del', 'la', 'el', 'los', 'las', 'en', 'por']);

        return implode(' ', $palabras);
    }

    /** Mismo departamento aunque cambien mayúsculas, tildes o espacios ("Lácteos" = "LACTEOS"). */
    private static function claveDepartamento(string $nombre): string
    {
        return preg_replace('/\s+/u', ' ', self::sinTildes($nombre));
    }

    /** @return array<string, string> clave normalizada => nombre guardado (los activos tienen prioridad) */
    private function departamentosPorClave(): array
    {
        return Departamento::orderBy('activo')->pluck('nombre')
            ->mapWithKeys(fn ($n) => [self::claveDepartamento($n) => $n])->all();
    }

    /** Valida la forma de la asignación que llega de la pantalla y deja solo campos conocidos. */
    private function normalizarConfig(array $config): array
    {
        $asignacion = array_fill_keys(self::ENCABEZADOS, null);
        foreach (self::ENCABEZADOS as $campo) {
            $valor = $config['asignacion'][$campo] ?? null;
            $asignacion[$campo] = $valor === null || $valor === '' ? null : (int) $valor;
        }
        foreach (self::OBLIGATORIOS as $campo) {
            if ($asignacion[$campo] === null) {
                throw ValidationException::withMessages(['asignacion' => "Elija la columna de {$campo} (es obligatoria)."]);
            }
        }
        $usadas = array_filter($asignacion, fn ($v) => $v !== null);
        if (count($usadas) !== count(array_unique($usadas))) {
            throw ValidationException::withMessages(['asignacion' => 'Una misma columna está asignada a dos campos.']);
        }

        return ['encabezado' => (bool) ($config['encabezado'] ?? true), 'asignacion' => $asignacion];
    }

    /**
     * Vista previa: qué haría la importación con cada fila, sin guardar nada.
     * Cada fila trae su acción (crear, actualizar, sin_cambios) o sus errores, y avisos.
     * Sin $config solo acepta los formatos conocidos; con él, cualquier archivo.
     */
    public function analizar(string $contenido, ?array $config = null): array
    {
        $archivo = $this->csv->leerArchivo($contenido);
        $deteccion = $this->inspeccionar($archivo, $config === null ? null : (bool) ($config['encabezado'] ?? true));
        if ($config === null) {
            if ($deteccion['formato'] === null) {
                $faltan = array_diff(self::ENCABEZADOS, array_map(fn ($t) => mb_strtolower($t), $archivo['filas'][0]['celdas']));
                throw ValidationException::withMessages([
                    'archivo' => 'El archivo no tiene las columnas de PanPOS (faltan: '.implode(', ', $faltan).'). Asigne las columnas a mano.',
                ]);
            }
            $config = ['encabezado' => true, 'asignacion' => $deteccion['asignacion']];
        }
        $config = $this->normalizarConfig($config);
        $asignacion = $config['asignacion'];
        foreach ($asignacion as $campo => $indice) {
            if ($indice !== null && $indice >= count($deteccion['columnas'])) {
                throw ValidationException::withMessages(['asignacion' => "La columna elegida para {$campo} no existe en el archivo."]);
            }
        }

        $filas = array_slice($archivo['filas'], $config['encabezado'] ? 1 : 0);
        if (! $filas) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no tiene productos.']);
        }

        $existentes = Producto::with('departamento:id,nombre')->get()->keyBy('codigo_barras');
        $departamentos = $this->departamentosPorClave();
        $departamentosNuevos = [];
        $vistos = [];
        $resultado = [];
        foreach ($filas as ['linea' => $linea, 'celdas' => $celdas]) {
            $datos = [];
            foreach (self::ENCABEZADOS as $campo) {
                $datos[$campo] = $asignacion[$campo] === null ? '' : ($celdas[$asignacion[$campo]] ?? '');
            }
            $existente = $existentes->get($datos['codigo_barras']);
            [$valores, $errores, $avisos] = $this->validarFila($datos, $asignacion, $existente);

            if (isset($vistos[$datos['codigo_barras']])) {
                $errores[] = "El código de barras ya aparece en la línea {$vistos[$datos['codigo_barras']]}.";
            } elseif ($datos['codigo_barras'] !== '') {
                $vistos[$datos['codigo_barras']] = $linea;
            }

            $cambios = [];
            if (! $errores) {
                $clave = self::claveDepartamento($valores['departamento']);
                if (isset($departamentos[$clave])) {
                    $valores['departamento'] = $departamentos[$clave];
                } elseif (isset($departamentosNuevos[$clave])) {
                    $valores['departamento'] = $departamentosNuevos[$clave];
                } else {
                    $departamentosNuevos[$clave] = $valores['departamento'];
                    $avisos[] = "Se creará el proveedor (departamento) \"{$valores['departamento']}\".";
                }
                $cambios = $existente ? $this->cambios($existente, $valores) : [];
            }

            $resultado[] = [
                'linea' => $linea,
                'codigo_barras' => $datos['codigo_barras'],
                'nombre' => $datos['nombre'],
                'accion' => $errores ? 'error' : (! $existente ? 'crear' : ($cambios ? 'actualizar' : 'sin_cambios')),
                'cambios' => $cambios,
                'errores' => $errores,
                'avisos' => $avisos,
                'valores' => $errores ? null : $valores,
            ];
        }

        $conteo = array_count_values(array_column($resultado, 'accion'));

        return [
            'filas' => $resultado,
            'departamentos_nuevos' => array_values($departamentosNuevos),
            'resumen' => [
                'crear' => $conteo['crear'] ?? 0,
                'actualizar' => $conteo['actualizar'] ?? 0,
                'sin_cambios' => $conteo['sin_cambios'] ?? 0,
                'errores' => $conteo['error'] ?? 0,
            ],
            'con_avisos' => count(array_filter($resultado, fn ($f) => $f['avisos'])),
            'deteccion' => ['encabezado' => $config['encabezado'], 'asignacion' => $asignacion] + $deteccion,
        ];
    }

    /** Aplica todo en una sola transacción; con cualquier error no se guarda nada. */
    public function aplicar(string $contenido, int $usuarioId, ?array $config = null): array
    {
        // El análisis (lo más lento) solo lee y va antes de la transacción: mientras ella dura,
        // SQLite no deja guardar ventas. Si entre tanto alguien crea un producto o proveedor con
        // el mismo código o nombre, el índice único hace fallar la transacción y no se guarda nada.
        $analisis = $this->analizar($contenido, $config);
        if ($analisis['resumen']['errores'] > 0) {
            throw ValidationException::withMessages([
                'archivo' => "El archivo tiene {$analisis['resumen']['errores']} filas con errores. Corríjalas y vuelva a intentarlo.",
            ]);
        }

        return DB::transaction(function () use ($analisis, $usuarioId) {

            foreach ($analisis['departamentos_nuevos'] as $nombre) {
                Departamento::create(['nombre' => $nombre, 'activo' => true]);
            }
            $idsDepartamento = Departamento::orderBy('activo')->get(['id', 'nombre'])
                ->mapWithKeys(fn ($d) => [self::claveDepartamento($d->nombre) => $d->id]);

            $aplicar = array_filter($analisis['filas'], fn ($f) => $f['accion'] !== 'sin_cambios');
            // Un departamento eliminado queda inactivo y la caja no lo muestra: si el archivo lo usa, vuelve
            Departamento::whereIn('id', array_unique(array_map(fn ($f) => $idsDepartamento[self::claveDepartamento($f['valores']['departamento'])], $aplicar)))
                ->where('activo', false)
                ->update(['activo' => true]);

            $datosDe = fn (array $valores) => collect($valores)->except(['departamento', 'stock_actual'])->all()
                + ['departamento_id' => $idsDepartamento[self::claveDepartamento($valores['departamento'])]];
            $nuevos = array_values(array_filter($aplicar, fn ($f) => $f['accion'] === 'crear'));
            $actualizar = array_filter($aplicar, fn ($f) => $f['accion'] === 'actualizar');

            // Mientras dura esta transacción la caja no puede guardar ventas: con miles de
            // productos, insertar por lotes es lo que la mantiene en unos pocos segundos.
            $ahora = now();
            foreach (array_chunk($nuevos, 50) as $lote) {
                Producto::insert(array_map(fn ($f) => $datosDe($f['valores'])
                    + ['stock_actual' => $f['valores']['stock_actual'], 'created_at' => $ahora, 'updated_at' => $ahora], $lote));
            }
            // Como al crear un producto a mano: la existencia inicial queda como entrada en el kardex
            $conStock = array_filter($nuevos, fn ($f) => $f['valores']['controlar_stock'] && $f['valores']['stock_actual'] > 0);
            // Todo el catálogo en una consulta: un whereIn con miles de códigos pasa el límite de SQLite
            $ids = $conStock ? Producto::pluck('id', 'codigo_barras') : collect();
            foreach (array_chunk($conStock, 50) as $lote) {
                MovimientoInventario::insert(array_map(fn ($f) => [
                    'producto_id' => $ids[$f['valores']['codigo_barras']], 'usuario_id' => $usuarioId, 'tipo' => 'entrada',
                    'cantidad' => $f['valores']['stock_actual'], 'stock_anterior' => 0, 'stock_nuevo' => $f['valores']['stock_actual'],
                    'motivo' => 'Inventario inicial por importación CSV', 'created_at' => $ahora,
                ], $lote));
            }

            // Nunca se tocan existencias de productos existentes (evita deshacer ventas concurrentes).
            // Consultas directas y solo los campos que cambian: con miles de filas, cargar cada producto
            // con Eloquent alargaba la transacción (y la espera de la caja) varias veces.
            $idsExistentes = $actualizar ? Producto::pluck('id', 'codigo_barras') : collect();
            foreach ($actualizar as $fila) {
                $codigo = $fila['valores']['codigo_barras'];
                if (! isset($idsExistentes[$codigo])) {
                    throw ValidationException::withMessages([
                        'archivo' => "El producto con código {$codigo} se modificó o eliminó mientras se revisaba el archivo. Vuelva a elegir el archivo.",
                    ]);
                }
                $campos = array_map(fn ($c) => $c === 'departamento' ? 'departamento_id' : $c, array_keys($fila['cambios']));
                DB::table('productos')->where('id', $idsExistentes[$codigo])
                    ->update(array_intersect_key($datosDe($fila['valores']), array_flip($campos)) + ['updated_at' => $ahora]);
            }

            return $analisis['resumen'] + [
                'omitidos' => $analisis['resumen']['sin_cambios'],
                'departamentos_nuevos' => count($analisis['departamentos_nuevos']),
            ];
        });
    }

    /** @return array{0: array, 1: string[], 2: string[]} valores normalizados, errores y avisos */
    private function validarFila(array $datos, array $asignacion, ?Producto $existente): array
    {
        $errores = [];
        $avisos = [];
        $actual = $existente ? [
            'departamento' => $existente->departamento?->nombre ?? self::POR_DEFECTO['departamento'],
            'precio_compra' => (float) $existente->precio_compra,
            'controlar_stock' => (bool) $existente->controlar_stock,
            'stock_actual' => (int) $existente->stock_actual,
            'stock_minimo' => (int) $existente->stock_minimo,
            'mostrar_boton_rapido' => (bool) $existente->mostrar_boton_rapido,
            'activo' => (bool) $existente->activo,
        ] : self::POR_DEFECTO + [
            // Si el archivo trae existencias, se controlan; si no, se vende sin límite
            'controlar_stock' => $asignacion['stock_actual'] !== null,
        ];

        $valores = [
            'codigo_barras' => $datos['codigo_barras'],
            'nombre' => $datos['nombre'],
            'departamento' => $datos['departamento'] !== '' ? $datos['departamento'] : $actual['departamento'],
        ];
        foreach (['codigo_barras' => 50, 'nombre' => 150, 'departamento' => 100] as $campo => $maximo) {
            if ($datos[$campo] === '' && $campo !== 'departamento') {
                $errores[] = "Falta {$campo}.";
            } elseif (mb_strlen($datos[$campo]) > $maximo) {
                $errores[] = "{$campo} tiene más de {$maximo} caracteres.";
            }
        }
        if ($datos['departamento'] === '' && $asignacion['departamento'] !== null && ! $existente) {
            $avisos[] = 'Sin proveedor (departamento): va a "'.self::POR_DEFECTO['departamento'].'".';
        }

        foreach (['precio_compra', 'precio_venta'] as $campo) {
            if ($datos[$campo] === '' && $campo === 'precio_compra') {
                $valores[$campo] = $actual[$campo];

                continue;
            }
            $numero = CsvService::leerNumero($datos[$campo]);
            if ($numero === null || $numero < 0) {
                $errores[] = $datos[$campo] === '' ? "Falta {$campo}." : "{$campo} debe ser un número de 0 o más (\"{$datos[$campo]}\").";
            }
            $valores[$campo] = $numero;
        }

        foreach (['stock_actual', 'stock_minimo'] as $campo) {
            if ($datos[$campo] === '') {
                $valores[$campo] = $actual[$campo];

                continue;
            }
            $numero = CsvService::leerNumero($datos[$campo]);
            $entero = $numero !== null && $numero >= 0 && floor($numero) === $numero;
            // Las existencias de un producto que ya existe no se toman del archivo: un CSV
            // exportado horas antes desharía las ventas del día. Se ajustan con Entradas o Ajustes.
            if ($campo === 'stock_actual' && $existente) {
                $valores[$campo] = $actual[$campo];
                if (! $entero || (int) $numero !== $actual[$campo]) {
                    $avisos[] = "Las existencias del archivo ({$datos[$campo]}) no se aplican porque el producto ya existe (tiene {$actual[$campo]}); se ajustan con Entradas o Ajustes.";
                }

                continue;
            }
            if (! $entero) {
                $errores[] = "{$campo} debe ser un número entero de 0 o más (\"{$datos[$campo]}\").";
            }
            $valores[$campo] = (int) $numero;
        }

        foreach (self::BOOLEANOS as $campo) {
            $booleano = $datos[$campo] === '' ? $actual[$campo] : CsvService::leerBooleano($datos[$campo]);
            if ($booleano === null) {
                $errores[] = "{$campo} debe ser si o no (\"{$datos[$campo]}\").";
            }
            $valores[$campo] = (bool) $booleano;
        }

        return [$valores, $errores, $avisos];
    }

    private function cambios(Producto $existente, array $valores): array
    {
        $actual = [
            'nombre' => $existente->nombre,
            'departamento' => $existente->departamento?->nombre ?? '',
            'precio_compra' => (float) $existente->precio_compra,
            'precio_venta' => (float) $existente->precio_venta,
            'controlar_stock' => (bool) $existente->controlar_stock,
            'stock_actual' => (int) $existente->stock_actual,
            'stock_minimo' => (int) $existente->stock_minimo,
            'mostrar_boton_rapido' => (bool) $existente->mostrar_boton_rapido,
            'activo' => (bool) $existente->activo,
        ];
        $cambios = [];
        foreach ($actual as $campo => $antes) {
            $despues = $valores[$campo];
            $distinto = $campo === 'departamento'
                ? self::claveDepartamento($antes) !== self::claveDepartamento($despues)
                : $antes !== $despues;
            if ($distinto) {
                $cambios[$campo] = ['antes' => $antes, 'despues' => $despues];
            }
        }

        return $cambios;
    }
}
