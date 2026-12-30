<?php

namespace App\Http\Controllers\ClasificacionDocumental;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClasificacionDocumental\AprobarTRDVersionRequest;
use App\Http\Requests\ClasificacionDocumental\ClasificacionDocumentalTRDVersionRequest;
use App\Http\Traits\ApiResponseTrait;
use App\Models\Calidad\CalidadOrganigrama;
use App\Models\ClasificacionDocumental\ClasificacionDocumentalTRDVersion;
use App\Models\Notificacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ClasificacionDocumentalTRDVersionController extends Controller
{
    use ApiResponseTrait;

    /**
     * Obtiene el listado de versiones TRD con paginación.
     *
     * Este método retorna todas las versiones de TRD ordenadas por fecha de creación,
     * incluyendo información de la dependencia y el usuario que aprobó.
     *
     * @param  Request  $request  La solicitud HTTP
     * @return JsonResponse Respuesta JSON con las versiones
     *
     * @queryParam per_page integer Número de elementos por página (por defecto: 10). Example: 15
     * @queryParam dependencia_id integer Filtrar por dependencia específica. Example: 1
     * @queryParam estado_version string Filtrar por estado (TEMP, ACTIVO, HISTORICO). Example: "ACTIVO"
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Versiones obtenidas exitosamente",
     *   "data": {
     *     "current_page": 1,
     *     "data": [
     *       {
     *         "id": 1,
     *         "version": 1,
     *         "estado_version": "ACTIVO",
     *         "dependencia": {
     *           "id": 1,
     *           "nom_organico": "Secretaría General"
     *         },
     *         "aprobado_por": {
     *           "id": 1,
     *           "name": "Admin User"
     *         }
     *       }
     *     ]
     *   }
     * }
     */
    public function index(Request $request)
    {
        try {
            $query = ClasificacionDocumentalTRDVersion::with(['dependencia', 'aprobadoPor']);

            // Aplicar filtros
            if ($request->filled('dependencia_id')) {
                $query->where('dependencia_id', $request->dependencia_id);
            }

            if ($request->filled('estado_version')) {
                $query->where('estado_version', $request->estado_version);
            }

            $perPage = $request->get('per_page', 10);
            $versiones = $query->orderBy('created_at', 'desc')->paginate($perPage);

            return $this->successResponse($versiones, 'Versiones obtenidas exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener las versiones', $e->getMessage(), 500);
        }
    }

    /**
     * Crea una nueva versión TRD para una dependencia.
     *
     * Este método crea una nueva versión temporal que debe ser aprobada
     * antes de ser activada en el sistema.
     *
     * @param  ClasificacionDocumentalTRDVersionRequest  $request  La solicitud HTTP validada
     * @return JsonResponse Respuesta JSON con la versión creada
     *
     * @bodyParam dependencia_id integer required ID de la dependencia. Example: 1
     * @bodyParam observaciones string Observaciones sobre la nueva versión. Example: "Actualización de procedimientos"
     *
     * @response 201 {
     *   "status": true,
     *   "message": "Versión creada exitosamente",
     *   "data": {
     *     "id": 1,
     *     "version": 2,
     *     "estado_version": "TEMP",
     *     "dependencia_id": 1
     *   }
     * }
     * @response 400 {
     *   "status": false,
     *   "message": "La dependencia ya tiene una versión pendiente por aprobar"
     * }
     */
    public function store(ClasificacionDocumentalTRDVersionRequest $request)
    {
        try {
            DB::beginTransaction();

            // Sin el bloqueo, dos solicitudes simultáneas pasaban la verificación y creaban dos TEMP
            CalidadOrganigrama::whereKey($request->dependencia_id)->lockForUpdate()->first();

            // Verificar si ya existe una versión pendiente
            $versionPendiente = ClasificacionDocumentalTRDVersion::where('dependencia_id', $request->dependencia_id)
                ->where('estado_version', 'TEMP')
                ->exists();

            if ($versionPendiente) {
                DB::rollBack();

                return $this->errorResponse('La dependencia ya tiene una versión pendiente por aprobar', null, 400);
            }

            // Obtener la última versión para calcular el número de la nueva
            $ultimaVersion = ClasificacionDocumentalTRDVersion::where('dependencia_id', $request->dependencia_id)
                ->max('version');

            $nuevaVersion = ClasificacionDocumentalTRDVersion::create([
                'dependencia_id' => $request->dependencia_id,
                'version' => ($ultimaVersion ?? 0) + 1,
                'estado_version' => 'TEMP',
                'observaciones' => $request->observaciones,
                'user_register' => auth()->id(),
            ]);

            DB::commit();

            return $this->successResponse($nuevaVersion->load('dependencia'), 'Versión creada exitosamente', 201);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al crear la versión', $e->getMessage(), 500);
        }
    }

    /**
     * Obtiene una versión TRD específica con sus relaciones.
     *
     * @param  int  $id  ID de la versión
     * @return JsonResponse Respuesta JSON con la versión
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Versión obtenida exitosamente",
     *   "data": {
     *     "id": 1,
     *     "version": 1,
     *     "estado_version": "ACTIVO",
     *     "dependencia": {
     *       "id": 1,
     *       "nom_organico": "Secretaría General"
     *     }
     *   }
     * }
     * @response 404 {
     *   "status": false,
     *   "message": "Versión no encontrada"
     * }
     */
    public function show($id)
    {
        try {
            $version = ClasificacionDocumentalTRDVersion::with(['dependencia', 'aprobadoPor'])
                ->find($id);

            if (! $version) {
                return $this->errorResponse('Versión no encontrada', null, 404);
            }

            return $this->successResponse($version, 'Versión obtenida exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener la versión', $e->getMessage(), 500);
        }
    }

    /**
     * B18: registra (o corrige) la inscripción de una versión aprobada en el Registro Único de
     * Series Documentales. Sin ella no se proponen eliminaciones de sus series.
     */
    public function registrarRusd(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'rusd_inscrita' => 'required|boolean',
            'rusd_numero' => 'required_if_accepted:rusd_inscrita|nullable|string|max:50',
            'rusd_fecha' => 'required_if_accepted:rusd_inscrita|nullable|date|before_or_equal:today',
        ]);
        $version = ClasificacionDocumentalTRDVersion::findOrFail($id);
        if ($version->estado_version === 'TEMP') {
            return $this->warningResponse('Solo una versión aprobada se inscribe en el RUSD');
        }
        $inscrita = (bool) $datos['rusd_inscrita'];
        $version->update([
            'rusd_inscrita' => $inscrita,
            'rusd_numero' => $inscrita ? trim($datos['rusd_numero']) : null,
            'rusd_fecha' => $inscrita ? $datos['rusd_fecha'] : null,
        ]);

        return $this->successResponse($version, $inscrita ? 'Inscripción en el RUSD registrada' : 'Inscripción en el RUSD retirada');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, ClasificacionDocumentalTRDVersion $clasificacionDocumentalTRDVersion)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ClasificacionDocumentalTRDVersion $clasificacionDocumentalTRDVersion)
    {
        //
    }

    /**
     * Aprueba una versión TRD pendiente.
     *
     * Este método cambia el estado de una versión de TEMP a ACTIVO,
     * marcando las versiones anteriores como HISTORICO.
     *
     * @param  AprobarTRDVersionRequest  $request  La solicitud HTTP validada
     * @param  int  $dependenciaId  ID de la dependencia
     * @return JsonResponse Respuesta JSON
     *
     * @bodyParam observaciones string required Observaciones sobre la aprobación. Example: "Aprobado por cumplir estándares"
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Versión aprobada exitosamente"
     * }
     * @response 404 {
     *   "status": false,
     *   "message": "La dependencia no existe"
     * }
     * @response 400 {
     *   "status": false,
     *   "message": "No hay versiones pendientes por aprobar"
     * }
     */
    public function aprobarVersion(AprobarTRDVersionRequest $request, $dependenciaId)
    {
        // Verificar que el usuario tiene la habilidad Jefe de Archivo (rol o permiso)
        // La guarda va antes del try: dentro, el catch revierte la transaccion de entrada y
        // esta solo debe existir cuando ya se autorizo la aprobacion.
        $user = auth()->user();
        if (! $user->can('Jefe de Archivo')) {
            return $this->errorResponse('No tiene permisos para aprobar versiones TRD. Solo el Jefe de Archivo puede realizar esta acción.', null, 403);
        }

        try {
            DB::beginTransaction();

            // M10-09: se bloquean todas las versiones de la dependencia (en orden de id, para no generar
            // interbloqueos) y así dos aprobaciones simultáneas no dejan dos versiones ACTIVO
            $dependenciaVersion = ClasificacionDocumentalTRDVersion::whereKey($request->versionId)->value('dependencia_id');
            $versionPendiente = ClasificacionDocumentalTRDVersion::where('dependencia_id', $dependenciaVersion)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->firstWhere('id', (int) $request->versionId);

            if (! $versionPendiente) {
                DB::rollBack();

                return $this->errorResponse('La versión no existe', null, 404);
            }

            if ($versionPendiente->estado_version !== 'TEMP') {
                DB::rollBack();

                return $this->errorResponse('Solo se pueden aprobar versiones en estado TEMP', null, 400);
            }

            // Segregación de funciones (M10-02): quien elabora la versión no la aprueba
            if ((int) $versionPendiente->user_register === (int) $user->id) {
                DB::rollBack();

                return $this->warningResponse('Quien registró la versión TRD no puede aprobarla');
            }

            $dependenciaId = $versionPendiente->dependencia_id;

            // Marcar versiones ACTIVO como HISTORICO (de la misma dependencia)
            ClasificacionDocumentalTRDVersion::where('dependencia_id', $dependenciaId)
                ->where('estado_version', 'ACTIVO')
                ->update(['estado_version' => 'HISTORICO']);

            // Aprobar la nueva versión
            $versionPendiente->update([
                'estado_version' => 'ACTIVO',
                'aprobado_por' => auth()->id(),
                'observaciones' => $request->observaciones,
                'fecha_aprobacion' => now(),
            ]);

            // Notificar al creador de la versión
            try {
                $versionPendiente->loadMissing('userRegister', 'dependencia');

                Notificacion::create([
                    'user_id' => $versionPendiente->user_register,
                    'type' => 'trd.aprobada',
                    'title' => 'Versión TRD aprobada',
                    'message' => sprintf(
                        'La versión %s de la TRD de "%s" ha sido aprobada.',
                        $versionPendiente->version,
                        $versionPendiente->dependencia?->nom_organico ?? 'la dependencia'
                    ),
                    'notifiable_type' => get_class($versionPendiente),
                    'notifiable_id' => $versionPendiente->id,
                    'data' => [
                        'url' => "/clasificacion-documental/trd-versiones/{$versionPendiente->id}",
                    ],
                ]);
            } catch (\Throwable $e) {
                logger()->warning('Failed to notify TRD version approval', [
                    'version_id' => $versionPendiente->id,
                    'error' => $e->getMessage(),
                ]);
            }

            DB::commit();

            return $this->successResponse(null, 'Versión aprobada exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al aprobar la versión', $e->getMessage(), 500);
        }
    }

    /**
     * Lista las dependencias con TRD pendientes por aprobar.
     *
     * Este método retorna todas las dependencias que tienen versiones TRD
     * en estado TEMP que requieren aprobación.
     *
     * @return JsonResponse Respuesta JSON con dependencias pendientes
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Dependencias pendientes obtenidas exitosamente",
     *   "data": [
     *     {
     *       "id": 1,
     *       "nom_organico": "Secretaría General",
     *       "cod_organico": "SG001",
     *       "trds": [
     *         {
     *           "version": 2,
     *           "estado_version": "TEMP"
     *         }
     *       ]
     *     }
     *   ]
     * }
     * @response 404 {
     *   "status": false,
     *   "message": "No hay TRD pendientes por aprobar"
     * }
     */
    public function listarPendientesPorAprobar()
    {
        try {
            // Verificar que el usuario tiene la habilidad Jefe de Archivo (rol o permiso)
            $user = auth()->user();
            if (! $user->can('Jefe de Archivo')) {
                return $this->successResponse([], 'No tiene permisos para ver versiones pendientes');
            }

            // Obtener las dependencias con TRD en estado TEMP
            $dependencias = CalidadOrganigrama::whereHas('trdVersiones', function ($query) {
                $query->where('estado_version', 'TEMP');
            })
                ->with(['trdVersiones' => function ($query) {
                    $query->where('estado_version', 'TEMP')
                        ->select('id', 'dependencia_id', 'version', 'estado_version', 'created_at')
                        ->orderBy('version', 'desc');
                }])
                ->select('id', 'nom_organico', 'cod_organico')
                ->get();

            if ($dependencias->isEmpty()) {
                return $this->successResponse([], 'No hay TRD pendientes por aprobar');
            }

            return $this->successResponse($dependencias, 'Dependencias pendientes obtenidas exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener dependencias pendientes', $e->getMessage(), 500);
        }
    }

    /**
     * Obtiene estadísticas de versiones por dependencia.
     *
     * @param  int  $dependenciaId  ID de la dependencia
     * @return JsonResponse Respuesta JSON con estadísticas
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Estadísticas obtenidas exitosamente",
     *   "data": {
     *     "total_versiones": 5,
     *     "versiones_activas": 1,
     *     "versiones_historicas": 3,
     *     "versiones_pendientes": 1
     *   }
     * }
     */
    public function estadisticas($dependenciaId)
    {
        try {
            $estadisticas = ClasificacionDocumentalTRDVersion::where('dependencia_id', $dependenciaId)
                ->selectRaw('estado_version, COUNT(*) as total')
                ->groupBy('estado_version')
                ->pluck('total', 'estado_version')
                ->toArray();

            $data = [
                'total_versiones' => array_sum($estadisticas),
                'versiones_activas' => $estadisticas['ACTIVO'] ?? 0,
                'versiones_historicas' => $estadisticas['HISTORICO'] ?? 0,
                'versiones_pendientes' => $estadisticas['TEMP'] ?? 0,
            ];

            return $this->successResponse($data, 'Estadísticas obtenidas exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener estadísticas', $e->getMessage(), 500);
        }
    }
}
