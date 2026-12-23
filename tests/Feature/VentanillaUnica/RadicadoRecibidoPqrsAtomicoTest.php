<?php

namespace Tests\Feature\VentanillaUnica;

use App\Events\VentanillaUnica\RadicadoRecibidoCreado;
use App\Helpers\CalendarioHelper;
use App\Models\User;
use App\Services\VentanillaUnica\PqrsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Hito de Ventanilla Única: recepción de un Radicado Recibido y apertura automática del
 * expediente PQRSD en la misma transacción.
 *
 * Invariantes verificadas:
 *  - Atomicidad: radicado y PQRS nacen juntos o no nacen (DB::beginTransaction del store()
 *    más el savepoint de PqrsService::crearDesdeRadicado).
 *  - Numeración densa (AGN): un rollback devuelve el consecutivo reservado, de modo que el
 *    siguiente radicado exitoso toma el mismo número y la serie no presenta saltos.
 *  - Términos legales: el plazo de respuesta sale del tipo de PQRS y la tutela lo comprime a 2 días.
 */
class RadicadoRecibidoPqrsAtomicoTest extends TestCase
{
    use DatabaseTransactions;

    private const PERM = 'Radicar -> Cores. Recibida -> ';

    private const LISTA_TIPOS_RECEPCION = 3;

    private const LISTA_TIPOS_PQRS = 7;

    private User $user;

    private int $terceroId;

    private int $trdId;

    private int $medioRecepId;

