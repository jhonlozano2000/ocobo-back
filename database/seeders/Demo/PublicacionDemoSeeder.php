<?php

namespace Database\Seeders\Demo;

use App\Models\User;
use App\Services\VentanillaUnica\PqrsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/** @author Jhon Javer Lozano Arce | 2026-12-08 */
class PublicacionDemoSeeder extends Seeder
{
    public function run(): void
    {
        $password = getenv('OCOBO_DEMO_PASSWORD');
        if (rtrim((string) config('app.url'), '/') !== 'https://demo.ocobodocumental.com'
            || ! is_string($password) || strlen($password) < 8) {
            throw new \RuntimeException('Se requiere la URL exacta de la demo y la contraseña de demostración.');
        }

        DB::transaction(function () use ($password) {
            $admin = User::where('email', 'admin@admin.com')->lockForUpdate()->firstOrFail();
            $hash = Hash::make($password);
            $departamento = $this->fila('calidad_organigrama', ['cod_organico' => 'DEMO-D'], [
                'tipo' => 'Dependencia', 'nom_organico' => 'Gestión institucional demo',
            ]);
            $oficina = $this->fila('calidad_organigrama', ['cod_organico' => 'DEMO-O'], [
                'tipo' => 'Oficina', 'nom_organico' => 'Atención ciudadana demo', 'parent' => $departamento,
            ]);
            $archivo = $this->fila('calidad_organigrama', ['cod_organico' => 'DEMO-A'], [
                'tipo' => 'Oficina', 'nom_organico' => 'Archivo institucional demo', 'parent' => $departamento,
            ]);
            $cuentas = $this->usuarios($hash, $departamento, $oficina, $archivo);
            $trd = $this->trd($departamento, $admin->id);
            $this->radicados($cuentas, $trd);
            $admin->forceFill(['password' => $hash, 'debe_cambiar_password' => false])->save();
        });
    }

    /** Cada perfil tiene una asignación activa y los permisos del flujo existente. */
    private function usuarios(string $hash, int $departamento, int $oficina, int $archivo): array
    {
        $perfiles = [
            'radicador' => ['Radicador', $oficina, [
                'Radicador correspondencia recibida', 'Radicador correspondencia enviada',
                'Radicador correspondencia interna', 'Radicador PQRSF',
            ], null],
            'jefe-dependencia' => ['Jefe de dependencia', $departamento, ['Mi espacion'], 'Mi Bandeja -> Jefe de dependencia'],
            'jefe-archivo' => ['Jefe de archivo', $archivo, ['Mi espacion', 'Jefe de Archivo'], null],
            'jefe-oficina' => ['Jefe de oficina', $oficina, ['Mi espacion'], 'Mi Bandeja -> Jefe de oficina'],
            'funcionario' => ['Funcionario', $oficina, ['Mi espacion'], null],
        ];
        $cuentas = [];
        $n = 0;
        foreach ($perfiles as $clave => [$nombre, $parent, $roles, $permiso]) {
            for ($i = 1; $i <= 2; $i++) {
                $cargo = $this->fila('calidad_organigrama', ['cod_organico' => 'DEMOC'.++$n], [
                    'tipo' => 'Cargo', 'nom_organico' => "$nombre $i (demo)", 'parent' => $parent,
                ]);
                $user = User::firstOrNew(['email' => "demo.$clave.$i@example.invalid"]);
                $user->forceFill([
                    'num_docu' => 'OCOBODEMO'.$n, 'nombres' => $nombre, 'apellidos' => "Demo $i",
                    'password' => $hash, 'estado' => true, 'debe_cambiar_password' => false,
                ])->save();
                $user->syncRoles(array_map(fn (string $rol) => Role::findByName($rol, 'web'), $roles));
                if ($permiso) {
                    $user->givePermissionTo($permiso);
                }
                $asignacion = $this->fila('users_cargos', ['user_id' => $user->id, 'cargo_id' => $cargo], [
                    'fecha_inicio' => now()->toDateString(), 'estado' => true,
                ]);
                $cuentas[$clave][] = [$user->id, $asignacion];
            }
        }

        return $cuentas;
    }

    private function trd(int $dependencia, int $admin): int
    {
        $version = $this->fila('clasificacion_documental_trd_versiones', [
            'dependencia_id' => $dependencia, 'version' => 1,
        ], [
            'dependencia_cod' => 'DEMO-D', 'dependencia_nom' => 'Gestión institucional demo',
            'estado_version' => 'ACTIVO', 'user_register' => $admin,
        ]);
        $datos = ['dependencia_id' => $dependencia, 'user_register' => $admin, 'estado_version' => 'ACTIVO'];
        $serie = $this->fila('clasificacion_documental_trd', [
            'version_id' => $version, 'tipo' => 'Serie', 'cod' => '90', 'parent' => null,
        ], $datos + ['nom' => 'Atención ciudadana']);

        return $this->fila('clasificacion_documental_trd', [
            'version_id' => $version, 'tipo' => 'SubSerie', 'cod' => '01', 'parent' => $serie,
        ], $datos + ['nom' => 'Solicitudes y respuestas', 'a_g' => '2', 'a_c' => '8', 'ct' => true, 'electronico' => true]);
    }

