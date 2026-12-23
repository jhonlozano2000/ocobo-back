<?php

namespace Tests\Feature\VentanillaUnica;

use App\Models\User;
use App\Models\VentanillaUnica\Recibidos\RadicadoRespuesta;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * M01-09: DELETE /radica-recibida/respuestas/{id} tipaba el id como Request y
 * respondía 500 siempre.
 */
class RadicadoRespuestaEliminarTest extends TestCase
{
    use DatabaseTransactions;

    private function usuario(bool $veTodos = false): User
    {
        $permiso = 'Radicar -> Cores. Recibida -> Eliminar';
        Permission::findOrCreate($permiso, 'web');
        $user = User::factory()->create(['estado' => 1]);
        $user->givePermissionTo($permiso);

        if ($veTodos) {
            $user->givePermissionTo(Permission::findOrCreate('Radicar -> Cores. Recibida -> Ver Todos', 'web'));
        }

        return $user;
    }

    private function respuesta(User $autor): RadicadoRespuesta
    {
        // El radicado tiene que existir y ser visible para el autor: desde M01-10 el borrado
        // también valida el ABAC del radicado, no solo la autoría de la respuesta.
        Schema::disableForeignKeyConstraints();
        $radicadoId = DB::table('ventanilla_radica_reci')->insertGetId([
            'num_radicado' => 'M0109-'.uniqid(), 'medio_recep_id' => 1, 'usuario_crea' => $autor->id,
        ]);
        Schema::enableForeignKeyConstraints();

        return RadicadoRespuesta::create([
            'radicado_id' => $radicadoId,
            'titulo' => 'Borrador M01-09',
            'user_crea_id' => $autor->id,
        ]);
    }

    public function test_el_autor_elimina_su_respuesta(): void
    {
        $autor = $this->usuario();
        $respuesta = $this->respuesta($autor);

        $this->actingAs($autor)->deleteJson('/api/ventanilla/radica-recibida/respuestas/'.$respuesta->id)->assertOk();

        $this->assertDatabaseMissing('ventanilla_radica_reci_respuestas', ['id' => $respuesta->id]);
    }

    public function test_otro_usuario_no_puede_eliminarla(): void
    {
        $respuesta = $this->respuesta($this->usuario());

        // Con "Ver Todos" el ABAC del radicado lo deja pasar, así que lo que bloquea aquí es la
        // autoría: es el caso que M01-09 vigila. Sin ese permiso la respuesta sería 404 (M01-10).
        $this->actingAs($this->usuario(veTodos: true))->deleteJson('/api/ventanilla/radica-recibida/respuestas/'.$respuesta->id)->assertForbidden();

        $this->assertNotNull($respuesta->fresh());
    }
}
