<?php

namespace App\Http\Controllers\VentanillaUnica\Pqrs;

use App\Helpers\MailConfigHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ventanilla\Pqrs\ListPqrsRequest;
use App\Http\Requests\Ventanilla\Pqrs\StorePqrsRequest;
use App\Http\Requests\Ventanilla\Pqrs\UpdatePqrsRequest;
use App\Http\Resources\VentanillaUnica\PqrsCollection;
use App\Http\Resources\VentanillaUnica\PqrsResource;
use App\Http\Traits\ApiResponseTrait;
use App\Mail\PqrsNotificacionEmail;
use App\Models\UsersActivityLog;
use App\Models\VentanillaUnica\Comunes\VentanillaPqrs;
use App\Models\VentanillaUnica\Pqrs\VentanillaPqrsOptimizedView;
use App\Models\VentanillaUnica\Recibidos\VentanillaRadicaHistorialNotificacion;
use App\Models\VentanillaUnica\Recibidos\VentanillaRadicaReciHistorialClasificacionDocumental;
use App\Services\OfiArchivo\VerificacionCierrePqrsService;
use App\Services\ReportesExportService;
use App\Services\VentanillaUnica\PqrsService;
use App\Traits\AuditViewTrait;
use App\Traits\VentanillaAuditTrait;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Controller VentanillaPqrsController — CRUD y operaciones PQRS
 *
 * Controlador principal del módulo PQRS. Maneja:
 * - CRUD completo con paginación y filtros
 * - Cambio de estados con transiciones válidas
 * - Prórrogas de vencimiento
 * - Actualización parcial de asunto, fechas, clasificación
 * - Eliminación masiva
 * - Impresión de rótulo
 * - Notificación por email
 * - Firma digital con flujo OTP (solicitar → validar → guardar)
 * - Anulación de PQRS
 * - Estadísticas y línea de tiempo
 * - Mis radicados (responsables del usuario)
 * - Gestión de estados disponibles
 * - Exportación de datos
 *
 * Permisos requeridos (prefijo 'Radicar -> PQRSF -> '):
 * - Listar: index, estadisticas, lineaTiempo, estadosDisponibles, transicionesEstado, misRadicados
 * - Crear: store
 * - Editar: update, cambiarEstado, aplicarProrroga, updateAsunto, updateFechas, updateClasificacion, bulkDestroy
 * - Mostrar: show, lineaTiempo
 * - Eliminar: destroy, bulkDestroy
 * - Imprimir Rotulo: imprimirRotulo
 * - Notificar Email: notificarEmail
 * - Firmar peticionario: solicitarOtpFirma, validarOtpFirma, guardarFirma
 * - Anular: anular
 *
 * @author Jhon Javer Lozano Arce
 *
 * @date 2026-08-20
 */
class VentanillaPqrsController extends Controller
{
    use ApiResponseTrait, AuditViewTrait, VentanillaAuditTrait;

    private const PERM = 'Radicar -> PQRSF -> ';

    protected ReportesExportService $exportService;

    public function __construct(
        private PqrsService $pqrsService,
        ReportesExportService $exportService
    ) {
        $this->exportService = $exportService;
        $this->middleware('can:'.self::PERM.'Listar')->only(['index', 'estadisticas', 'lineaTiempo', 'estadosDisponibles', 'transicionesEstado', 'misRadicados', 'export', 'catalogos']);
        $this->middleware('can:'.self::PERM.'Crear')->only(['store']);
        $this->middleware('can:'.self::PERM.'Editar')->only(['update', 'cambiarEstado', 'aplicarProrroga', 'bulkDestroy']);
        $this->middleware('can:'.self::PERM.'Mostrar')->only(['show', 'lineaTiempo']);
        $this->middleware('can:'.self::PERM.'Eliminar')->only(['destroy', 'bulkDestroy']);
        $this->middleware('can:'.self::PERM.'Actualizar asunto')->only(['updateAsunto']);
        $this->middleware('can:'.self::PERM.'Atualizar fechas de radicados')->only(['updateFechas']);
        $this->middleware('can:'.self::PERM.'Actualizar clasificacion de radicados')->only(['updateClasificacion']);
        $this->middleware('can:'.self::PERM.'Imprimir Rotulo')->only(['imprimirRotulo']);
        $this->middleware('can:'.self::PERM.'Notificar Email')->only(['notificarEmail']);
        $this->middleware('can:'.self::PERM.'Firmar peticionario')->only(['solicitarOtpFirma', 'validarOtpFirma', 'guardarFirma']);
        $this->middleware('can:'.self::PERM.'Anular')->only(['solicitarAnulacion', 'procesarAnulacion', 'listarPendientesAnulacion']);
    }

    public function index(ListPqrsRequest $request): JsonResponse
    {
        try {
            // Toda PQRS nace de un radicado recibido; el filtro descarta huérfanas.
            $query = VentanillaPqrsOptimizedView::query()
                ->conPermisoJerarquico(auth()->user())
                ->whereNotNull('ventanilla_radica_reci_id');

            // Apply additional filters using view model scopes
            $query->search($request->search)
                ->tipoPqrs($request->tipo_pqrs_id)
                ->estadoTramite($request->estado_tramite)
                ->prioridad($request->prioridad)
                ->clasificacionDocumental($request->clasificacion_id)
                ->tercero($request->gestion_tercero_id)
                ->fechaEntre($request->fecha_desde, $request->fecha_hasta)
                ->ordenadoPorFecha();

            $perPage = $request->get('per_page', 15);
            $pqrs = $query->paginate($perPage);

            // Hydrate full PQRS models for the returned page IDs to get relationships
            $ids = $pqrs->getCollection()->pluck('id')->toArray();
            $pqrsCompletos = VentanillaPqrs::whereIn('id', $ids)
                ->with([
                    'radicado.tercero',
                    'radicado.clasificacionDocumental',
                    'radicado.responsables.userCargo.user',
                    'radicado.responsables.userCargo.cargo',
                    'tercero',
                    'tipoPqrs',
                    'clasificacionDocumental',
                ])
                ->get()
                ->keyBy('id');

            $pqrs->getCollection()->transform(function ($item) use ($pqrsCompletos) {
                $pqrsCompleto = $pqrsCompletos->get($item->id);
                if ($pqrsCompleto) {
                    $item->dias_habiles_restantes = $pqrsCompleto->getDiasHabilesRestantes();
                    $item->estado_color = $pqrsCompleto->getEstadoColor();
                    $item->radicado = $pqrsCompleto->radicado;
                    if ($item->radicado) {
                        $item->radicado->dependencia_custodio_id = $pqrsCompleto->radicado->getDependenciaCustodioId();
                    }
                    $item->tercero = $pqrsCompleto->tercero;
                    $item->tipoPqrs = $pqrsCompleto->tipoPqrs;
                    $item->clasificacionDocumental = $pqrsCompleto->clasificacionDocumental;
                    $this->reservarIdentidadEnListado($item, $pqrsCompleto);
                }

                return $item;
            });

            return $this->successResponse($pqrs, 'Listado de PQRS obtenido exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el listado de PQRS', $e->getMessage(), 500);
        }
    }

