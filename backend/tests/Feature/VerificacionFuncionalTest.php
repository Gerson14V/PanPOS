<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
