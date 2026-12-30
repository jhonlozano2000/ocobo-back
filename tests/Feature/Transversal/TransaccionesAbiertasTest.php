<?php

namespace Tests\Feature\Transversal;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * e335ba6 / b0a3923 / faefc01: entre beginTransaction() y commit() había rutas que salían sin
 * cerrar la transacción —las salidas tempranas con return y los catch que relanzaban antes de
 * llegar al rollBack—. Bajo PHP-FPM MySQL revierte al cerrar la conexión, pero con una conexión
 * persistente (Octane) la petición siguiente hereda la transacción abierta.
 *
 * DB::transactionLevel() es la única evidencia directa: con DatabaseTransactions la envolvente
 * del test es el nivel 1 y la del controlador el 2, así que comparar el nivel antes y después de
 * la petición detecta los dos defectos a la vez: si el controlador se va sin revertir el nivel
 * queda en 2, y si revierte de más (rollBack sin transacción propia) cae a 0.
 */
class TransaccionesAbiertasTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // La BD de pruebas puede no tener aplicado el renombre de la tabla; TEMPORARY la suple
        if (! Schema::hasTable('ventanilla_radica_internos_responsa')) {
            DB::statement('CREATE TEMPORARY TABLE ventanilla_radica_internos_responsa LIKE ventanilla_radica_interno_responsa');
        }

        $this->user = User::factory()->create(['estado' => 1]);
        $this->user->givePermissionTo(Permission::findOrCreate('Radicar -> Cores. Interna -> Editar', 'web'));
        $this->user->givePermissionTo(Permission::findOrCreate('Control de acceso - Usuarios -> Editar', 'web'));
    }

    /** Inserta sin FKs (la BD de pruebas no tiene catálogos) y devuelve el id. */
    private function insertar(string $tabla, array $fila): int
    {
        Schema::disableForeignKeyConstraints();
        $id = DB::table($tabla)->insertGetId($fila);
        Schema::enableForeignKeyConstraints();

        return $id;
    }

    /** Radicado interno creado por el usuario: visible por ABAC (ABAC_USER_COLUMN = usuario_crea). */
    private function radicadoPropio(): int
    {
        return $this->insertar('ventanilla_radica_internos', [
            'num_radicado' => 'TRX-'.uniqid(),
            'clasifica_documen_id' => 1,
            'usuario_crea' => $this->user->id,
        ]);
    }

    /**
     * b0a3923: en los controladores de Internos validate() corre dentro de la transacción, así
     * que un 422 pasa por el catch y debe revertir antes de relanzar.
     */
    public function test_un_422_de_validacion_no_deja_la_transaccion_abierta(): void
    {
        $responsable = $this->insertar('ventanilla_radica_internos_responsa', [
            'radica_interno_id' => $this->radicadoPropio(),
            'users_cargos_id' => 1,
            'custodio' => 0,
        ]);

        $nivel = DB::transactionLevel();

        // users_cargos_id inexistente falla el exists; no se envía radica_interno_id porque
        // acceso_asignacion lo validaría antes de llegar al controlador.
        $this->actingAs($this->user)
            ->putJson("/api/ventanilla/responsables-internos/{$responsable}", ['users_cargos_id' => 999999999])
            ->assertStatus(422);

        $this->assertSame($nivel, DB::transactionLevel());
    }

    /**
     * b0a3923: assignToRadicado atrapa la ValidationException en su propio catch y responde 422
     * sin relanzar; ese camino también tiene que revertir.
     */
    public function test_asignar_responsables_sin_cuerpo_valido_no_deja_la_transaccion_abierta(): void
    {
        $radicado = $this->radicadoPropio();

        $nivel = DB::transactionLevel();

        $this->actingAs($this->user)
            ->postJson("/api/ventanilla/radica-interno/{$radicado}/responsables", ['responsables' => []])
            ->assertStatus(422);

        $this->assertSame($nivel, DB::transactionLevel());
    }

    /**
     * faefc01: las salidas tempranas de reglas de negocio retornaban entre beginTransaction() y
     * commit() sin revertir. El 409 por asignación duplicada es una de las 56 cerradas.
     */
    public function test_una_salida_temprana_de_regla_de_negocio_no_deja_la_transaccion_abierta(): void
    {
        $ventanillaId = $this->insertar('config_ventanillas', [
            'sede_id' => 1,
            'nombre' => 'Ventanilla transacciones',
            'codigo' => 'TRX-'.substr(uniqid(), -8),
            'estado' => 1,
        ]);
        $this->insertar('users_ventanillas', [
            'user_id' => $this->user->id,
            'ventanilla_id' => $ventanillaId,
        ]);

        $nivel = DB::transactionLevel();

        $this->actingAs($this->user)
            ->postJson('/api/control-acceso/users-ventanillas', [
                'user_id' => $this->user->id,
                'ventanilla_id' => $ventanillaId,
            ])
            ->assertStatus(409);

        $this->assertSame($nivel, DB::transactionLevel());
        $this->assertSame(1, DB::table('users_ventanillas')
            ->where('user_id', $this->user->id)->where('ventanilla_id', $ventanillaId)->count());
    }
}
