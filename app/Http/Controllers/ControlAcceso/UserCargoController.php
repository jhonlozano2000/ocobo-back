<?php

namespace App\Http\Controllers\ControlAcceso;

use App\Http\Controllers\Controller;
use App\Http\Requests\ControlAcceso\AsignarCargoRequest;
use App\Http\Requests\ControlAcceso\FinalizarCargoRequest;
use App\Http\Requests\ControlAcceso\ListUserCargosRequest;
use App\Http\Traits\ApiResponseTrait;
use App\Models\Calidad\CalidadOrganigrama;
use App\Models\ControlAcceso\UserCargo;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class UserCargoController extends Controller
{
    use ApiResponseTrait;

    /**
     * Lista las asignaciones de cargos con filtros opcionales.
     *
     * Este método retorna un listado paginado de asignaciones de cargos a usuarios
     * con opciones de filtrado por usuario, cargo, estado, fechas y ordenamiento.
     * Incluye estadísticas generales y los filtros aplicados en la respuesta.
     *
     * @param  ListUserCargosRequest  $request  La solicitud HTTP validada con parámetros de filtrado
     * @return JsonResponse Respuesta JSON con el listado de asignaciones
     *
     * @queryParam user_id integer Filtrar por ID de usuario. Example: 1
     * @queryParam cargo_id integer Filtrar por ID de cargo. Example: 5
     * @queryParam estado boolean Filtrar por estado (true activos, false finalizados). Example: true
     * @queryParam fecha_desde date Filtrar desde fecha de inicio. Example: "2024-01-01"
     * @queryParam fecha_hasta date Filtrar hasta fecha de inicio. Example: "2024-12-31"
     * @queryParam incluir_finalizados boolean Incluir asignaciones finalizadas. Example: false
     * @queryParam sort_by string Campo para ordenar. Example: "fecha_inicio"
     * @queryParam sort_order string Orden (asc/desc). Example: "desc"
     * @queryParam per_page integer Número de elementos por página. Example: 15
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Lista de asignaciones de cargos obtenida exitosamente",
     *   "data": {
     *     "asignaciones": {...},
     *     "estadisticas": {...},
     *     "filtros_aplicados": {...}
     *   }
     * }
     */
    public function index(ListUserCargosRequest $request): JsonResponse
    {
        try {
            $query = UserCargo::with(['user:id,nombres,apellidos,email', 'cargo:id,nom_organico,cod_organico,tipo']);

            // Aplicar filtros
            if ($request->user_id) {
                $query->delUsuario($request->user_id);
            }

            if ($request->cargo_id) {
                $query->delCargo($request->cargo_id);
            }

            if ($request->has('estado') && $request->estado !== null) {
                if ($request->estado) {
                    $query->activos();
                } else {
                    $query->finalizados();
                }
            }

            if ($request->fecha_desde) {
                $query->where('fecha_inicio', '>=', $request->fecha_desde);
            }

            if ($request->fecha_hasta) {
                $query->where('fecha_inicio', '<=', $request->fecha_hasta);
            }

            if (! $request->incluir_finalizados) {
                $query->activos();
            }

            // Ordenamiento
            $query->orderBy($request->sort_by, $request->sort_order);

            // Paginación
            $asignaciones = $query->paginate($request->per_page);

            // Los datos ya incluyen la información adicional a través del modelo

            // Estadísticas generales
            $estadisticas = [
                'total_asignaciones' => UserCargo::count(),
                'asignaciones_activas' => UserCargo::activos()->count(),
                'asignaciones_finalizadas' => UserCargo::finalizados()->count(),
                'usuarios_con_cargo' => UserCargo::activos()->distinct('user_id')->count(),
                'cargos_ocupados' => UserCargo::activos()->distinct('cargo_id')->count(),
            ];

            $data = [
                'asignaciones' => $asignaciones,
                'estadisticas' => $estadisticas,
                'filtros_aplicados' => $request->only([
                    'user_id',
                    'cargo_id',
                    'estado',
                    'fecha_desde',
                    'fecha_hasta',
                    'incluir_finalizados',
                    'sort_by',
                    'sort_order',
                ]),
            ];

            return $this->successResponse($data, 'Lista de asignaciones de cargos obtenida exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener las asignaciones de cargos', $e->getMessage());
        }
    }

    /**
     * Asigna un cargo a un usuario.
     *
     * Este método asigna un cargo específico a un usuario, finalizando automáticamente
     * cualquier cargo activo previo del usuario. El proceso se ejecuta dentro de una
     * transacción para garantizar la integridad de los datos.
     *
     * @param  AsignarCargoRequest  $request  La solicitud HTTP validada con los datos de asignación
     * @return JsonResponse Respuesta JSON con la asignación creada
     *
     * @bodyParam user_id integer required ID del usuario al que se asignará el cargo. Example: 1
     * @bodyParam cargo_id integer required ID del cargo a asignar. Example: 5
     * @bodyParam fecha_inicio date required Fecha de inicio de la asignación. Example: "2024-01-15"
     * @bodyParam observaciones string Observaciones sobre la asignación. Example: "Asignación principal"
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Cargo asignado exitosamente",
     *   "data": {
     *     "asignacion": {...},
     *     "usuario": {...},
     *     "cargo": {...}
     *   }
     * }
     * @response 422 {
     *   "status": false,
     *   "message": "Error en la asignación",
     *   "error": "El elemento seleccionado no es un cargo válido"
     * }
     */
    public function asignarCargo(AsignarCargoRequest $request): JsonResponse
    {

        DB::beginTransaction();

        try {
            $validatedData = $request->validated();

            $user = User::findOrFail($validatedData['user_id']);
            $cargo = CalidadOrganigrama::findOrFail($validatedData['cargo_id']);

            // M17-01: el cargo define la jerarquía ABAC; nadie puede asignárselo a sí mismo
            if ($user->id === $request->user()->id) {
                DB::rollBack();

                return $this->forbiddenResponse('No puede asignarse un cargo a sí mismo');
            }

            // Verificar que es un cargo válido
            if (! $cargo->puedeAsignarUsuarios()) {
                DB::rollBack();

                return $this->warningResponse(
                    'El elemento seleccionado no es un cargo válido'
                );
            }

            // Asignar el cargo
            $asignacion = $user->asignarCargo(
                $validatedData['cargo_id'],
                $validatedData['fecha_inicio'] ?? now()->format('Y-m-d'),
                $validatedData['observaciones'] ?? null
            );

            DB::commit();

            // Recargar la asignación con las relaciones para obtener el detalle completo
            $asignacion->load(['user', 'cargo']);

            return $this->successResponse(
                $asignacion->getDetalleCompleto(),
                'Cargo asignado exitosamente'
            );
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al asignar el cargo', $e->getMessage());
        }
    }

    /**
     * Finaliza la asignación de un cargo.
     *
     * Este método finaliza una asignación de cargo activa, estableciendo la fecha
     * de finalización y actualizando el estado. Solo permite finalizar cargos que
     * sean diferentes al cargo activo actual del usuario. Si se intenta finalizar
     * el cargo activo actual, se retorna un error. El proceso se ejecuta dentro de
     * una transacción para garantizar la integridad de los datos.
     *
     * @param  int  $asignacionId  ID de la asignación a finalizar
     * @param  FinalizarCargoRequest  $request  La solicitud HTTP validada
     * @return JsonResponse Respuesta JSON con la asignación finalizada
     *
     * @urlParam asignacionId integer required ID de la asignación. Example: 1
     *
     * @bodyParam fecha_fin date Fecha de finalización (por defecto hoy). Example: "2024-12-31"
     * @bodyParam observaciones string Observaciones sobre la finalización. Example: "Finalización por cambio de cargo"
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Cargo finalizado exitosamente",
     *   "data": {
     *     "asignacion_finalizada": {...},
     *     "usuario": {...}
     *   }
     * }
     * @response 422 {
     *   "status": false,
     *   "message": "Error al finalizar",
     *   "error": "La asignación del cargo ya está finalizada"
     * }
     * @response 422 {
     *   "status": false,
     *   "message": "Error al finalizar",
     *   "error": "No se puede finalizar el cargo actual del usuario. Debe asignar un nuevo cargo primero o finalizar un cargo diferente."
     * }
     */
    public function finalizarCargo(int $asignacionId, FinalizarCargoRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $asignacion = UserCargo::with(['user', 'cargo'])->findOrFail($asignacionId);

            // Verificar si la asignación ya está finalizada
            if (! $asignacion->estaActivo()) {
                DB::rollBack();

                return $this->warningResponse(
                    'La asignación del cargo ya está finalizada'
                );
            }

            // Obtener el cargo activo actual del usuario
            $cargoActivoUsuario = $asignacion->user->obtenerCargoActivo();

            // Verificar si el cargo que se intenta finalizar es el mismo que el cargo activo actual
            if ($cargoActivoUsuario && $cargoActivoUsuario->id === $asignacion->id) {
                DB::rollBack();

                return $this->warningResponse(
                    'No se puede finalizar el cargo actual del usuario. Debe asignar un nuevo cargo primero o finalizar un cargo diferente.'
                );
            }

            // Si el cargo es diferente al cargo actual, proceder con la finalización
            $asignacion->finalizar($request->fecha_fin, $request->observaciones);

            DB::commit();

            // Recargar la asignación para obtener los datos actualizados
            $asignacion->refresh();
            $asignacion->load(['user', 'cargo']);

            $data = [
                'asignacion_finalizada' => $asignacion->getDetalleCompleto(),
                'usuario' => [
                    'id' => $asignacion->user->id,
                    'nombres' => $asignacion->user->nombres,
                    'apellidos' => $asignacion->user->apellidos,
                    'tiene_cargo_activo' => $asignacion->user->tieneCargoActivo(),
                ],
            ];

            return $this->successResponse($data, 'Cargo finalizado exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al finalizar el cargo', $e->getMessage());
        }
    }

    /**
     * Obtiene el cargo activo de un usuario específico.
     *
     * Este método retorna el cargo activo actual de un usuario, incluyendo información
     * detallada del cargo, duración en días y datos del usuario. Si el usuario no
     * tiene cargo activo, retorna null en el campo cargo_activo.
     *
     * @param  int  $userId  ID del usuario
     * @return JsonResponse Respuesta JSON con el cargo activo del usuario
     *
     * @urlParam userId integer required ID del usuario. Example: 1
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Cargo activo del usuario obtenido exitosamente",
     *   "data": {
     *     "usuario": {...},
     *     "cargo_activo": {...},
     *     "tiene_cargo_activo": true,
     *     "duracion_actual_dias": 120
     *   }
     * }
     */
    public function cargoActivoUsuario(int $userId): JsonResponse
    {
        try {
            $user = User::findOrFail($userId);
            $cargoActivo = $user->obtenerCargoActivo();

            if (! $cargoActivo) {
                return $this->successResponse(
                    [
                        'usuario' => [
                            'id' => $user->id,
                            'nombres' => $user->nombres,
                            'apellidos' => $user->apellidos,
                            'email' => $user->email,
                        ],
                        'cargo_activo' => null,
                        'tiene_cargo_activo' => false,
                    ],
                    'El usuario no tiene cargo activo actualmente'
                );
            }

            $data = [
                'usuario' => [
                    'id' => $user->id,
                    'nombres' => $user->nombres,
                    'apellidos' => $user->apellidos,
                    'email' => $user->email,
                ],
                'cargo_activo' => $cargoActivo->getDetalleCompleto(),
                'tiene_cargo_activo' => true,
                'duracion_actual_dias' => $cargoActivo->getDuracionEnDias(),
            ];

            return $this->successResponse($data, 'Cargo activo del usuario obtenido exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener el cargo activo del usuario', $e->getMessage());
        }
    }

    /**
     * Obtiene el historial completo de cargos de un usuario.
     *
     * Este método retorna todas las asignaciones de cargos que ha tenido un usuario,
     * incluyendo asignaciones activas y finalizadas, con estadísticas del historial.
     *
     * @param  int  $userId  ID del usuario
     * @return JsonResponse Respuesta JSON con el historial de cargos
     *
     * @urlParam userId integer required ID del usuario. Example: 1
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Historial de cargos del usuario obtenido exitosamente",
     *   "data": {
     *     "usuario": {...},
     *     "historial_cargos": [...],
     *     "estadisticas": {...}
     *   }
     * }
     */
    public function historialUsuario(int $userId): JsonResponse
    {
        try {
            $user = User::findOrFail($userId);
            $historial = $user->getHistorialCargos();

            $data = [
                'usuario' => [
                    'id' => $user->id,
                    'nombres' => $user->nombres,
                    'apellidos' => $user->apellidos,
                    'email' => $user->email,
                ],
                'historial_cargos' => $historial->map(function ($asignacion) {
                    return $asignacion->getDetalleCompleto();
                }),
                'estadisticas' => [
                    'total_asignaciones' => $historial->count(),
                    'asignaciones_activas' => $historial->where('estado', true)->count(),
                    'asignaciones_finalizadas' => $historial->where('estado', false)->count(),
                    'cargo_actual' => $user->tieneCargoActivo() ? $user->cargoActivo->cargo->nom_organico : null,
                ],
            ];

            return $this->successResponse($data, 'Historial de cargos del usuario obtenido exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener el historial del usuario', $e->getMessage());
        }
    }

    /**
     * Obtiene los usuarios asignados a un cargo específico.
     *
     * Este método retorna todos los usuarios que han sido asignados a un cargo,
     * con opción de filtrar solo los activos. Incluye información del cargo y
     * estadísticas de asignaciones.
     *
     * @param  int  $cargoId  ID del cargo
     * @param  Request  $request  La solicitud HTTP con parámetros de filtrado
     * @return JsonResponse Respuesta JSON con los usuarios del cargo
     *
     * @urlParam cargoId integer required ID del cargo. Example: 5
     *
     * @queryParam solo_activos boolean Filtrar solo usuarios activos (por defecto: true). Example: true
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Usuarios del cargo obtenidos exitosamente",
     *   "data": {
     *     "cargo": {...},
     *     "usuarios_asignados": [...],
     *     "resumen": {...}
     *   }
     * }
     * @response 422 {
     *   "status": false,
     *   "message": "Error de consulta",
     *   "error": "El elemento seleccionado no es un cargo válido"
     * }
     */
    public function usuariosCargo(int $cargoId, Request $request): JsonResponse
    {
        try {
            $cargo = CalidadOrganigrama::findOrFail($cargoId);

            if (! $cargo->puedeAsignarUsuarios()) {
                return $this->warningResponse(
                    'El elemento seleccionado no es un cargo válido'
                );
            }

            $soloActivos = $request->get('solo_activos', true);
            $usuarios = UserCargo::usuariosDelCargo($cargoId, $soloActivos);

            $data = [
                'cargo' => [
                    'id' => $cargo->id,
                    'nombre' => $cargo->nom_organico,
                    'codigo' => $cargo->cod_organico,
                    'jerarquia' => $cargo->getJerarquiaCompleta(),
                    'estadisticas' => $cargo->getEstadisticasAsignaciones(),
                ],
                'usuarios_asignados' => $usuarios->map(function ($asignacion) {
                    return $asignacion->getDetalleCompleto();
                }),
                'resumen' => [
                    'total_usuarios' => $usuarios->count(),
                    'usuarios_activos' => $usuarios->where('estado', true)->count(),
                    'filtro_aplicado' => $soloActivos ? 'solo_activos' : 'todos',
                ],
            ];

            return $this->successResponse($data, 'Usuarios del cargo obtenidos exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener los usuarios del cargo', $e->getMessage());
        }
    }

    /**
     * Obtiene estadísticas generales de asignaciones de cargos.
     *
     * Este método proporciona estadísticas detalladas sobre las asignaciones de cargos,
     * incluyendo resumen general, distribución por tipo de organigrama y cargos con
     * mayor rotación. Es útil para dashboards y reportes administrativos.
     *
     * @return JsonResponse Respuesta JSON con las estadísticas
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Estadísticas de asignaciones obtenidas exitosamente",
     *   "data": {
     *     "resumen_general": {...},
     *     "por_tipo_organigrama": {...},
     *     "top_cargos_mas_rotacion": [...]
     *   }
     * }
     */
    public function estadisticas(): JsonResponse
    {
        try {
            $estadisticas = [
                'resumen_general' => [
                    'total_asignaciones' => UserCargo::count(),
                    'asignaciones_activas' => UserCargo::activos()->count(),
                    'asignaciones_finalizadas' => UserCargo::finalizados()->count(),
                    'usuarios_con_cargo' => UserCargo::activos()->distinct('user_id')->count(),
                    'usuarios_sin_cargo' => User::whereDoesntHave('cargoActivo')->count(),
                    'cargos_ocupados' => UserCargo::activos()->distinct('cargo_id')->count(),
                    'cargos_disponibles' => CalidadOrganigrama::disponibles()->count(),
                ],
                'por_tipo_organigrama' => CalidadOrganigrama::selectRaw('
                    tipo,
                    COUNT(*) as total_elementos,
                    COUNT(CASE WHEN EXISTS(
                        SELECT 1 FROM users_cargos uc
                        WHERE uc.cargo_id = calidad_organigrama.id
                        AND uc.estado = true
                        AND uc.fecha_fin IS NULL
                    ) THEN 1 END) as elementos_ocupados
                ')
                    ->groupBy('tipo')
                    ->get()
                    ->mapWithKeys(function ($item) {
                        return [$item->tipo => [
                            'total' => $item->total_elementos,
                            'ocupados' => $item->elementos_ocupados,
                            'disponibles' => $item->total_elementos - $item->elementos_ocupados,
                            'porcentaje_ocupacion' => $item->total_elementos > 0
                                ? round(($item->elementos_ocupados / $item->total_elementos) * 100, 2)
                                : 0,
                        ]];
                    }),
                'top_cargos_mas_rotacion' => UserCargo::selectRaw('
                    cargo_id,
                    COUNT(*) as total_asignaciones,
                    COUNT(CASE WHEN estado = false THEN 1 END) as asignaciones_finalizadas
                ')
                    ->with('cargo:id,nom_organico,cod_organico')
                    ->groupBy('cargo_id')
                    ->having('total_asignaciones', '>', 1)
                    ->orderByDesc('total_asignaciones')
                    ->limit(10)
                    ->get()
                    ->map(function ($item) {
                        return [
                            'cargo' => $item->cargo,
                            'total_asignaciones' => $item->total_asignaciones,
                            'asignaciones_finalizadas' => $item->asignaciones_finalizadas,
                            'rotacion_porcentaje' => $item->total_asignaciones > 0
                                ? round(($item->asignaciones_finalizadas / $item->total_asignaciones) * 100, 2)
                                : 0,
                        ];
                    }),
            ];

            return $this->successResponse($estadisticas, 'Estadísticas de asignaciones obtenidas exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener estadísticas', $e->getMessage());
        }
    }

    /**
     * Lista todos los cargos disponibles para asignación.
     *
     * Este método retorna todos los cargos que pueden ser asignados a usuarios,
     * con opción de incluir o excluir cargos ya ocupados. Incluye información
     * de jerarquía, disponibilidad y estadísticas de cada cargo.
     *
     * @param  Request  $request  La solicitud HTTP con parámetros de filtrado
     * @return JsonResponse Respuesta JSON con los cargos disponibles
     *
     * @queryParam incluir_ocupados boolean Incluir cargos ocupados (por defecto: false). Example: false
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Lista de cargos obtenida exitosamente",
     *   "data": {
     *     "cargos": [...],
     *     "resumen": {...}
     *   }
     * }
     */
    public function cargosDisponibles(Request $request): JsonResponse
    {
        try {
            $incluirOcupados = filter_var($request->get('incluir_ocupados', false), FILTER_VALIDATE_BOOLEAN);

            $query = CalidadOrganigrama::cargosAsignables()
                ->with(['usuariosActivos.user:id,nombres,apellidos'])
                ->withCount([
                    'asignaciones',
                    'usuariosActivos',
                    'asignaciones as asignaciones_finalizadas_count' => fn ($q) => $q->where('estado', false),
                ]);

            if (! $incluirOcupados) {
                $query->disponibles();
            }

            // Precargar el árbol completo de organigrama para resolver jerarquías sin queries N*D
            $todosNodos = CalidadOrganigrama::all(['id', 'parent', 'tipo', 'nom_organico', 'cod_organico'])
                ->keyBy('id');

            $resolverJerarquia = function (CalidadOrganigrama $cargo) use ($todosNodos): array {
                $jerarquia = [];
                $actual = $todosNodos->get($cargo->id);
                $visitados = [];

                while ($actual && ! isset($visitados[$actual->id]) && count($visitados) < CalidadOrganigrama::MAX_PROFUNDIDAD) {
                    $visitados[$actual->id] = true;
                    array_unshift($jerarquia, [
                        'id' => $actual->id,
                        'tipo' => $actual->tipo,
                        'nom_organico' => $actual->nom_organico,
                        'cod_organico' => $actual->cod_organico,
                    ]);

                    $parentId = $actual->parent;
                    $actual = $parentId ? $todosNodos->get($parentId) : null;
                }

                return $jerarquia;
            };

            $cargos = $query->get()->map(function ($cargo) use ($resolverJerarquia) {
                $usuarioActivo = $cargo->usuariosActivos->first();
                $disponible = $usuarioActivo === null;

                return [
                    'id' => $cargo->id,
                    'nombre' => $cargo->nom_organico,
                    'codigo' => $cargo->cod_organico,
                    'jerarquia' => $resolverJerarquia($cargo),
                    'disponible' => $disponible,
                    'usuario_activo' => $usuarioActivo ? $usuarioActivo->user : null,
                    'estadisticas' => [
                        'total_asignaciones' => (int) $cargo->asignaciones_count,
                        'asignaciones_activas' => (int) $cargo->usuarios_activos_count,
                        'asignaciones_finalizadas' => (int) $cargo->asignaciones_finalizadas_count,
                        'tiene_usuario_activo' => ! $disponible,
                        'cargo_disponible' => $disponible,
                    ],
                ];
            });

            $data = [
                'cargos' => $cargos,
                'resumen' => [
                    'total_cargos' => $cargos->count(),
                    'cargos_disponibles' => $cargos->where('disponible', true)->count(),
                    'cargos_ocupados' => $cargos->where('disponible', false)->count(),
                    'filtro_aplicado' => $incluirOcupados ? 'todos' : 'solo_disponibles',
                ],
            ];

            return $this->successResponse($data, 'Lista de cargos obtenida exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->serverErrorResponse('Error al obtener los cargos disponibles', $e->getMessage());
        }
    }

    /**
     * Obtiene una asignación de cargo específica por su ID.
     *
     * Este método permite obtener los detalles completos de una asignación de cargo
     * específica, incluyendo información del usuario, cargo, fechas y estado.
     *
     * @param  int  $id  ID de la asignación
     * @return JsonResponse Respuesta JSON con la asignación
     *
     * @urlParam id integer required ID de la asignación. Example: 1
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Asignación encontrada exitosamente",
     *   "data": {
     *     "id": 1,
     *     "usuario": {...},
     *     "cargo": {...},
     *     "periodo": {...},
     *     "observaciones": "...",
     *     "estado": true
     *   }
     * }
     * @response 404 {
     *   "status": false,
     *   "message": "Asignación no encontrada"
     * }
     */
    public function show($id): JsonResponse
    {
        try {
            $asignacion = UserCargo::with(['user', 'cargo'])->findOrFail($id);

            return $this->successResponse(
                $asignacion->getDetalleCompleto(),
                'Asignación encontrada exitosamente'
            );
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->notFoundResponse('Asignación no encontrada');
        }
    }
}