    /** Tipo de PQRS con código PET: término legal de 15 días hábiles. */
    private int $tipoPeticionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['estado' => 1]);

        // El scope de la vista de PQRS consulta este permiso; existe en producción.
        Permission::findOrCreate('Radicar -> PQRSF -> Listar', 'web');
        foreach (['Crear', 'Listar', 'Mostrar'] as $accion) {
            $this->user->givePermissionTo(Permission::findOrCreate(self::PERM.$accion, 'web'));
        }

        Schema::disableForeignKeyConstraints();

        $this->terceroId = DB::table('gestion_terceros')->insertGetId([
            'tipo' => 'Natural',
            'num_docu_nit' => '1098'.random_int(100000, 999999),
            'nom_razo_soci' => 'Ciudadano de Prueba PQRSD',
            'direccion' => 'Calle 1 # 2-3',
            'telefono' => '6076000000',
            'email' => 'ciudadano.pqrsd@example.com',
            'notifica_email' => 1,
        ]);

        $this->trdId = DB::table('clasificacion_documental_trd')->insertGetId([
            'tipo' => 'TipoDocumento',
            'cod' => 'TD-PQ',
            'user_register' => $this->user->id,
            'estado' => 1,
        ]);

        $this->medioRecepId = DB::table('config_listas_detalles')->insertGetId([
            'lista_id' => self::LISTA_TIPOS_RECEPCION,
            'codigo' => 'VENT',
            'nombre' => 'Ventanilla física',
            'estado' => 1,
        ]);

        $this->tipoPeticionId = DB::table('config_listas_detalles')->insertGetId([
            'lista_id' => self::LISTA_TIPOS_PQRS,
            'codigo' => 'PET',
            'nombre' => 'Petición',
            'estado' => 1,
        ]);

        Schema::enableForeignKeyConstraints();
    }

    /** @param  array<string, mixed>  $extra */
    private function payload(array $extra = []): array
    {
        return array_merge([
            'clasifica_documen_id' => $this->trdId,
            'tercero_id' => $this->terceroId,
            'medio_recep_id' => $this->medioRecepId,
            'asunto' => 'Solicitud de información pública Ley 1712',
            'num_folios' => 5,
            'num_anexos' => 2,
            'descrip_anexos' => 'Copia de cédula y poder',
        ], $extra);
    }

    /** @param  array<string, mixed>  $extra */
    private function payloadConPqrs(array $extra = []): array
    {
        return $this->payload(array_merge([
            'crear_pqrs' => true,
            'tipo_pqrs_id' => $this->tipoPeticionId,
            'prioridad' => 'Normal',
            'fallo_judicial' => 'No',
            'observaciones_pqrs' => 'Radicado en ventanilla física',
            'es_anonimo' => false,
        ], $extra));
    }

    /** Consecutivo oficial vigente para recibidos del periodo actual. */
    private function consecutivoActual(): ?int
    {
        return DB::table('ventanilla_radicado_consecutivos')
            ->where('tipo', 'recibido')
            ->where('periodo', (int) now()->format('Y'))
            ->value('consecutivo');
    }

    public function test_radicado_recibido_abre_el_expediente_pqrsd_en_la_misma_transaccion(): void
    {
        $respuesta = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertCreated();

        $radicadoId = $respuesta->json('data.radicado.id');
        $this->assertNotNull($radicadoId, 'El store() debe devolver el radicado creado.');
        $this->assertNotNull($respuesta->json('data.pqrs.id'), 'El PQRS asociado debe venir en la respuesta.');

        $radicado = DB::table('ventanilla_radica_reci')->find($radicadoId);
        $this->assertNotEmpty($radicado->num_radicado, 'El consecutivo oficial no puede quedar vacío.');
        $this->assertNotEmpty($radicado->cod_verifica, 'El código de verificación respalda la integridad del radicado.');
        $this->assertSame($this->user->id, (int) $radicado->usuario_crea, 'La autoría se toma del usuario autenticado, no del cliente.');

        $pqrs = DB::table('ventanilla_pqrs')->where('ventanilla_radica_reci_id', $radicadoId)->first();
        $this->assertNotNull($pqrs, 'El radicado debe quedar vinculado a su expediente PQRSD.');
        $this->assertSame('Pendiente', $pqrs->estado_tramite);
        $this->assertSame($this->terceroId, (int) $pqrs->gestion_tercero_id);
        $this->assertSame($radicado->asunto, $pqrs->detalle_solicitud, 'El detalle de la solicitud hereda el asunto del radicado.');
        $this->assertFalse((bool) $pqrs->tiene_prorroga);
        $this->assertSame(
            $pqrs->fecha_vencimiento,
            $pqrs->fecha_vencimiento_original,
            'Al nacer, el vencimiento original y el vigente coinciden; la prórroga los separa después.'
        );

        $esperado = CalendarioHelper::calcularVencimiento(now(), 15)->toDateString();
        $this->assertSame($esperado, substr((string) $pqrs->fecha_vencimiento, 0, 10), 'Una petición vence a los 15 días hábiles.');
    }

    public function test_prioridad_tutela_comprime_el_termino_a_dos_dias(): void
    {
        $respuesta = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs(['prioridad' => 'Tutela']))
            ->assertCreated();

        $pqrs = DB::table('ventanilla_pqrs')
            ->where('ventanilla_radica_reci_id', $respuesta->json('data.radicado.id'))
            ->first();

        $this->assertSame('Tutela', $pqrs->prioridad);
        $this->assertSame(
            CalendarioHelper::calcularVencimiento(now(), 2)->toDateString(),
            substr((string) $pqrs->fecha_vencimiento, 0, 10),
            'La tutela prima sobre el término del tipo de PQRS.'
        );
    }

    public function test_radicado_sin_pqrs_no_crea_expediente(): void
    {
        $respuesta = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payload())
            ->assertCreated();

        $this->assertNull($respuesta->json('data.pqrs'));
        $this->assertDatabaseMissing('ventanilla_pqrs', [
            'ventanilla_radica_reci_id' => $respuesta->json('data.radicado.id'),
        ]);
    }

    public function test_fallo_al_abrir_el_pqrsd_revierte_el_radicado_y_el_consecutivo(): void
    {
        $consecutivoPrevio = $this->consecutivoActual();

        $this->mock(PqrsService::class, function ($mock) {
            $mock->shouldReceive('crearDesdeRadicado')
                ->once()
                ->andThrow(new \RuntimeException('Fallo simulado al abrir el expediente PQRSD'));
        });

        $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertStatus(500);

        $this->assertDatabaseMissing('ventanilla_radica_reci', [
            'asunto' => 'Solicitud de información pública Ley 1712',
            'usuario_crea' => $this->user->id,
        ]);
        $this->assertDatabaseMissing('ventanilla_pqrs', ['gestion_tercero_id' => $this->terceroId]);

        $this->assertSame(
            $consecutivoPrevio,
            $this->consecutivoActual(),
            'El rollback debe devolver el consecutivo reservado: la serie oficial no admite saltos (AGN).'
        );
    }

    public function test_consecutivo_revertido_se_reutiliza_sin_dejar_hueco(): void
    {
        $previo = $this->consecutivoActual();

        // Solo la radicación con PQRS pasa por el servicio simulado; la segunda no lo invoca.
        $this->mock(PqrsService::class, function ($mock) {
            $mock->shouldReceive('crearDesdeRadicado')
                ->andThrow(new \RuntimeException('Fallo simulado al abrir el expediente PQRSD'));
        });

        $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertStatus(500);

        $this->assertSame($previo, $this->consecutivoActual(), 'El fallo no debe consumir el consecutivo.');

        $numero = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payload())
            ->assertCreated()
            ->json('data.radicado.num_radicado');

        $esperado = $this->consecutivoActual();
        $this->assertSame(
            ($previo ?? 0) + 1,
            $esperado,
            'Tras el rollback, el contador avanza una sola vez: la serie oficial no deja huecos (AGN).'
        );
        $this->assertMatchesRegularExpression(
            '/0*'.$esperado.'$/',
            (string) $numero,
            'El número emitido corresponde al consecutivo que el fallo anterior había reservado.'
        );
    }

    public function test_el_error_500_no_expone_el_detalle_interno(): void
    {
        config(['app.debug' => false]);

        $this->mock(PqrsService::class, function ($mock) {
            $mock->shouldReceive('crearDesdeRadicado')
                ->andThrow(new \RuntimeException('SQLSTATE[42S02] tabla interna ventanilla_pqrs'));
        });

        $respuesta = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertStatus(500);

        $this->assertSame('Error al crear la radicación', $respuesta->json('message'));
        $this->assertNull($respuesta->json('errors'), 'Fuera de debug el detalle va al log, no al cliente (CWE-209).');
        $this->assertStringNotContainsString('SQLSTATE', $respuesta->getContent());
    }

    public function test_el_acuse_al_remitente_queda_en_el_historial_de_notificaciones(): void
    {
        $radicadoId = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertCreated()
            ->json('data.radicado.id');

        $historial = DB::table('ventanilla_radica_historial_notificaciones')
            ->where('radicado_id', $radicadoId)
            ->where('tipo', 'acuse')
            ->first();

        $this->assertNotNull($historial, 'El acuse enviado al remitente debe quedar trazado.');
        $this->assertSame(1, (int) $historial->total_enviados);
        $this->assertContains(
            'ciudadano.pqrsd@example.com',
            json_decode((string) $historial->destinatarios, true),
            'El historial registra a quién se notificó.'
        );
    }

    public function test_un_listener_caido_no_degrada_la_radicacion_ya_confirmada(): void
    {
        // Listener hostil sobre el mismo evento: simula que el acuse, el historial o la auditoría
        // revientan después del commit. El número oficial ya se emitió, así que la respuesta debe
        // seguir siendo 201: un 500 haría radicar de nuevo y duplicaría el consecutivo (AGN).
        Event::listen(RadicadoRecibidoCreado::class, function () {
            throw new \RuntimeException('Fallo simulado en un efecto posterior al commit');
        });

        $previo = $this->consecutivoActual();

        $radicadoId = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertCreated()
            ->json('data.radicado.id');

        $this->assertSame(($previo ?? 0) + 1, $this->consecutivoActual(), 'El consecutivo se consumió una sola vez.');
        $this->assertDatabaseHas('ventanilla_radica_reci', ['id' => $radicadoId]);
        $this->assertDatabaseHas('ventanilla_pqrs', ['ventanilla_radica_reci_id' => $radicadoId]);
    }

    public function test_la_radicacion_despacha_el_evento_con_el_autor(): void
    {
        Event::fake([RadicadoRecibidoCreado::class]);

        $radicadoId = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payload())
            ->assertCreated()
            ->json('data.radicado.id');

        Event::assertDispatched(
            RadicadoRecibidoCreado::class,
            fn (RadicadoRecibidoCreado $e) => $e->radicado->id === $radicadoId
                && $e->usuarioId === $this->user->id
        );
    }

    public function test_division_territorial_del_afectado_se_hereda_del_tercero(): void
    {
        DB::table('gestion_terceros')->where('id', $this->terceroId)->update(['divi_poli_id' => 1]);

        $radicadoId = $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertCreated()
            ->json('data.radicado.id');

        $this->assertSame(
            1,
            (int) DB::table('ventanilla_pqrs')
                ->where('ventanilla_radica_reci_id', $radicadoId)
                ->value('config_divi_poli_id_afectado'),
            'El PQRS hereda la división territorial del tercero (columna divi_poli_id).'
        );
    }

    public function test_crear_pqrs_exige_tipo_y_prioridad(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payload(['crear_pqrs' => true]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tipo_pqrs_id', 'prioridad']);

        $this->assertDatabaseMissing('ventanilla_radica_reci', ['usuario_crea' => $this->user->id]);
        $this->assertDatabaseMissing('ventanilla_pqrs', ['gestion_tercero_id' => $this->terceroId]);
    }

    public function test_prioridad_fuera_del_dominio_es_rechazada(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs(['prioridad' => 'Inmediata']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prioridad']);
    }

    public function test_tercero_y_clasificacion_inexistentes_son_rechazados(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs([
                'tercero_id' => 99999999,
                'clasifica_documen_id' => 99999999,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tercero_id', 'clasifica_documen_id']);
    }

    public function test_usuario_sin_permiso_de_crear_no_radica(): void
    {
        $sinPermiso = User::factory()->create(['estado' => 1]);
        $sinPermiso->givePermissionTo(Permission::findOrCreate(self::PERM.'Listar', 'web'));

        $this->actingAs($sinPermiso)
            ->postJson('/api/ventanilla/radica-recibida', $this->payloadConPqrs())
            ->assertForbidden();

        $this->assertDatabaseMissing('ventanilla_radica_reci', ['usuario_crea' => $sinPermiso->id]);
    }
}
