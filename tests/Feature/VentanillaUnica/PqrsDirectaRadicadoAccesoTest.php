<?php

namespace Tests\Feature\VentanillaUnica;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * M01-18: POST /api/ventanilla/pqrs recibe el id del radicado en el cuerpo, así que la ruta no
 * puede llevar `acceso_radicado` como sí lo llevan todas las de /pqrs/{id}. Sin el ABAC en el
 * FormRequest, cualquiera con "Crear" abría una PQRS sobre un radicado ajeno: la respuesta 201
 * devuelve los datos del afectado y el asunto, y el cupo de PQRS del radicado es único, de modo
 * que la dependencia dueña quedaba sin poder radicar la suya.
 */
class PqrsDirectaRadicadoAccesoTest extends TestCase
{
    use DatabaseTransactions;

    private const LISTA_TIPOS_PQRS = 7;

    private User $dueno;

    private User $otro;

    private int $radicadoId;

    private int $tipoPeticionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::factory()->create(['estado' => 1]);
        $this->otro = User::factory()->create(['estado' => 1]);
        foreach ([$this->dueno, $this->otro] as $user) {
            $user->givePermissionTo(Permission::findOrCreate('Radicar -> PQRSF -> Crear', 'web'));
        }

        Schema::disableForeignKeyConstraints();

        $terceroId = DB::table('gestion_terceros')->insertGetId([
            'tipo' => 'Natural',
            'num_docu_nit' => '1098'.random_int(100000, 999999),
            'nom_razo_soci' => 'Peticionario M01-18',
            'direccion' => 'Calle 1 # 2-3',
            'telefono' => '6076000000',
            'email' => 'peticionario.m0118@example.com',
        ]);

        $this->tipoPeticionId = DB::table('config_listas_detalles')->insertGetId([
            'lista_id' => self::LISTA_TIPOS_PQRS,
            'codigo' => 'PET',
            'nombre' => 'Petición',
            'estado' => 1,
        ]);

        // El radicado nace a nombre de $dueno: es lo único que lo separa de $otro ante el ABAC.
        $this->radicadoId = DB::table('ventanilla_radica_reci')->insertGetId([
            'num_radicado' => 'M0118-'.uniqid(),
            'medio_recep_id' => 1,
            'tercero_id' => $terceroId,
            'asunto' => 'Asunto reservado del radicado ajeno',
            'usuario_crea' => $this->dueno->id,
        ]);

        Schema::enableForeignKeyConstraints();
    }

    /** @param  array<string, mixed>  $extra */
    private function payload(array $extra = []): array
    {
        return array_merge([
            'ventanilla_radica_reci_id' => $this->radicadoId,
            'tipo_pqrs_id' => $this->tipoPeticionId,
            'prioridad' => 'Normal',
            'detalle_solicitud' => 'Solicitud de información pública',
        ], $extra);
    }

    public function test_usuario_sin_acceso_al_radicado_no_le_abre_pqrs(): void
    {
        $this->actingAs($this->otro)
            ->postJson('/api/ventanilla/pqrs', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.ventanilla_radica_reci_id.0', 'El radicado seleccionado no existe.');

        $this->assertDatabaseMissing('ventanilla_pqrs', ['ventanilla_radica_reci_id' => $this->radicadoId]);
    }

    public function test_quien_ve_el_radicado_si_le_abre_pqrs(): void
    {
        // Contraparte obligatoria: sin ella la regla pasaría igual de "verde" bloqueando a todos.
        $this->actingAs($this->dueno)
            ->postJson('/api/ventanilla/pqrs', $this->payload())
            ->assertCreated();

        $this->assertDatabaseHas('ventanilla_pqrs', ['ventanilla_radica_reci_id' => $this->radicadoId]);
    }

    public function test_el_permiso_ver_todos_devuelve_el_alcance(): void
    {
        $this->otro->givePermissionTo(Permission::findOrCreate('Radicar -> Cores. Recibida -> Ver Todos', 'web'));

        $this->actingAs($this->otro)
            ->postJson('/api/ventanilla/pqrs', $this->payload())
            ->assertCreated();
    }

    public function test_a_quien_no_ve_el_radicado_no_se_le_revela_que_ya_tiene_pqrs(): void
    {
        $this->actingAs($this->dueno)->postJson('/api/ventanilla/pqrs', $this->payload())->assertCreated();

        // El ABAC corre antes que `unique`: "ya tiene un PQRS asociado" le confirmaría a un ajeno
        // que el radicado existe y en qué estado está, que es justo lo que el 422 debe ocultar.
        $this->actingAs($this->otro)
            ->postJson('/api/ventanilla/pqrs', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.ventanilla_radica_reci_id.0', 'El radicado seleccionado no existe.');
    }

    public function test_un_radicado_inexistente_responde_lo_mismo_que_uno_invisible(): void
    {
        $inexistente = ((int) DB::table('ventanilla_radica_reci')->max('id')) + 1000;

        $this->actingAs($this->otro)
            ->postJson('/api/ventanilla/pqrs', $this->payload(['ventanilla_radica_reci_id' => $inexistente]))
            ->assertStatus(422)
            ->assertJsonPath('errors.ventanilla_radica_reci_id.0', 'El radicado seleccionado no existe.');
    }
}
