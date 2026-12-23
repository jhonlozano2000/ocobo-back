<?php

namespace Tests\Feature\OfiArchivo;

use App\Models\OfiArchivo\OfiArchivoExpediente;
use App\Models\OfiArchivo\OfiArchivoExpedienteDocumento;
use App\Models\User;
use App\Models\VentanillaUnica\Internos\VentanillaRadicaInterno;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * M08-03: expedientes visibles para cualquier titular de "Expedientes -> Ver".
 * M08-04: incorporación de radicados ajenos a un expediente propio.
 * M08-05: edición y retiro de folios en expedientes cerrados.
 */
class AccesoExpedientesTest extends TestCase
{
    use DatabaseTransactions;

    private const PERM = 'Gestion de Archivo -> Expedientes -> ';

    private User $user;

    private User $otro;

    private int $depA;

    private int $depB;

    private int $serieId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['estado' => 1]);
        $this->otro = User::factory()->create(['estado' => 1]);
        foreach (['Ver', 'Crear', 'Editar', 'Incorporar'] as $accion) {
            $this->user->givePermissionTo(Permission::findOrCreate(self::PERM.$accion, 'web'));
        }

        Schema::disableForeignKeyConstraints();
        $this->depA = DB::table('calidad_organigrama')->insertGetId(['tipo' => 'Dependencia', 'nom_organico' => 'Dep A', 'cod_organico' => 'M83A']);
        $oficina = DB::table('calidad_organigrama')->insertGetId(['tipo' => 'Oficina', 'nom_organico' => 'Of A1', 'cod_organico' => 'M83A1', 'parent' => $this->depA]);
        $cargo = DB::table('calidad_organigrama')->insertGetId(['tipo' => 'Cargo', 'nom_organico' => 'Cargo A1', 'cod_organico' => 'M83A1C', 'parent' => $oficina]);
        $this->depB = DB::table('calidad_organigrama')->insertGetId(['tipo' => 'Dependencia', 'nom_organico' => 'Dep B', 'cod_organico' => 'M83B']);
        DB::table('users_cargos')->insert(['user_id' => $this->user->id, 'cargo_id' => $cargo, 'fecha_inicio' => '2026-01-01', 'estado' => 1]);
        $this->serieId = DB::table('clasificacion_documental_trd')->insertGetId(['user_register' => $this->user->id, 'tipo' => 'Serie', 'cod' => 'S83']);
        Schema::enableForeignKeyConstraints();
    }

    private function expediente(int $dependenciaId, string $numero, string $estado = 'abierto'): OfiArchivoExpediente
    {
        return OfiArchivoExpediente::create([
            'numero_expediente' => $numero,
            'nombre_expediente' => 'Expediente '.$numero,
            'anio' => 2026,
            'dependencia_id' => $dependenciaId,
            'serie_trd_id' => $this->serieId,
            'estado' => $estado,
            'fecha_apertura' => '2026-10-11',
            'usuario_apertura_id' => $this->otro->id,
        ] + (Schema::hasColumn('ofi_archivo_expedientes', 'nivel_acceso') ? ['nivel_acceso' => 'publico'] : []));
    }

    public function test_solo_ve_expedientes_de_su_dependencia(): void
    {
        $propio = $this->expediente($this->depA, '2026-M83A-S83-0001');
        $ajeno = $this->expediente($this->depB, '2026-M83B-S83-0001');

        $ids = collect($this->actingAs($this->user)->getJson('/api/archivo/expedientes?per_page=100')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($propio->id));
        $this->assertFalse($ids->contains($ajeno->id));

        $this->actingAs($this->user)->getJson('/api/archivo/expedientes/'.$propio->id)->assertOk();
        $this->actingAs($this->user)->getJson('/api/archivo/expedientes/'.$ajeno->id)->assertNotFound();
        $this->actingAs($this->user)->getJson('/api/archivo/expedientes/'.$ajeno->id.'/indice')->assertNotFound();
        $this->actingAs($this->user)->putJson('/api/archivo/expedientes/'.$ajeno->id, ['nombre_expediente' => 'X'])->assertNotFound();
    }

    public function test_los_historicos_sin_nivel_conservan_el_acceso_por_dependencia(): void
    {
        $propio = $this->expediente($this->depA, '2026-M83A-S83-0025', 'cerrado');
        $ajeno = $this->expediente($this->depB, '2026-M83B-S83-0025', 'cerrado');
        $propio->update(['nivel_acceso' => null]);
        $ajeno->update(['nivel_acceso' => null]);

        $url = '/api/archivo/expedientes';
        $this->actingAs($this->user)->getJson($url.'/'.$propio->id)
            ->assertOk()
            ->assertJsonPath('data.nivel_acceso', null);
        $this->getJson($url.'/'.$ajeno->id)->assertNotFound();
    }

    public function test_ver_todos_no_concede_acceso_a_clasificados_ni_reservados(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate(OfiArchivoExpediente::PERMISO_VER_TODOS, 'web'));
        $this->actingAs($this->user);
        foreach (OfiArchivoExpediente::NIVELES_RESTRINGIDOS as $nivel) {
            $exp = $this->expediente($this->depA, 'QA-'.uniqid());
            $exp->update(['nivel_acceso' => $nivel, 'usuario_apertura_id' => $this->user->id]);
            $url = '/api/archivo/expedientes/'.$exp->id;
            $this->getJson('/api/archivo/expedientes?search='.$exp->numero_expediente)->assertOk()->assertJsonMissing(['id' => $exp->id]);
            $this->getJson($url)->assertNotFound();
            $this->get($url.'/indice')->assertNotFound();
            $this->get($url.'/indice-xml')->assertNotFound();
            $this->getJson($url.'/indice/versiones')->assertNotFound();
        }
        $this->user->givePermissionTo(Permission::findOrCreate(OfiArchivoExpediente::PERMISO_VER_RESERVADOS, 'web'));
        $this->getJson($url)->assertOk();
    }

    public function test_no_abre_expedientes_de_otra_dependencia(): void
    {
        $this->actingAs($this->user)->postJson('/api/archivo/expedientes', [
            'nombre_expediente' => 'Ajeno', 'dependencia_id' => $this->depB, 'serie_trd_id' => $this->serieId,
            'soporte' => 'electronico', 'nivel_acceso' => 'publico',
        ])->assertForbidden();
    }

    public function test_el_archivo_central_ve_todos(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate(OfiArchivoExpediente::PERMISO_VER_TODOS, 'web'));
        $ajeno = $this->expediente($this->depB, '2026-M83B-S83-0002');

        $this->actingAs($this->user)->getJson('/api/archivo/expedientes/'.$ajeno->id)->assertOk();
    }

    public function test_expediente_cerrado_no_se_edita_ni_pierde_folios(): void
    {
        // B11: los folios se incorporan con el expediente abierto; después se cierra
        $cerrado = $this->expediente($this->depA, '2026-M83A-S83-0002');
        $doc = OfiArchivoExpedienteDocumento::create([
            'expediente_id' => $cerrado->id, 'orden' => 0, 'tipo_documental' => 'Documento',
            'fecha_documento' => '2026-10-11', 'asunto' => 'Doc', 'usuario_id' => $this->otro->id,
        ]);
        $cerrado->update(['estado' => 'cerrado']);

        $this->actingAs($this->user)->putJson('/api/archivo/expedientes/'.$cerrado->id, ['folios_fisicos' => 99])
            ->assertUnprocessable();
        $this->assertSame(0, (int) $cerrado->fresh()->folios_fisicos);

        $this->actingAs($this->user)
            ->postJson("/api/archivo/expedientes/{$cerrado->id}/documentos/{$doc->id}/soft-delete")
            ->assertUnprocessable();
        $this->assertNotNull(OfiArchivoExpedienteDocumento::find($doc->id));
    }

    /** M08-16: array_filter impedía dejar los folios en 0 o vaciar los datos físicos */
    public function test_actualizar_permite_folios_en_cero_y_vaciar_datos_fisicos(): void
    {
        $abierto = $this->expediente($this->depA, '2026-M83A-S83-0005');
        $abierto->update(['folios_fisicos' => 12, 'caja' => 'C1', 'ubicacion_fisica' => 'Bodega 1']);

        $this->actingAs($this->user)->putJson('/api/archivo/expedientes/'.$abierto->id, [
            'folios_fisicos' => 0, 'caja' => '', 'nombre_expediente' => '',
        ])->assertOk();

        $abierto->refresh();
        $this->assertSame(0, (int) $abierto->folios_fisicos);
        $this->assertNull($abierto->caja);
        $this->assertSame('Bodega 1', $abierto->ubicacion_fisica);
        $this->assertSame('Expediente 2026-M83A-S83-0005', $abierto->nombre_expediente);
    }

    /** M08-06: el retiro es lógico; el binario se conserva y un segundo retiro no descuenta folios */
    public function test_retirar_folio_conserva_el_binario_y_es_idempotente(): void
    {
        Storage::fake('archivo_expedientes');
        Storage::disk('archivo_expedientes')->put('m0806/doc.pdf', 'contenido');
        $abierto = $this->expediente($this->depA, '2026-M83A-S83-0004');
        $doc = OfiArchivoExpedienteDocumento::create([
            'expediente_id' => $abierto->id, 'orden' => 0, 'tipo_documental' => 'Documento',
            'fecha_documento' => '2026-10-11', 'asunto' => 'Doc', 'usuario_id' => $this->otro->id,
            'archivo_path' => 'm0806/doc.pdf', 'hash_sha256' => hash('sha256', 'contenido'),
        ]);
        $url = "/api/archivo/expedientes/{$abierto->id}/documentos/{$doc->id}/soft-delete";

        $this->actingAs($this->user)->postJson($url)->assertOk();
        $this->assertFalse($doc->fresh()->activo);
        Storage::disk('archivo_expedientes')->assertExists('m0806/doc.pdf');
        $this->assertSame(0, (int) $abierto->fresh()->total_folios_elec);

        $this->actingAs($this->user)->postJson($url)->assertUnprocessable();
        $this->assertSame(0, (int) $abierto->fresh()->total_folios_elec);
        $retiro = $abierto->eventos()->where('accion', 'retiro')->sole();
        $this->assertSame($this->user->id, (int) $retiro->usuario_id);
        $this->assertSame($doc->id, $retiro->detalle['documento_id']);
    }

    /** M08-09: el hash sellado al cerrar es el del índice PDF/XML y los folios retirados se marcan */
    public function test_indice_es_verificable_y_marca_folios_retirados(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate(self::PERM.'Cerrar', 'web'));
        $exp = $this->expediente($this->depA, '2026-M83A-S83-0005');
        $base = ['expediente_id' => $exp->id, 'orden' => 0, 'tipo_documental' => 'Documento',
            'fecha_documento' => '2026-10-11', 'usuario_id' => $this->otro->id]
            // B14: el cierre exige folios tipificados con la TRD
            + (Schema::hasColumn('ofi_archivo_expedientes_documentos', 'tipo_documental_id') ? ['tipo_documental_id' => 1] : []);
        Storage::disk('archivo_expedientes')->put('activo.txt', 'activo');
        OfiArchivoExpedienteDocumento::create($base + ['asunto' => 'Activo', 'archivo_path' => 'activo.txt', 'hash_sha256' => hash('sha256', 'activo')]);
        OfiArchivoExpedienteDocumento::create($base + ['asunto' => 'Retirado', 'hash_sha256' => str_repeat('b', 64)])->delete();

        $this->actingAs($this->user)->postJson("/api/archivo/expedientes/{$exp->id}/cerrar", ['motivo_cierre' => 'Fin'])->assertOk();
        $hashIndice = $exp->fresh()->hash_indice;

        $xml = simplexml_load_string($this->get("/api/archivo/expedientes/{$exp->id}/indice-xml")->assertOk()->getContent());
        $this->assertSame($hashIndice, (string) $xml->Integridad->HashIndice);
        $this->assertSame('2026-10-11', (string) $xml->Documentos->Documento[0]->FechaDocumento);
        $this->assertStringStartsWith(today()->toDateString(), (string) $xml->Documentos->Documento[0]->FechaIncorporacion);
        $this->assertSame(['1', '2'], array_map(fn ($folio) => (string) $folio['folio'], iterator_to_array($xml->Documentos->children(), false)));
        $this->assertSame(hash('sha256', 'activo'), (string) $xml->Documentos->Documento[0]->Huella);
        $this->assertSame('retirado', (string) $xml->Documentos->Documento[1]['estado']);

        $this->get("/api/archivo/expedientes/{$exp->id}/indice")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** M08-13/M09-07: el expediente se clasifica en una Serie/SubSerie vigente de su dependencia */
    public function test_solo_abre_expedientes_en_series_vigentes_de_su_dependencia(): void
    {
        if (! Schema::hasColumn('ofi_archivo_expedientes', 'nivel_acceso')) {
            $this->markTestSkipped('Requiere la migración 2026_10_19_110000.');
        }
        Schema::disableForeignKeyConstraints();
        $version = fn (int $dep, string $estado) => DB::table('clasificacion_documental_trd_versiones')->insertGetId([
            'dependencia_id' => $dep, 'version' => random_int(1000, 9999), 'estado_version' => $estado, 'user_register' => $this->otro->id,
        ]);
        $nodo = fn (string $tipo, int $dep, int $versionId, ?int $parent = null) => DB::table('clasificacion_documental_trd')->insertGetId([
            'tipo' => $tipo, 'cod' => 'V'.random_int(100, 999), 'nom' => $tipo, 'parent' => $parent,
            'dependencia_id' => $dep, 'version_id' => $versionId, 'user_register' => $this->otro->id,
        ]);
        $activa = $version($this->depA, 'ACTIVO');
        $serie = $nodo('Serie', $this->depA, $activa);
        $tipoDoc = $nodo('TipoDocumento', $this->depA, $activa, $serie);
        $borrador = $nodo('Serie', $this->depA, $version($this->depA, 'TEMP'));
        $ajena = $nodo('Serie', $this->depB, $version($this->depB, 'ACTIVO'));
        Schema::enableForeignKeyConstraints();
        $abrir = fn (int $serieId) => $this->actingAs($this->user)->postJson('/api/archivo/expedientes', [
            'nombre_expediente' => 'Clasificado', 'dependencia_id' => $this->depA, 'serie_trd_id' => $serieId,
            'soporte' => 'electronico', 'nivel_acceso' => 'publico',
        ]);

        $abrir($tipoDoc)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'tipo documental'));
        $abrir($borrador)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'vigente'));
        $abrir($ajena)->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'dependencia'));
        $id = $abrir($serie)->assertCreated()->json('data.id');

        $this->actingAs($this->user)->putJson('/api/archivo/expedientes/'.$id, ['serie_trd_id' => $tipoDoc])->assertUnprocessable();
        $this->assertSame($serie, (int) OfiArchivoExpediente::find($id)->serie_trd_id);

        // El árbol para clasificar expedientes solo trae la versión vigente
        $this->user->givePermissionTo(Permission::findOrCreate('TRD -> Listar', 'web'));
        $ids = collect($this->getJson("/api/clasifica-documental/trd/dependencia/{$this->depA}?vigente=1")->assertOk()->json('data.elementos'))->pluck('id');
        $this->assertTrue($ids->contains($serie));
        $this->assertFalse($ids->contains($borrador));
    }

    private function assertNoIncorpora(string $tipo, int $radicadoId): void
    {
        $propio = $this->expediente($this->depA, '2026-M83A-S83-0003');

        $this->actingAs($this->user)->postJson("/api/archivo/expedientes/{$propio->id}/incorporar", [
            'documentable_type' => $tipo, 'documentable_id' => $radicadoId,
        ])->assertNotFound();
        $this->assertSame(0, OfiArchivoExpedienteDocumento::where('expediente_id', $propio->id)->count());
    }

    public function test_no_incorpora_radicados_recibidos_ajenos(): void
    {
        Schema::disableForeignKeyConstraints();
        $id = DB::table('ventanilla_radica_reci')->insertGetId(['num_radicado' => 'M83-R-1', 'medio_recep_id' => 1, 'usuario_crea' => $this->otro->id]);
        Schema::enableForeignKeyConstraints();

        $this->assertNoIncorpora('radicado_recibido', $id);
    }

    public function test_incorpora_radicados_recibidos_propios(): void
    {
        $propio = $this->expediente($this->depA, '2026-M83A-S83-0004');
        Schema::disableForeignKeyConstraints();
        $id = DB::table('ventanilla_radica_reci')->insertGetId(['num_radicado' => 'M83-R-2', 'medio_recep_id' => 1, 'usuario_crea' => $this->user->id]);
        Schema::enableForeignKeyConstraints();

        $this->actingAs($this->user)->postJson("/api/archivo/expedientes/{$propio->id}/incorporar", [
            'documentable_type' => 'radicado_recibido', 'documentable_id' => $id,
        ])->assertOk();
    }

    public function test_no_incorpora_radicados_enviados_ajenos(): void
    {
        if (! Schema::hasTable('ventanilla_radica_enviados_responsable')) {
            // Tabla de sesión (sin commit implícito) mientras la BD de pruebas no tenga la migración
            DB::statement('CREATE TEMPORARY TABLE ventanilla_radica_enviados_responsable LIKE ventanilla_radica_enviados_responsa');
        }
        Schema::disableForeignKeyConstraints();
        $id = DB::table('ventanilla_radica_enviados')->insertGetId([
            'num_radicado' => 'M83-E-1', 'clasifica_documen_id' => 1, 'medio_enviado_id' => 1,
            'tercero_id' => 1, 'tipo_respuesta_id' => 1, 'usuario_crea' => $this->otro->id,
        ]);
        Schema::enableForeignKeyConstraints();

        $this->assertNoIncorpora('radicado_enviado', $id);
    }

    /** B08: las comunicaciones internas se incorporan con el mismo alcance que los radicados */
    public function test_detalle_e_historial_paginan_sin_perder_orden_ni_integridad(): void
    {
        $expediente = $this->expediente($this->depA, '2026-M83A-S83-0027');
        for ($orden = 1; $orden <= 21; $orden++) {
            OfiArchivoExpedienteDocumento::create([
                'expediente_id' => $expediente->id, 'orden' => $orden, 'tipo_documental' => 'Documento',
                'fecha_documento' => '2026-10-11', 'asunto' => "Folio {$orden}", 'usuario_id' => $this->user->id,
            ]);
        }

        $url = "/api/archivo/expedientes/{$expediente->id}";
        $this->actingAs($this->user)->getJson($url.'?documentos_pagina=1')->assertOk()
            ->assertJsonCount(20, 'data.documentos')
            ->assertJsonPath('data.documentos_paginacion.total', 21)
            ->assertJsonPath('data.documentos.0.numero_folio', 1);
        $this->getJson($url.'?documentos_pagina=2')->assertOk()
            ->assertJsonCount(1, 'data.documentos')
            ->assertJsonPath('data.documentos.0.numero_folio', 21);
        $this->getJson($url)->assertOk()->assertJsonCount(21, 'data.documentos');

        $historial = $url.'/historial?page=';
        $this->getJson($historial.'1')->assertOk()
            ->assertJsonCount(20, 'data.eventos')
            ->assertJsonPath('data.integro', true);
        $this->getJson($historial.'2')->assertOk()
            ->assertJsonPath('data.eventos.0.secuencia', 21)
            ->assertJsonPath('data.paginacion.current_page', 2)
            ->assertJsonPath('data.integro', true);
    }

    public function test_incorpora_internos_propios_y_no_ajenos(): void
    {
        // Tablas de sesión (sin commit implícito) mientras la BD no tenga el renombre a plural
        foreach (['responsa', 'proyectores'] as $sufijo) {
            if (! Schema::hasTable("ventanilla_radica_internos_{$sufijo}")) {
                DB::statement("CREATE TEMPORARY TABLE ventanilla_radica_internos_{$sufijo} LIKE ventanilla_radica_interno_{$sufijo}");
            }
        }
        Schema::disableForeignKeyConstraints();
        $interno = fn (int $usuario) => DB::table('ventanilla_radica_internos')->insertGetId([
            'num_radicado' => 'B08-I-'.uniqid(), 'clasifica_documen_id' => 1, 'usuario_crea' => $usuario,
            'asunto' => 'Memorando de apoyo', 'hash_sha256' => str_repeat('f', 64), 'fec_docu' => '2025-06-03',
        ]);
        $propio = $interno($this->user->id);
        $ajeno = $interno($this->otro->id);
        Schema::enableForeignKeyConstraints();

        $this->assertNoIncorpora('radicado_interno', $ajeno);

        $exp = $this->expediente($this->depA, '2026-M83A-S83-0008');
        $this->actingAs($this->user)->postJson("/api/archivo/expedientes/{$exp->id}/incorporar", [
            'documentable_type' => 'radicado_interno', 'documentable_id' => $propio,
        ])->assertOk();

        $folio = OfiArchivoExpedienteDocumento::where('expediente_id', $exp->id)->sole();
        $this->assertSame(VentanillaRadicaInterno::class, $folio->documentable_type);
        $this->assertSame('2025-06-03', $folio->fecha_documento);
        $this->assertSame(today()->toDateString(), $folio->fecha_incorporacion->toDateString());
        $this->assertSame(str_repeat('f', 64), $folio->hash_sha256, 'La huella del interno queda fijada en el folio');
    }
}
