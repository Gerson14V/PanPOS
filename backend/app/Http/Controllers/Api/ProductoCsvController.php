<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ProductosCsvService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Exportar e importar productos: cada acción se lanza como proceso aparte (202) y se consulta su estado. */
class ProductoCsvController extends Controller
{
    public function __construct(private ProductosCsvService $productosCsv) {}

    public function tarea(): JsonResponse
    {
        return response()->json(['tarea' => $this->productosCsv->tarea()]);
    }

    public function exportar(): JsonResponse
    {
        $this->productosCsv->iniciar('exportar');

        return response()->json(['tarea' => $this->productosCsv->tarea()], 202);
    }

    /** Entrega el último catálogo exportado (leer un archivo ya hecho es rápido). */
    public function descargar(): BinaryFileResponse
    {
        $tarea = $this->productosCsv->tarea();
        if (! ($tarea && $tarea['accion'] === 'exportar' && $tarea['estado'] === 'listo' && File::exists($this->productosCsv->rutaExportacion()))) {
            throw ValidationException::withMessages(['archivo' => 'Primero exporte el catálogo.']);
        }

        return response()->download($this->productosCsv->rutaExportacion(), $tarea['resultado']['archivo'], [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function subir(Request $request): JsonResponse
    {
        $request->validate(
            ['archivo' => 'required|file|max:5120|mimes:csv,txt'],
            ['archivo.mimes' => 'El archivo debe ser un CSV (.csv).', 'archivo.max' => 'El archivo no puede pesar más de 5 MB.']
        );

        // Guardar el archivo es rápido; leerlo y validarlo lo hace el proceso aparte
        $this->productosCsv->subir($request->file('archivo')->getRealPath());

        return response()->json(['tarea' => $this->productosCsv->tarea()], 202);
    }

    /** Paso "Asignar columnas": qué columna del archivo es cada campo; se vuelve a analizar aparte. */
    public function analizar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'encabezado' => 'required|boolean',
            'asignacion' => 'required|array',
            'asignacion.*' => 'nullable|integer|min:0',
        ]);
        $this->productosCsv->reanalizar($datos);

        return response()->json(['tarea' => $this->productosCsv->tarea()], 202);
    }

    public function aplicar(Request $request): JsonResponse
    {
        $this->productosCsv->iniciar('aplicar', $request->user()->id);

        return response()->json(['tarea' => $this->productosCsv->tarea()], 202);
    }
}