    /**
     * Exporta el listado de PQRS en el formato solicitado.
     */
    public function export(Request $request)
    {
        $request->validate([
            'format' => 'required|in:excel,pdf,csv',
        ], [
            'format.required' => 'El formato de exportación es obligatorio.',
            'format.in' => 'El formato debe ser excel, pdf o csv.',
        ]);

        $query = VentanillaPqrs::conPermisoJerarquico($request->user())->with([
            'radicado',
            'tercero',
            'tipoPqrs',
            'clasificacionDocumental',
        ])->whereNotNull('ventanilla_radica_reci_id');

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->whereHas('radicado', function ($q) use ($request) {
                    $q->where('num_radicado', 'like', "%{$request->search}%")
                        ->orWhere('asunto', 'like', "%{$request->search}%");
                })->orWhere(function ($q) use ($request) {
                    $q->where(function ($q) use ($request) {
                        $q->where('nom_afectado', 'like', "%{$request->search}%")
                            ->orWhere('num_docu_afectado', 'like', "%{$request->search}%");
                    });
                    VentanillaPqrs::restringirBusquedaIdentidad($q, $request->user());
                });
            });
        }

        if ($request->filled('tipo_pqrs_id')) {
            $query->where('tipo_pqrs_id', $request->tipo_pqrs_id);
        }

        if ($request->filled('estado_tramite')) {
            $query->where('estado_tramite', $request->estado_tramite);
        }

        if ($request->filled('prioridad')) {
            $query->where('prioridad', $request->prioridad);
        }

        if ($request->filled('clasificacion_id')) {
            $query->where('clasificacion_documental_trd_id', $request->clasificacion_id);
        }

        if ($request->filled('gestion_tercero_id')) {
            $query->where('gestion_tercero_id', $request->gestion_tercero_id);
        }

        if ($request->filled('fecha_desde') && $request->filled('fecha_hasta')) {
            $query->whereBetween('fecha_vencimiento', [$request->fecha_desde, $request->fecha_hasta]);
        }

        $this->exportService->validarVolumen($query, $request->format);
        $pqrsList = $query->latest()->get();

        $datos = $pqrsList->map(function ($p) use ($request) {
            $ocultar = $p->ocultaIdentidadPara($request->user());

            return [
                'id' => $p->id,
                'num_radicado' => $p->radicado?->num_radicado ?? '',
                'tipo_pqrs' => $p->tipoPqrs?->nombre ?? '',
                'estado_tramite' => $p->estado_tramite ?? '',
                'prioridad' => $p->prioridad ?? '',
                'nom_afectado' => $ocultar ? $p->etiquetaIdentidadReservada() : ($p->nom_afectado ?? ''),
                'num_docu_afectado' => $ocultar ? '' : ($p->num_docu_afectado ?? ''),
                'fecha_vencimiento' => $p->fecha_vencimiento?->format('Y-m-d') ?? '',
                'clasificacion' => $p->clasificacionDocumental?->nom ?? '',
                'created_at' => $p->created_at,
            ];
        })->toArray();

        $data = [
            'titulo' => 'PQRS',
            'datos' => $datos,
        ];

        $nombre = 'pqrs';

        return match ($request->format) {
            'excel' => $this->downloadExcel($data, $nombre),
            'pdf' => $this->downloadPDF($data, $nombre),
            'csv' => $this->exportService->exportarCSV($data, $nombre),
        };
    }

    protected function downloadExcel(array $data, string $nombre)
    {
        $path = $this->exportService->exportarExcel($data, $nombre);

        return response()->download($path, $nombre.'.xlsx')->deleteFileAfterSend(true);
    }

    protected function downloadPDF(array $data, string $nombre)
    {
        $path = $this->exportService->exportarPDF($data, $nombre);

        return response()->download($path, $nombre.'.pdf')->deleteFileAfterSend(true);
    }

    public function store(StorePqrsRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            if (! empty($validated['ventanilla_radica_reci_id'])) {
                $pqrs = $this->pqrsService->crearDesdeRadicado(
                    $validated['ventanilla_radica_reci_id'],
                    $validated
                );
            } else {
                $pqrs = $this->pqrsService->crearIndependiente($validated);
            }

            $this->auditVentanilla($pqrs, 'created', $pqrs->radicado?->num_radicado ?? 'PQRS #'.$pqrs->id);

            return $this->successResponse(
                new PqrsResource($pqrs),
                'PQRS creada exitosamente. Vence: '.$pqrs->fecha_vencimiento->format('Y-m-d'),
                201
            );
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }
            \Log::error('ERROR PQRS Store', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'request_data' => $request->except(['password', 'token']),
            ]);

            return $this->errorResponse('Error al crear la PQRS', $e->getMessage(), 500);
        }
    }

    public function show(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::withTrashed()->with([
                'radicado.tercero',
                'radicado.clasificacionDocumental',
                'radicado.archivos',
                'radicado.responsables.userCargo.user',
                'radicado.responsables.userCargo.cargo',
                'tercero',
                'tipoPqrs',
                'clasificacionDocumental',
                'divisionPoliticaAfectado',
            ])->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $pqrs->dias_habiles_restantes = $pqrs->getDiasHabilesRestantes();

            return $this->successResponse(new PqrsResource($pqrs), 'Detalle de PQRS');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener la PQRS', $e->getMessage(), 500);
        }
    }

    public function update(UpdatePqrsRequest $request, int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $validated = $request->validated();

            if ($pqrs->es_anonimo && array_key_exists('es_anonimo', $validated) && ! $validated['es_anonimo']
                && ! VentanillaPqrs::puedeVerIdentidadReservada($request->user())) {
                return $this->warningResponse('Solo quien puede ver identidades reservadas puede quitar la reserva de identidad');
            }

            $pqrs->update($validated);

            $pqrs->load(['radicado', 'tercero', 'tipoPqrs', 'clasificacionDocumental']);

            $this->auditVentanilla($pqrs, 'updated', $pqrs->radicado?->num_radicado ?? $pqrs->id);

            return $this->successResponse(new PqrsResource($pqrs), 'PQRS actualizada exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar la PQRS', $e->getMessage(), 500);
        }
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $numRadicado = $pqrs->radicado?->num_radicado ?? $pqrs->id;

            $pqrs->delete();

            $this->auditVentanilla($pqrs, 'deleted', $numRadicado);

            return $this->successResponse(null, 'PQRS eliminada exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al eliminar la PQRS', $e->getMessage(), 500);
        }
    }

    public function cambiarEstado(Request $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validate([
                'estado_tramite' => 'required|in:Pendiente,En Tramite,Respondida,Vencida',
                'fecha_respuesta' => 'nullable|date',
            ], [
                'estado_tramite.required' => 'El estado del trámite es obligatorio.',
                'estado_tramite.in' => 'El estado del trámite debe ser Pendiente, En Trámite, Respondida o Vencida.',
                'fecha_respuesta.date' => 'La fecha de respuesta debe ser una fecha válida.',
            ]);

            $pqrs = $this->pqrsService->cambiarEstado($id, $validated['estado_tramite'], $validated['fecha_respuesta'] ?? null);

            // Diseño de expedientes §6.2 [A.4.2.10]: avisa, sin bloquear, lo que falta archivar
            $archivo = $validated['estado_tramite'] === 'Respondida' ? app(VerificacionCierrePqrsService::class)->para($pqrs) : null;

            $this->auditVentanilla($pqrs, 'change_status', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'estado' => $validated['estado_tramite'],
            ] + ($archivo ? ['archivo_completo' => $archivo['completo']] : []));

            $mensaje = 'Estado actualizado a: '.$validated['estado_tramite'];
            if ($archivo && ! $archivo['completo']) {
                $mensaje .= '. Pendiente de archivo: '.implode(' ', $archivo['faltantes']);
            }

            return $this->successResponse(new PqrsResource($pqrs), $mensaje);
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse('PQRS no encontrada', null, 404);
        } catch (\DomainException $e) {
            return $this->warningResponse($e->getMessage());
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al cambiar el estado', $e->getMessage(), 500);
        }
    }

    public function aplicarProrroga(int $id): JsonResponse
    {
        try {
            $pqrs = $this->pqrsService->aplicarProrroga($id);

            $this->auditVentanilla($pqrs, 'updated', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'prorroga' => true,
            ]);

            return $this->successResponse(
                new PqrsResource($pqrs),
                'Prórroga aplicada. Nuevo vencimiento: '.$pqrs->fecha_vencimiento->format('Y-m-d')
            );
        } catch (ModelNotFoundException $e) {
            return $this->notFoundResponse('PQRS no encontrada');
        } catch (\DomainException $e) {
            return $this->warningResponse($e->getMessage());
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al aplicar la prórroga', $e->getMessage());
        }
    }

    public function estadisticas(): JsonResponse
    {
        try {
            $estadisticas = $this->pqrsService->getEstadisticas();

            return $this->successResponse($estadisticas, 'Estadísticas de PQRS');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener las estadísticas', $e->getMessage(), 500);
        }
    }

    public function lineaTiempo(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::withTrashed()->with([
                'radicado',
                'radicado.usuarioCreaRadicado',
                'radicado.usuarioSubio',
                'radicado.responsables.userCargo.user',
                'radicado.responsables.userCargo.cargo',
                'radicado.archivos.usuarioSubido',
                'tercero',
                'tipoPqrs',
            ])->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $eventos = [];

            // ── 1. Eventos del radicado recibido asociado ──
            $radicado = $pqrs->radicado;
            if ($radicado) {
                // Radicado creado
                $eventos[] = [
                    'fecha' => $radicado->created_at->toIso8601String(),
                    'tipo' => 'radicado_creado',
                    'titulo' => 'Radicado creado',
                    'descripcion' => 'Se creó el radicado '.$radicado->num_radicado,
                    'datos' => [
                        'num_radicado' => $radicado->num_radicado,
                        'radicado_id' => $radicado->id,
                    ],
                ];

                // Archivo digital subido
                if (! empty($radicado->archivo_digital)) {
                    $eventos[] = [
                        'fecha' => $radicado->updated_at->toIso8601String(),
                        'tipo' => 'archivo_digital_subido',
                        'titulo' => 'Archivo digital subido',
                        'descripcion' => 'Se cargó el archivo digital principal: '.basename($radicado->archivo_digital),
                        'usuario' => $radicado->usuarioSubio ? $radicado->usuarioSubio->getInfoUsuario() : null,
                        'datos' => [
                            'archivo_nombre' => basename($radicado->archivo_digital),
                            'extension' => pathinfo($radicado->archivo_digital, PATHINFO_EXTENSION),
                        ],
                    ];
                }

                // Responsables asignados
                foreach ($radicado->responsables as $responsable) {
                    $user = $responsable->userCargo && $responsable->userCargo->user
                        ? $responsable->userCargo->user->getInfoUsuario()
                        : null;
                    $cargoRel = $responsable->userCargo?->cargo;
                    $cargo = (isset($cargoRel) && is_object($cargoRel)) ? $cargoRel : null;
                    $eventos[] = [
                        'fecha' => $responsable->created_at->toIso8601String(),
                        'tipo' => 'responsable_asignado',
                        'titulo' => 'Responsable asignado',
                        'descripcion' => $cargo
                            ? 'Se asignó como responsable'.($responsable->custodio ? ' (custodio)' : '').': '.$cargo->nom_organico
                            : 'Se asignó un responsable',
                        'usuario' => $user,
                        'datos' => [
                            'responsable_id' => $responsable->id,
                        ],
                    ];
                }

                // Archivos adjuntos subidos
                foreach ($radicado->archivos as $archivo) {
                    $eventos[] = [
                        'fecha' => $archivo->created_at->toIso8601String(),
                        'tipo' => 'adjunto_subido',
                        'titulo' => 'Archivo adjunto subido',
                        'descripcion' => 'Se subió el archivo: '.$archivo->nom_origi,
                        'usuario' => $archivo->usuarioSubido ? $archivo->usuarioSubido->getInfoUsuario() : null,
                        'datos' => [
                            'nombre' => $archivo->nom_origi,
                            'tipo' => $archivo->archivo_tipo,
                        ],
                    ];
                }
            }

            // ── 2. Eventos propios del PQRS ──
            $eventos[] = [
                'fecha' => $pqrs->created_at->toIso8601String(),
                'tipo' => 'pqrs_creada',
                'titulo' => 'PQRS creada',
                'descripcion' => 'Se creó la PQRS tipo '.($pqrs->tipoPqrs?->nombre ?? 'desconocido'),
                'datos' => [
                    'id' => $pqrs->id,
                    'estado_tramite' => $pqrs->estado_tramite,
                    'prioridad' => $pqrs->prioridad,
                    'fecha_vencimiento' => $pqrs->fecha_vencimiento?->format('Y-m-d'),
                ],
            ];

            // ── 3. Eventos desde log de actividad (UsersActivityLog) ──
            $activityLogs = UsersActivityLog::where('module', 'VentanillaUnica')
                ->where('entity_type', VentanillaPqrs::class)
                ->where('entity_id', $pqrs->id)
                ->orderBy('created_at', 'desc')
                ->get();

            foreach ($activityLogs as $log) {
                $tipo = $log->action;
                $usuario = $log->user ? $log->user->getInfoUsuario() : null;
                $nuevos = $log->new_values ?? [];
                $anteriores = $log->old_values ?? [];

                switch ($log->action) {
                    case 'update':
                        // Detectar qué campo cambió
                        if (isset($nuevos['campo'])) {
                            $campo = $nuevos['campo'];
                            switch ($campo) {
                                case 'asunto':
                                    $eventos[] = [
                                        'fecha' => $log->created_at->toIso8601String(),
                                        'tipo' => 'asunto_editado',
                                        'titulo' => 'Asunto editado',
                                        'descripcion' => 'Se actualizó el asunto del radicado',
                                        'usuario' => $usuario,
                                        'datos' => ['nuevo_asunto' => $nuevos['asunto'] ?? $anteriores['asunto'] ?? ''],
                                    ];
                                    break;
                                case 'fechor_tramite':
                                    $eventos[] = [
                                        'fecha' => $log->created_at->toIso8601String(),
                                        'tipo' => 'fechas_editadas',
                                        'titulo' => 'Fechas editadas',
                                        'descripcion' => 'Se actualizó la fecha de trámite y se recalculó el vencimiento',
                                        'usuario' => $usuario,
                                        'datos' => [
                                            'nueva_fecha' => $nuevos['fechor_tramite'] ?? '',
                                            'nueva_fecha_vencimiento' => $nuevos['fecha_vencimiento'] ?? '',
                                        ],
                                    ];
                                    break;
                                case 'clasificacion_documental_trd_id':
                                    $eventos[] = [
                                        'fecha' => $log->created_at->toIso8601String(),
                                        'tipo' => 'clasificacion_editada',
                                        'titulo' => 'Clasificación editada',
                                        'descripcion' => 'Se cambió la clasificación documental',
                                        'usuario' => $usuario,
                                        'datos' => [
                                            'anterior_id' => $anteriores['clasificacion_documental_trd_id'] ?? '',
                                            'nueva_id' => $nuevos['clasificacion_documental_trd_id'] ?? '',
                                        ],
                                    ];
                                    break;
                                case 'estado_tramite':
                                    $eventos[] = [
                                        'fecha' => $log->created_at->toIso8601String(),
                                        'tipo' => 'estado_cambiado',
                                        'titulo' => 'Estado de trámite cambiado',
                                        'descripcion' => "Estado cambiado a: {$nuevos['estado_tramite']}",
                                        'usuario' => $usuario,
                                        'datos' => [
                                            'estado_anterior' => $anteriores['estado_tramite'] ?? '',
                                            'estado_nuevo' => $nuevos['estado_tramite'] ?? '',
                                        ],
                                    ];
                                    break;
                                default:
                                    $eventos[] = [
                                        'fecha' => $log->created_at->toIso8601String(),
                                        'tipo' => 'pqrs_actualizada',
                                        'titulo' => 'PQRS actualizada',
                                        'descripcion' => $log->description ?? 'Se actualizó la PQRS',
                                        'usuario' => $usuario,
                                        'datos' => ['campo' => $campo],
                                    ];
                            }
                        } else {
                            $eventos[] = [
                                'fecha' => $log->created_at->toIso8601String(),
                                'tipo' => 'pqrs_actualizada',
                                'titulo' => 'PQRS actualizada',
                                'descripcion' => $log->description ?? 'Se actualizó la PQRS',
                                'usuario' => $usuario,
                                'datos' => $nuevos,
                            ];
                        }
                        break;

                    case 'change_status':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'estado_cambiado',
                            'titulo' => 'Estado de trámite cambiado',
                            'descripcion' => 'Se cambió el estado de trámite',
                            'usuario' => $usuario,
                            'datos' => [
                                'estado_anterior' => $anteriores['estado_tramite'] ?? '',
                                'estado_nuevo' => $nuevos['estado_tramite'] ?? '',
                            ],
                        ];
                        break;

                    case 'created':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'pqrs_creada',
                            'titulo' => 'PQRS creada',
                            'descripcion' => $log->description ?? 'PQRS creada',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                        break;

                    case 'deleted':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'pqrs_eliminada',
                            'titulo' => 'PQRS eliminada (borrado lógico)',
                            'descripcion' => $log->description ?? 'PQRS eliminada',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                        break;

                    case 'signed':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'firma_guardada',
                            'titulo' => 'Firma electrónica guardada',
                            'descripcion' => 'Se guardó la firma digital de la PQRS',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                        break;

                    case 'notified':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'notificacion_enviada',
                            'titulo' => 'Notificación enviada',
                            'descripcion' => "Notificación enviada ({$nuevos['modo']}): {$nuevos['total_enviados']} destinatarios",
                            'usuario' => $usuario,
                            'datos' => [
                                'modo' => $nuevos['modo'] ?? '',
                                'total_enviados' => $nuevos['total_enviados'] ?? 0,
                            ],
                        ];
                        break;

                    case 'aprobar':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'anulacion_aprobada',
                            'titulo' => 'Anulación aprobada',
                            'descripcion' => 'Se aprobó la solicitud de anulación de la PQRS',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                        break;

                    case 'rechazar':
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => 'anulacion_rechazada',
                            'titulo' => 'Anulación rechazada',
                            'descripcion' => 'Se rechazó la solicitud de anulación de la PQRS',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                        break;

                    default:
                        $eventos[] = [
                            'fecha' => $log->created_at->toIso8601String(),
                            'tipo' => $log->action,
                            'titulo' => ucfirst($log->action),
                            'descripcion' => $log->description ?? '',
                            'usuario' => $usuario,
                            'datos' => $nuevos,
                        ];
                }
            }

            // ── 4. Eventos de firma (estado_firma, fecha_firma) ──
            if ($pqrs->estado_firma === 'firmada' && $pqrs->fecha_firma) {
                $eventos[] = [
                    'fecha' => $pqrs->fecha_firma->toIso8601String(),
                    'tipo' => 'firma_completada',
                    'titulo' => 'PQRS firmada electrónicamente',
                    'descripcion' => 'Se completó la firma digital de la PQRS',
                    'datos' => [
                        'firmado_en_representacion' => $pqrs->firmado_en_representacion,
                        'nombre_representado' => $pqrs->nombre_representado,
                    ],
                ];
            } elseif ($pqrs->estado_firma === 'pendiente_otp') {
                $eventos[] = [
                    'fecha' => $pqrs->updated_at->toIso8601String(),
                    'tipo' => 'otp_solicitado',
                    'titulo' => 'OTP para firma solicitado',
                    'descripcion' => 'Se solicitó código OTP para firma electrónica',
                    'datos' => [],
                ];
            }

            // ── 5. Eventos de anulación (si aplica) ──
            if ($pqrs->deleted_at) {
                $eventos[] = [
                    'fecha' => $pqrs->deleted_at->toIso8601String(),
                    'tipo' => 'pqrs_anulada',
                    'titulo' => 'PQRS anulada',
                    'descripcion' => 'La PQRS fue anulada (borrado lógico)',
                    'datos' => [],
                ];
            }

            // ── 6. Prórroga ──
            if ($pqrs->tiene_prorroga) {
                $eventos[] = [
                    'fecha' => $pqrs->updated_at->toIso8601String(),
                    'tipo' => 'prorroga_aplicada',
                    'titulo' => 'Prórroga aplicada',
                    'descripcion' => 'Se extendió la fecha de vencimiento',
                    'datos' => [
                        'nueva_fecha_vencimiento' => $pqrs->fecha_vencimiento?->format('Y-m-d'),
                    ],
                ];
            }

            // ── 7. Respuesta ──
            if ($pqrs->estado_tramite === 'Respondida' && $pqrs->fecha_respuesta) {
                $eventos[] = [
                    'fecha' => $pqrs->fecha_respuesta->toIso8601String(),
                    'tipo' => 'pqrs_respondida',
                    'titulo' => 'PQRS respondida',
                    'descripcion' => 'Se registró respuesta a la PQRS',
                    'datos' => [
                        'fecha_respuesta' => $pqrs->fecha_respuesta->format('Y-m-d H:i:s'),
                    ],
                ];
            }

            // ── 8. Historial de clasificación documental (desde tabla dedicada) ──
            $historialClasif = VentanillaRadicaReciHistorialClasificacionDocumental::where('radica_reci_id', $pqrs->ventanilla_radica_reci_id)
                ->with(['clasificacionAnterior', 'clasificacionNueva', 'usuario'])
                ->orderBy('created_at', 'desc')
                ->get();

            foreach ($historialClasif as $h) {
                $eventos[] = [
                    'fecha' => $h->created_at->toIso8601String(),
                    'tipo' => 'clasificacion_cambiada',
                    'titulo' => 'Clasificación documental cambiada',
                    'descripcion' => 'De: '.($h->clasificacionAnterior?->getNombreCompleto() ?? 'N/A').' → '.($h->clasificacionNueva?->getNombreCompleto() ?? 'N/A'),
                    'usuario' => $h->usuario ? $h->usuario->getInfoUsuario() : null,
                    'datos' => [
                        'motivo' => $h->motivo,
                        'anterior_id' => $h->clasificacion_anterior_id,
                        'nueva_id' => $h->clasificacion_nueva_id,
                    ],
                ];
            }

            // ── 9. Historial de notificaciones (desde tabla dedicada) ──
            $historialNotif = VentanillaRadicaHistorialNotificacion::where('radicado_id', $pqrs->ventanilla_radica_reci_id)
                ->with('usuario')
                ->orderBy('created_at', 'desc')
                ->get();

            foreach ($historialNotif as $n) {
                $eventos[] = [
                    'fecha' => $n->created_at->toIso8601String(),
                    'tipo' => 'notificacion_enviada',
                    'titulo' => 'Notificación enviada',
                    'descripcion' => "Notificación ({$n->tipo}) enviada a {$n->total_enviados} destinatario(s)",
                    'usuario' => $n->usuario ? $n->usuario->getInfoUsuario() : null,
                    'datos' => [
                        'modo' => $n->tipo,
                        'total_enviados' => $n->total_enviados,
                        'destinatarios' => $n->destinatarios,
                    ],
                ];
            }

            // ── Ordenar por fecha descendente ──
            usort($eventos, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));

            return $this->successResponse([
                'pqrs' => [
                    'id' => $pqrs->id,
                    'num_radicado' => $pqrs->radicado?->num_radicado,
                    'tipo_pqrs' => $pqrs->tipoPqrs?->nombre,
                    'estado_tramite' => $pqrs->estado_tramite,
                    'created_at' => $pqrs->created_at->toIso8601String(),
                ],
                'total_eventos' => count($eventos),
                'eventos' => $eventos,
            ], 'Línea de tiempo de PQRS');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener la línea de tiempo', $e->getMessage(), 500);
        }
    }

    public function updateAsunto(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'asunto' => 'nullable|string|max:255',
                'detalle_solicitud' => 'nullable|string|max:3000',
            ], [
                'asunto.string' => 'El asunto del radicado debe ser un texto válido.',
                'asunto.max' => 'El asunto del radicado no puede exceder los 255 caracteres.',
                'detalle_solicitud.string' => 'El detalle de la solicitud debe ser un texto válido.',
                'detalle_solicitud.max' => 'El detalle de la solicitud no puede exceder los 3000 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $updates = [];
            if ($request->filled('detalle_solicitud')) {
                $updates['detalle_solicitud'] = $request->detalle_solicitud;
            }
            if ($updates) {
                $pqrs->update($updates);
            }

            if ($pqrs->radicado && $request->filled('asunto')) {
                $pqrs->radicado->update(['asunto' => $request->asunto]);
            }

            $this->auditVentanilla($pqrs, 'updated', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'campo' => 'asunto',
            ]);

            return $this->successResponse(new PqrsResource($pqrs), 'Detalle de solicitud actualizado exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar el detalle', $e->getMessage(), 500);
        }
    }

    public function updateFechas(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'fechor_tramite' => 'required|date',
            ], [
                'fechor_tramite.required' => 'La fecha de trámite es obligatoria.',
                'fechor_tramite.date' => 'La fecha de trámite debe ser una fecha válida.',
            ]);

            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $pqrs->update([
                'fechor_tramite' => $request->fechor_tramite,
                'fecha_vencimiento' => $pqrs->calcularFechaVencimiento(),
            ]);

            $this->auditVentanilla($pqrs, 'updated', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'campo' => 'fechor_tramite',
            ]);

            return $this->successResponse(new PqrsResource($pqrs), 'Fechas actualizadas exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar las fechas', $e->getMessage(), 500);
        }
    }

    public function updateClasificacion(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'clasificacion_documental_trd_id' => 'required|exists:clasificacion_documental_trd,id',
                'motivo' => 'nullable|string|max:500',
            ], [
                'clasificacion_documental_trd_id.required' => 'La clasificación documental es obligatoria.',
                'clasificacion_documental_trd_id.exists' => 'La clasificación documental seleccionada no existe.',
                'motivo.string' => 'El motivo debe ser un texto válido.',
                'motivo.max' => 'El motivo no puede exceder los 500 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $clasificacionAnteriorId = $pqrs->clasificacion_documental_trd_id;
            $clasificacionNuevaId = $request->clasificacion_documental_trd_id;

            $pqrs->update(['clasificacion_documental_trd_id' => $clasificacionNuevaId]);

            // Registrar en historial de clasificación del radicado (fuente única)
            VentanillaRadicaReciHistorialClasificacionDocumental::create([
                'radica_reci_id' => $pqrs->ventanilla_radica_reci_id,
                'clasificacion_anterior_id' => $clasificacionAnteriorId,
                'clasificacion_nueva_id' => $clasificacionNuevaId,
                'motivo' => $request->motivo,
                'user_id' => auth()->id(),
            ]);

            $pqrs->load('clasificacionDocumental');

            $this->auditVentanilla($pqrs, 'updated', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'campo' => 'clasificacion_documental_trd_id',
                'clasificacion_anterior_id' => $clasificacionAnteriorId,
                'clasificacion_nueva_id' => $clasificacionNuevaId,
            ]);

            return $this->successResponse(new PqrsResource($pqrs), 'Clasificación actualizada exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar la clasificación', $e->getMessage(), 500);
        }
    }

    public function imprimirRotulo(int $id): Response|JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::withTrashed()->with(['radicado.tercero', 'tipoPqrs'])->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $radicado = $pqrs->radicado;
            $ocultar = $pqrs->ocultaIdentidadPara(auth()->user());

            $data = [
                'entidad' => config('app.name', 'Entidad'),
                'nit' => config('app.nit', 'N/A'),
                'fecha' => now()->format('Y-m-d'),
                'hora' => now()->format('H:i:s'),
                'radicado' => [
                    'num_radicado' => $radicado?->num_radicado ?? 'N/A',
                    'fec_radi' => $radicado?->fec_radi ?? now()->format('Y-m-d'),
                    'hor_radi' => $radicado?->hor_radi ?? now()->format('H:i:s'),
                    'tercero' => [
                        'nom_razo_soci' => $ocultar ? $pqrs->etiquetaIdentidadReservada() : ($radicado?->tercero?->nom_razo_soci ?? $pqrs->nom_afectado ?? 'N/A'),
                        'num_identific' => $ocultar ? 'N/A' : ($radicado?->tercero?->num_identific ?? $pqrs->num_docu_afectado ?? 'N/A'),
                    ],
                    'num_folios' => $radicado?->num_folios ?? '0',
                    'num_anexos' => $radicado?->num_anexos ?? '0',
                    'codigo_verificacion' => $radicado?->codigo_verificacion ?? $pqrs->id,
                ],
            ];

            $pdf = Pdf::loadView('pdf.rotulo', $data);
            $pdf->setPaper([0, 0, 280, 420], 'portrait');

            return $pdf->stream('rotulo-'.($radicado?->num_radicado ?? $pqrs->id).'.pdf');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al generar el rótulo', $e->getMessage(), 500);
        }
    }

    public function notificarEmail(Request $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validate([
                'modo' => 'required|string|in:todos,responsables,remitente',
                'asunto' => 'nullable|string|max:500',
                'mensaje' => 'nullable|string',
            ], [
                'modo.required' => 'El modo de notificación es obligatorio.',
                'modo.in' => 'El modo debe ser todos, responsables o remitente.',
                'asunto.string' => 'El asunto del correo debe ser un texto válido.',
                'asunto.max' => 'El asunto del correo no puede exceder los 500 caracteres.',
                'mensaje.string' => 'El mensaje del correo debe ser un texto válido.',
            ]);

            // El asunto y el cuerpo del correo los genera la plantilla del
            // Mailable; si la UI envía asunto/mensaje se usan como
            // personalización opcional sobre la plantilla.

            $pqrs = VentanillaPqrs::withTrashed()->with(['radicado.tercero', 'tipoPqrs', 'radicado.responsables.userCargo.user'])->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            // Destinatarios según el modo seleccionado en el modal.
            // Los responsables viven en el radicado recibido asociado.
            $emails = [];

            if (in_array($validated['modo'], ['todos', 'responsables'], true)) {
                foreach ($pqrs->radicado?->responsables ?? [] as $resp) {
                    if ($resp->userCargo && $resp->userCargo->user && $resp->userCargo->user->email) {
                        $emails[] = $resp->userCargo->user->email;
                    }
                }
            }

            if (in_array($validated['modo'], ['todos', 'remitente'], true)) {
                $emailRemitente = $pqrs->radicado?->tercero?->email;

                if ($emailRemitente) {
                    $emails[] = $emailRemitente;
                }
            }

            $emails = array_values(array_unique(array_filter($emails)));

            if (empty($emails)) {
                return $this->errorResponse('No hay destinatarios válidos para enviar la notificación', null, 422);
            }

            // Configurar SMTP desde config_varias (paridad con recibidos/enviados/internos)
            MailConfigHelper::configureFromConfigVarias();
            if (! MailConfigHelper::isConfigured()) {
                Log::warning('SMTP no configurado', ['pqrs_id' => $id]);

                return $this->errorResponse('No se pudo enviar el correo. Verifique la configuración SMTP en Otras configuraciones → Correo.', null, 500);
            }

            // Enviar email a todos los destinatarios usando Mailable
            Mail::to($emails)
                ->send(new PqrsNotificacionEmail($pqrs, $validated['mensaje'] ?? '', $validated['asunto'] ?? null));

            // Registrar en historial de notificaciones del radicado (fuente única)
            VentanillaRadicaHistorialNotificacion::create([
                'radicado_id' => $pqrs->ventanilla_radica_reci_id,
                'tipo' => $validated['modo'],
                'destinatarios' => $emails,
                'total_enviados' => count($emails),
                'user_id' => auth()->id(),
            ]);

            $this->auditVentanilla($pqrs, 'notified', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'modo' => $validated['modo'],
                'total_enviados' => count($emails),
            ]);

            return $this->successResponse(['total_enviados' => count($emails)], 'Notificación enviada exitosamente a '.count($emails).' destinatario(s)');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }
            Log::error('Error notificarEmail PQRS', ['pqrs_id' => $id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Error al enviar la notificación', $e->getMessage(), 500);
        }
    }

    /**
     * Solicita un código OTP para firmar una PQRS electrónicamente.
     */
    public function solicitarOtpFirma(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            if ($pqrs->estado_firma === 'firmada') {
                return $this->errorResponse('Esta PQRS ya ha sido firmada', null, 422);
            }

            $user = Auth::user();

            $this->pqrsService->solicitarOtpFirma($user, $pqrs);

            return $this->successResponse(null, 'Código OTP enviado al correo del usuario');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al solicitar el OTP', $e->getMessage(), 500);
        }
    }

    /**
     * Valida el código OTP para firmar una PQRS.
     */
    public function validarOtpFirma(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'otp' => 'required|string|size:6',
            ], [
                'otp.required' => 'El código OTP es obligatorio.',
                'otp.string' => 'El código OTP debe ser un texto válido.',
                'otp.size' => 'El código OTP debe tener exactamente 6 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $user = Auth::user();

            $valido = $this->pqrsService->validarOtpFirma($user, $request->otp, $pqrs);

            if (! $valido) {
                return $this->errorResponse('Código OTP inválido o expirado', null, 403);
            }

            return $this->successResponse(['valido' => true], 'OTP validado correctamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al validar el OTP', $e->getMessage(), 500);
        }
    }

    /**
     * Guarda la firma electrónica de una PQRS.
     */
    public function guardarFirma(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'firma_digital' => 'required|string',
                'firmado_en_representacion' => 'nullable|boolean',
                'nombre_representado' => 'nullable|string|max:255',
            ], [
                'firma_digital.required' => 'La firma digital es obligatoria.',
                'firma_digital.string' => 'La firma digital debe ser un texto válido.',
                'firmado_en_representacion.boolean' => 'El campo de representación debe ser verdadero o falso.',
                'nombre_representado.string' => 'El nombre del representado debe ser un texto válido.',
                'nombre_representado.max' => 'El nombre del representado no puede exceder los 255 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            if ($pqrs->estado_firma === 'firmada') {
                return $this->warningResponse('Esta PQRS ya ha sido firmada');
            }

            $user = Auth::user();

            // M06-05: la firma exige un OTP validado por el mismo usuario para esta PQRS
            if (! $this->pqrsService->consumirValidacionFirma($pqrs, $user)) {
                return $this->errorResponse('Debe validar el código OTP antes de firmar', null, 403);
            }

            try {
                $pqrs = $this->pqrsService->guardarFirma($pqrs, $request->all(), $user);
            } catch (\DomainException $e) {
                // Otra solicitud la firmó entre la validación y el bloqueo
                return $this->warningResponse($e->getMessage());
            }

            $this->auditVentanilla($pqrs, 'signed', $pqrs->radicado?->num_radicado ?? $pqrs->id);

            return $this->successResponse(new PqrsResource($pqrs), 'PQRS firmada electrónicamente con éxito');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al guardar la firma', $e->getMessage(), 500);
        }
    }

    /**
     * Anula una PQRS con motivo.
     */
    /**
     * Solicita la anulación de una PQRS.
     */
    public function solicitarAnulacion(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'motivo' => 'required|string|max:1000',
            ], [
                'motivo.required' => 'El motivo de anulación es obligatorio.',
                'motivo.string' => 'El motivo debe ser un texto válido.',
                'motivo.max' => 'El motivo no puede exceder los 1000 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::withTrashed()->where('ventanilla_radica_reci_id', $id)->first();

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada para este radicado', null, 404);
            }

            $pqrs = $this->pqrsService->solicitarAnulacion($pqrs, $request->motivo);

            $this->auditVentanilla($pqrs, 'solicitar_anulacion', $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'motivo' => $request->motivo,
            ]);

            return $this->successResponse(new PqrsResource($pqrs), 'Solicitud de anulación creada exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al solicitar la anulación', $e->getMessage(), 500);
        }
    }

    /**
     * Procesa (aprueba o rechaza) la anulación de una PQRS.
     */
    public function procesarAnulacion(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'accion' => 'required|in:aprobar,rechazar',
                'observaciones' => 'required|string|max:1000',
            ], [
                'accion.required' => 'La acción es obligatoria.',
                'accion.in' => 'La acción debe ser "aprobar" o "rechazar".',
                'observaciones.required' => 'Las observaciones son obligatorias.',
                'observaciones.max' => 'Las observaciones no pueden exceder los 1000 caracteres.',
            ]);

            $pqrs = VentanillaPqrs::withTrashed()->where('ventanilla_radica_reci_id', $id)->first();

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada para este radicado', null, 404);
            }

            $pqrs = $this->pqrsService->procesarAnulacion($pqrs, $request->accion, $request->observaciones);

            $this->auditVentanilla($pqrs, $request->accion, $pqrs->radicado?->num_radicado ?? $pqrs->id, [
                'observaciones' => $request->observaciones,
            ]);

            $mensaje = $request->accion === 'aprobar' ? 'Anulación aprobada exitosamente' : 'Anulación rechazada';

            return $this->successResponse(new PqrsResource($pqrs), $mensaje);
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al procesar la anulación', $e->getMessage(), 500);
        }
    }

    /**
     * Lista PQRS con solicitud de anulación pendiente de aprobación.
     */
    public function listarPendientesAnulacion(): JsonResponse
    {
        try {
            $pqrs = $this->pqrsService->listarPendientesAnulacion();

            return $this->successResponse(PqrsResource::collection($pqrs), 'PQRS pendientes de anulación obtenidos');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al listar pendientes de anulación', $e->getMessage(), 500);
        }
    }

    /**
     * Oculta los datos del tercero en una fila del listado cuando la identidad está reservada (M04-03).
     */
    private function reservarIdentidadEnListado($item, VentanillaPqrs $pqrsCompleto): void
    {
        $item->es_anonimo = (bool) $pqrsCompleto->es_anonimo;
        $item->identidad_reservada = $pqrsCompleto->tieneIdentidadReservada();
        $item->nom_afectado = $pqrsCompleto->nom_afectado ?: $item->tercero_nombre;
        $item->num_docu_afectado = $pqrsCompleto->num_docu_afectado ?: $item->tercero_documento;

        if (! $pqrsCompleto->ocultaIdentidadPara(auth()->user())) {
            return;
        }

        $item->nom_afectado = $pqrsCompleto->etiquetaIdentidadReservada();
        $item->num_docu_afectado = null;
        $item->tercero_nombre = $pqrsCompleto->etiquetaIdentidadReservada();
        foreach (['gestion_tercero_id', 'tercero_documento', 'tercero_direccion', 'tercero_telefono', 'tercero_email', 'tercero_tipo'] as $campo) {
            $item->{$campo} = null;
        }
        $item->tercero = null;
        $item->radicado?->unsetRelation('tercero');
    }

    /**
     * Lista PQRS con firma pendiente.
     */
    public function pendientesFirma(): JsonResponse
    {
        try {
            $pqrs = $this->pqrsService->pendientesFirma();

            return (new PqrsCollection($pqrs))->toResponse(request());
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener PQRS pendientes de firma', $e->getMessage(), 500);
        }
    }

    /**
     * Lista PQRS asignados al usuario autenticado (mis radicados).
     */
    public function misRadicados(ListPqrsRequest $request): JsonResponse
    {
        try {
            // PQRS asignadas al usuario: los responsables viven en el RADICADO RECIBIDO asociado
            $query = VentanillaPqrsOptimizedView::query()
                ->conPermisoJerarquico(auth()->user())
                // La vista no tiene la relación radicado: subconsulta sobre los responsables del radicado
                ->whereIn('ventanilla_radica_reci_id', function ($q) {
                    $q->select('r.radica_reci_id')
                        ->from('ventanilla_radica_reci_responsa as r')
                        ->join('users_cargos as uc', 'uc.id', '=', 'r.users_cargos_id')
                        ->where('uc.user_id', auth()->id());
                })
                ->search($request->search)
                ->tipoPqrs($request->tipo_pqrs_id)
                ->estadoTramite($request->estado_tramite)
                ->prioridad($request->prioridad)
                ->clasificacionDocumental($request->clasificacion_id)
                ->tercero($request->gestion_tercero_id)
                ->fechaEntre($request->fecha_desde, $request->fecha_hasta)
                ->ordenadoPorFecha();

            $perPage = $request->get('per_page', 15);
            $pqrs = $query->paginate($perPage);

            $ids = $pqrs->getCollection()->pluck('id')->toArray();
            $pqrsCompletos = VentanillaPqrs::whereIn('id', $ids)
                ->with([
                    'radicado.tercero',
                    'radicado.clasificacionDocumental',
                    'radicado.responsables.userCargo.user',
                    'radicado.responsables.userCargo.cargo',
                    'tercero',
                    'tipoPqrs',
                    'clasificacionDocumental',
                ])
                ->get()
                ->keyBy('id');

            $pqrs->getCollection()->transform(function ($item) use ($pqrsCompletos) {
                $pqrsCompleto = $pqrsCompletos->get($item->id);
                if ($pqrsCompleto) {
                    $item->dias_habiles_restantes = $pqrsCompleto->getDiasHabilesRestantes();
                    $item->estado_color = $pqrsCompleto->getEstadoColor();
                    $item->radicado = $pqrsCompleto->radicado;
                    $item->tercero = $pqrsCompleto->tercero;
                    $item->tipoPqrs = $pqrsCompleto->tipoPqrs;
                    $item->clasificacionDocumental = $pqrsCompleto->clasificacionDocumental;
                    $this->reservarIdentidadEnListado($item, $pqrsCompleto);
                }

                return $item;
            });

            return $this->successResponse($pqrs, 'Mis PQRS asignados');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener mis PQRS', $e->getMessage(), 500);
        }
    }

    /**
     * Catálogos paramétricos del formulario PQRS.
     *
     * Resuelve las listas de config_listas POR NOMBRE (no por ID, que varía
     * entre entornos): Tipos de PQRS, Prioridad PQRS, Modalidad PQRS,
     * Tipos de Recepción y Tipos de solicitud. Devuelve solo detalles activos.
     *
     * @return JsonResponse Catálogos agrupados por clave:
     *                      tipos_pqrs, prioridades, modalidades, medios_recepcion, tipos_solicitud
     *
     * @author Jhon Javer Lozano Arce
     *
     * @date 2026-08-24
     */
    public function catalogos(): JsonResponse
    {
        try {
            $mapa = [
                'tipos_pqrs' => 'Tipos de PQRS',
                'prioridades' => 'Prioridad PQRS',
                'modalidades' => 'Modalidad PQRS',
                'medios_recepcion' => 'Tipos de Recepción',
                'tipos_solicitud' => 'Tipos de solicitud',
            ];

            $catalogos = [];

            foreach ($mapa as $clave => $nombreLista) {
                $catalogos[$clave] = DB::table('config_listas_detalles as cld')
                    ->join('config_listas as cl', 'cld.lista_id', '=', 'cl.id')
                    ->where('cl.nombre', $nombreLista)
                    ->where('cld.estado', 1)
                    ->orderBy('cld.id')
                    ->get(['cld.id', 'cld.nombre', 'cld.codigo']);
            }

            return $this->successResponse($catalogos, 'Catálogos PQRS obtenidos exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener los catálogos PQRS', $e->getMessage(), 500);
        }
    }

    /**
     * Obtiene los estados disponibles para el flujo de trabajo.
     */
    public function estadosDisponibles(): JsonResponse
    {
        try {
            $estados = [
                ['id' => 'Pendiente', 'nombre' => 'Pendiente'],
                ['id' => 'En Tramite', 'nombre' => 'En Trámite'],
                ['id' => 'Respondida', 'nombre' => 'Respondida'],
                ['id' => 'Vencida', 'nombre' => 'Vencida'],
            ];

            return $this->successResponse($estados, 'Estados disponibles');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener los estados', $e->getMessage(), 500);
        }
    }

    /**
     * Obtiene las transiciones válidas desde un estado dado.
     */
    public function transicionesEstado(string $estadoActual): JsonResponse
    {
        try {
            $transiciones = VentanillaPqrs::TRANSICIONES_ESTADO[$estadoActual] ?? [];

            return $this->successResponse($transiciones, 'Transiciones válidas');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener las transiciones', $e->getMessage(), 500);
        }
    }

    /**
     * Elimina múltiples PQRS en lote.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer|exists:ventanilla_pqrs,id',
            ], [
                'ids.required' => 'La lista de IDs es obligatoria.',
                'ids.array' => 'La lista de IDs debe ser un arreglo.',
                'ids.min' => 'Debe seleccionar al menos un registro para eliminar.',
                'ids.*.integer' => 'Cada ID debe ser un número entero.',
                'ids.*.exists' => 'Uno o más IDs no existen en el sistema.',
            ]);

            $ids = $request->ids;

            DB::beginTransaction();
            try {
                $eliminados = [];
                foreach ($ids as $id) {
                    $pqrs = VentanillaPqrs::withTrashed()->conPermisoJerarquico($request->user())->find($id);
                    if ($pqrs) {
                        $numRadicado = $pqrs->radicado?->num_radicado ?? $pqrs->id;
                        $pqrs->delete();
                        $eliminados[] = ['id' => $id, 'num_radicado' => $numRadicado];

                        $this->auditVentanilla($pqrs, 'deleted', $numRadicado, ['bulk' => true]);
                    }
                }
                DB::commit();

                return $this->successResponse($eliminados, count($eliminados).' PQRS eliminadas exitosamente');
            } catch (\Exception $e) {
                DB::rollBack();

                if ($e instanceof ValidationException) {
                    throw $e;
                }
                if ($e instanceof HttpExceptionInterface) {
                    throw $e;
                }
                throw $e;
            }
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al eliminar las PQRS en lote', $e->getMessage(), 500);
        }
    }

    /**
     * Historial de notificaciones de una PQRS.
     */
    public function historialNotificaciones(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::withTrashed()->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $historial = VentanillaRadicaHistorialNotificacion::where('radicado_id', $pqrs->ventanilla_radica_reci_id)
                ->with('usuario')
                ->orderBy('created_at', 'desc')
                ->get();

            return $this->successResponse($historial, 'Historial de notificaciones');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el historial de notificaciones', $e->getMessage(), 500);
        }
    }

    /**
     * Historial de cambios de clasificación de una PQRS.
     */
    public function historialClasificacion(int $id): JsonResponse
    {
        try {
            $pqrs = VentanillaPqrs::withTrashed()->find($id);

            if (! $pqrs) {
                return $this->errorResponse('PQRS no encontrada', null, 404);
            }

            $historial = VentanillaRadicaReciHistorialClasificacionDocumental::where('radica_reci_id', $pqrs->ventanilla_radica_reci_id)
                ->with(['clasificacionAnterior', 'clasificacionNueva', 'usuario'])
                ->orderBy('created_at', 'desc')
                ->get();

            return $this->successResponse($historial, 'Historial de clasificación');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el historial de clasificación', $e->getMessage(), 500);
        }
    }
}