    private function radicados(array $cuentas, int $trd): void
    {
        $medio = $this->catalogo('TipRecep');
        $respuesta = $this->catalogo('TipRespues');
        $tipos = $this->catalogo('TipoPQRSF');
        $pqrs = app(PqrsService::class);
        $tercero = $this->fila('gestion_terceros', ['num_docu_nit' => 'OCOBODEMO-EXT'], [
            'tipo' => 'Natural', 'nom_razo_soci' => 'Ciudadanía ficticia OCOBO',
        ]);
        $asuntos = ['Solicitud de información', 'Consulta de trámite', 'Petición de copia', 'Seguimiento de servicio', 'Solicitud de orientación'];
        $responsables = array_merge(...array_values($cuentas));
        $internoAnterior = null;
        for ($i = 1; $i <= 50; $i++) {
            [$actor] = $cuentas['radicador'][($i - 1) % 2];
            [, $responsable] = $responsables[($i - 1) % count($responsables)];
            $sufijo = sprintf('%03d', $i);
            $fecha = now()->subDays(51 - $i)->startOfDay();
            $comunes = [
                'clasifica_documen_id' => $trd, 'usuario_crea' => $actor,
                'fec_docu' => $fecha->toDateString(), 'fec_venci' => $fecha->copy()->addDays(20)->toDateString(),
                'created_at' => $fecha, 'estado_trabajo' => 'en_proceso',
            ];
            $asunto = $asuntos[($i - 1) % count($asuntos)]." · demo $sufijo";
            $recibido = $this->fila('ventanilla_radica_reci', ['num_radicado' => "OCOBO-DEMO-R-$sufijo"],
                $comunes + ['asunto' => $asunto, 'tercero_id' => $tercero, 'medio_recep_id' => $medio[0]]);
            $enviado = $this->fila('ventanilla_radica_enviados', ['num_radicado' => "OCOBO-DEMO-E-$sufijo"],
                $comunes + ['asunto' => "Respuesta: $asunto", 'tercero_id' => $tercero, 'medio_enviado_id' => $medio[0], 'tipo_respuesta_id' => $respuesta[0]]);
            $interno = $this->fila('ventanilla_radica_internos', ['num_radicado' => "OCOBO-DEMO-I-$sufijo"],
                $comunes + ['asunto' => "Seguimiento interno de OCOBO-DEMO-R-$sufijo: $asunto"]);
            $this->fila('ventanilla_radica_enviados_respuestas', ['radica_enviado_id' => $enviado, 'radica_reci_id' => $recibido], []);
            DB::table('ventanilla_radica_reci')->where('id', $recibido)->whereNull('radicado_respuesta')
                ->update(['radicado_respuesta' => "OCOBO-DEMO-E-$sufijo"]);
            $this->fila('ventanilla_radica_reci_responsa', [
                'radica_reci_id' => $recibido, 'users_cargos_id' => $responsable,
            ], ['custodio' => true]);
            $this->fila('ventanilla_radica_internos_destina', ['radica_interno_id' => $interno, 'users_cargos_id' => $responsable], []);
            if ($i % 2 === 0) {
                $this->fila('ventanilla_radica_internos_respuestas', [
                    'radica_interno_id' => $internoAnterior, 'radica_interno_respuesta_id' => $interno,
                ], []);
            }
            $internoAnterior = $interno;
            // La PQRS hereda responsables del radicado recibido.
            if (! DB::table('ventanilla_pqrs')->where('ventanilla_radica_reci_id', $recibido)->exists()) {
                $pqrs->crearDesdeRadicado($recibido, [
                    'tipo_pqrs_id' => $tipos[($i - 1) % count($tipos)],
                    'fechor_tramite' => $fecha,
                ]);
            }
        }
    }

    private function catalogo(string $codigo): array
    {
        $ids = DB::table('config_listas_detalles as detalle')->join('config_listas as lista', 'lista.id', '=', 'detalle.lista_id')
            ->where('lista.cod', $codigo)->orderBy('detalle.id')->pluck('detalle.id')->all();

        return $ids ?: throw new \RuntimeException("Falta el catálogo $codigo.");
    }

    private function fila(string $tabla, array $clave, array $datos): int
    {
        $id = DB::table($tabla)->where($clave)->value('id');

        return $id ?? DB::table($tabla)->insertGetId($clave + $datos + ['created_at' => now(), 'updated_at' => now()]);
    }
}
