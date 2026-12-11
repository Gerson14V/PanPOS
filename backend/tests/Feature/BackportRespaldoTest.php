<?php

namespace Tests\Feature;

use App\Models\ConfiguracionSistema;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Respaldos: errores corregidos en CajaPOS que también tenía PanPOS. VACUUM INTO no corre dentro de una transacción. */
class BackportRespaldoTest extends TestCase
{
    use DatabaseMigrations;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = storage_path('framework/testing/respaldos_'.uniqid());
        File::ensureDirectoryExists($this->carpeta);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    private function configurar(string $local, string $usb = ''): void
    {
        ConfiguracionSistema::updateOrCreate(['clave' => 'ruta_respaldo_local'], ['valor' => $local]);
        ConfiguracionSistema::updateOrCreate(['clave' => 'ruta_respaldo_usb'], ['valor' => $usb]);
    }

    // CajaPOS e48da8c
    public function test_crea_la_subcarpeta_configurada_en_la_usb_conectada(): void
    {
        $usb = $this->carpeta.'/usb';
        File::ensureDirectoryExists($usb); // la llave está conectada, pero la subcarpeta aún no existe
        $this->configurar($this->carpeta.'/local', $usb.'/Respaldos_PanPOS');

        $respaldo = app(BackupService::class)->generarRespaldo('manual');

        $this->assertTrue($respaldo['copiado_usb']);
        $this->assertFileExists($usb.'/Respaldos_PanPOS/'.$respaldo['archivo']);
        $this->assertSame([], glob($usb.'/Respaldos_PanPOS/*.tmp'), 'La copia se hace a un temporal y se renombra');
    }

    // CajaPOS e48da8c: sin la llave conectada no se crean carpetas falsas
    public function test_sin_usb_conectada_no_crea_carpetas(): void
    {
        $this->configurar($this->carpeta.'/local', $this->carpeta.'/no_conectada/Respaldos_PanPOS');

        $respaldo = app(BackupService::class)->generarRespaldo('manual');

        $this->assertFalse($respaldo['copiado_usb']);
        $this->assertDirectoryDoesNotExist($this->carpeta.'/no_conectada');
        $this->assertFileExists($respaldo['ruta_local']);
    }

    // CajaPOS e1c0f2a
    public function test_dos_respaldos_en_el_mismo_segundo_no_se_pierden(): void
    {
        Carbon::setTestNow('2026-12-10 18:00:00');
        $this->configurar($this->carpeta.'/local');

        $primero = app(BackupService::class)->generarRespaldo('cierre_turno');
        $segundo = app(BackupService::class)->generarRespaldo('cierre_turno');

        $this->assertNotSame($primero['archivo'], $segundo['archivo']);
        $this->assertFileExists($primero['ruta_local']);
        $this->assertFileExists($segundo['ruta_local']);
    }

    // CajaPOS 758338f
    public function test_rota_los_respaldos_aunque_la_ruta_tenga_corchetes(): void
    {
        $local = $this->carpeta.'/Respaldos [caja 1]';
        File::ensureDirectoryExists($local);
        for ($i = 1; $i <= 60; $i++) {
            touch($local."/panpos_diario_viejo_{$i}.sqlite", time() - 1000 + $i);
        }
        $this->configurar($local);

        app(BackupService::class)->generarRespaldo('manual');

        $this->assertCount(60, File::files($local), 'Se conservan los 60 más recientes');
        $this->assertFileDoesNotExist($local.'/panpos_diario_viejo_1.sqlite');
    }
}
