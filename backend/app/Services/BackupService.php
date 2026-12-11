<?php

namespace App\Services;

use App\Models\ConfiguracionSistema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class BackupService
{
    private const MAX_RESPALDOS_LOCALES = 60;

    public function generarRespaldo(string $prefijo = 'cierre'): array
    {
        $config = ConfiguracionSistema::pluck('valor', 'clave');
        $timestamp = now()->format('Y-m-d_H-i-s');

        $rutaLocalDir = trim($config['ruta_respaldo_local'] ?? '');
        if ($rutaLocalDir === '' || (PHP_OS_FAMILY === 'Windows' && str_starts_with($rutaLocalDir, '/'))) {
            $rutaLocalDir = storage_path('app/backups');
        }
        if (! File::exists($rutaLocalDir)) {
            File::makeDirectory($rutaLocalDir, 0755, true);
        }

        // VACUUM INTO falla si el archivo ya existe: dos respaldos en el mismo segundo llevan -2, -3...
        $nombreArchivo = "panpos_{$prefijo}_{$timestamp}.sqlite";
        for ($n = 2; File::exists(rtrim($rutaLocalDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$nombreArchivo); $n++) {
            $nombreArchivo = "panpos_{$prefijo}_{$timestamp}-{$n}.sqlite";
        }
        $rutaArchivoLocal = rtrim($rutaLocalDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$nombreArchivo;

        // VACUUM INTO crea una copia íntegra y compactada de SQLite incluso en modo WAL activo
        $rutaEscapada = str_replace("'", "''", $rutaArchivoLocal);
        DB::statement("VACUUM INTO '{$rutaEscapada}';");

        $this->rotarRespaldosAntiguos($rutaLocalDir);

        $copiadoUsb = false;
        $rutaUsbDir = trim($config['ruta_respaldo_usb'] ?? '');

        if ($rutaUsbDir !== '') {
            $temporalUsb = null;
            try {
                // Llave conectada pero sin la subcarpeta configurada (p. ej. E:\Respaldos_PanPOS): se crea
                if (! File::isDirectory($rutaUsbDir) && $this->unidadUsbDisponible($rutaUsbDir)) {
                    File::makeDirectory($rutaUsbDir, 0755, true);
                }
                if (File::isDirectory($rutaUsbDir) && File::isWritable($rutaUsbDir)) {
                    $rutaArchivoUsb = rtrim($rutaUsbDir, '/\\').DIRECTORY_SEPARATOR.$nombreArchivo;
                    // Temporal y luego renombrar: si se saca la llave a mitad de la copia no queda un respaldo cortado
                    $temporalUsb = $rutaArchivoUsb.'.tmp';
                    File::copy($rutaArchivoLocal, $temporalUsb);
                    File::move($temporalUsb, $rutaArchivoUsb);
                    $copiadoUsb = true;
                } else {
                    Log::warning("USB de respaldos no disponible o sin permiso de escritura ({$rutaUsbDir}).");
                }
            } catch (\Throwable $e) {
                if ($temporalUsb !== null && File::exists($temporalUsb)) {
                    @unlink($temporalUsb);
                }
                Log::warning("No se pudo copiar respaldo a USB ({$rutaUsbDir}): ".$e->getMessage());
                $copiadoUsb = false;
            }
        }

        return [
            'archivo' => $nombreArchivo,
            'ruta_local' => $rutaArchivoLocal,
            'copiado_usb' => $copiadoUsb,
            'fecha' => now()->toDateTimeString(),
        ];
    }

    /**
     * Respaldo automático una vez al día (se llama al iniciar sesión).
     * Protege los datos aunque un turno quede abierto varios días sin cerrarse.
     * Devuelve null si ya existía el respaldo de hoy o si falló (nunca bloquea el ingreso).
     */
    public function respaldoDiarioSiFalta(): ?array
    {
        $hoy = now()->toDateString();
        if (ConfiguracionSistema::where('clave', 'ultimo_respaldo_diario')->value('valor') === $hoy) {
            return null;
        }

        try {
            $respaldo = $this->generarRespaldo('diario');
            ConfiguracionSistema::updateOrCreate(
                ['clave' => 'ultimo_respaldo_diario'],
                ['valor' => $hoy, 'descripcion' => 'Fecha del último respaldo automático diario']
            );

            return $respaldo;
        } catch (\Throwable $e) {
            Log::warning('No se pudo generar el respaldo diario automático: '.$e->getMessage());

            return null;
        }
    }

    /**
     * La unidad (E:\) o carpeta padre de la USB existe y se puede escribir: así se crea la
     * subcarpeta configurada sin inventar carpetas cuando la llave no está conectada.
     */
    private function unidadUsbDisponible(string $rutaUsbDir): bool
    {
        if (preg_match('/^[A-Za-z]:[\\\\\/]/', $rutaUsbDir)) {
            $raizUnidad = substr($rutaUsbDir, 0, 2).DIRECTORY_SEPARATOR;

            return File::isDirectory($raizUnidad) && File::isWritable($raizUnidad);
        }

        $padre = dirname(rtrim($rutaUsbDir, '/\\'));

        return $padre !== '' && $padre !== $rutaUsbDir && File::isDirectory($padre) && File::isWritable($padre);
    }

    private function rotarRespaldosAntiguos(string $directorio): void
    {
        try {
            // Sin glob(): tomaría los [ ] de la ruta como patrón y no encontraría nada
            $archivos = array_values(array_map(fn ($f) => $f->getPathname(), array_filter(
                File::files($directorio),
                fn ($f) => preg_match('/^panpos_.*\.sqlite$/', $f->getFilename())
            )));
            if (! $archivos || count($archivos) <= self::MAX_RESPALDOS_LOCALES) {
                return;
            }

            usort($archivos, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $aEliminar = array_slice($archivos, self::MAX_RESPALDOS_LOCALES);

            foreach ($aEliminar as $viejo) {
                @unlink($viejo);
            }
        } catch (\Throwable $e) {
            Log::warning('Error al rotar respaldos antiguos: '.$e->getMessage());
        }
    }
}
