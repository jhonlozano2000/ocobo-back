<?php

namespace App\Http\Controllers\VentanillaUnica\Enviados;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ventanilla\Enviados\StoreProyectorEnviadoRequest;
use App\Http\Requests\Ventanilla\Enviados\UpdateProyectorEnviadoRequest;
use App\Http\Traits\ApiResponseTrait;
use App\Models\ControlAcceso\UserCargo;
use App\Models\Notificacion;
use App\Models\VentanillaUnica\Enviados\VentanillaRadicaEnviados;
use App\Models\VentanillaUnica\Enviados\VentanillaRadicaEnviadosProyectores;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class VentanillaRadicaEnviadosProyectoresController extends Controller
{
    use ApiResponseTrait;

    public function __construct()
    {
        $this->middleware('can:Radicar -> Cores. Enviada -> Editar')->except(['getByRadicado']);
    }

    public function index(Request $request)
    {
        try {
            $query = VentanillaRadicaEnviadosProyectores::with(['userCargo.user', 'userCargo.cargo', 'radicado']);

            if ($request->filled('radica_enviado_id')) {
                $query->where('radica_enviado_id', $request->radica_enviado_id);
            }

            if ($request->filled('user_id')) {
                $query->whereHas('userCargo', fn ($q) => $q->where('user_id', $request->user_id));
            }

            $query->orderBy('created_at', 'desc');

            $perPage = $request->get('per_page');
            $proyectores = $perPage ? $query->paginate($perPage) : $query->get();

            return $this->successResponse($proyectores, 'Listado de proyectores obtenido exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el listado de proyectores', $e->getMessage(), 500);
        }
    }

    public function store(StoreProyectorEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $proyectoresData = $request->validated()['proyectores'] ?? [];

            if (empty($proyectoresData)) {
                DB::rollBack();

                return $this->errorResponse('Se debe enviar un array de proyectores no vacío', null, 400);
            }

            $proyectoresCreados = [];

            foreach ($proyectoresData as $item) {
                $radicaEnviadoId = $item['radica_enviado_id'] ?? $request->route('radica_enviado_id');
                if (! $radicaEnviadoId) {
                    DB::rollBack();

                    return $this->errorResponse('Cada proyector debe incluir radica_enviado_id', null, 400);
                }

                $proyector = VentanillaRadicaEnviadosProyectores::create([
                    'radica_enviado_id' => (int) $radicaEnviadoId,
                    'users_cargos_id' => (int) $item['users_cargos_id'],
                ]);
                $proyectoresCreados[] = $proyector->load(['userCargo.user', 'userCargo.cargo', 'radicado']);

                // Crear notificación in-app para el proyector
                $userCargo = UserCargo::find($item['users_cargos_id']);
                if ($userCargo && $userCargo->user) {
                    $radicado = VentanillaRadicaEnviados::find($radicaEnviadoId);
                    Notificacion::create([
                        'user_id' => $userCargo->user_id,
                        'type' => 'asignacion_proyector',
                        'title' => 'Proyector asignado',
                        'message' => $radicado
                            ? 'Se le ha asignado como proyector del radicado '.$radicado->num_radicado.'.'
                            : 'Se le ha asignado como proyector de un radicado.',
                        'notifiable_type' => 'App\Models\VentanillaUnica\Enviados\VentanillaRadicaEnviados',
                        'notifiable_id' => $radicaEnviadoId,
                        'data' => [
                            'radica_enviado_id' => $radicaEnviadoId,
                            'num_radicado' => $radicado?->num_radicado,
                            'asignado_por' => auth()->id(),
                        ],
                    ]);
                }
            }

            DB::commit();

            return $this->successResponse($proyectoresCreados, 'Proyectores asignados exitosamente', 201);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al asignar proyectores', $e->getMessage(), 500);
        }
    }

    public function assignToRadicado($radica_enviado_id, StoreProyectorEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $proyectoresData = $request->validated()['proyectores'] ?? [];

            if (empty($proyectoresData)) {
                DB::rollBack();

                return $this->errorResponse('Se debe enviar un array de proyectores no vacío', null, 400);
            }

            $proyectoresCreados = [];

            foreach ($proyectoresData as $item) {
                $proyector = VentanillaRadicaEnviadosProyectores::create([
                    'radica_enviado_id' => (int) $radica_enviado_id,
                    'users_cargos_id' => (int) $item['users_cargos_id'],
                ]);
                $proyectoresCreados[] = $proyector->load(['userCargo.user', 'userCargo.cargo', 'radicado']);

                // Crear notificación in-app para el proyector
                $userCargo = UserCargo::find($item['users_cargos_id']);
                if ($userCargo && $userCargo->user) {
                    $radicado = VentanillaRadicaEnviados::find($radica_enviado_id);
                    Notificacion::create([
                        'user_id' => $userCargo->user_id,
                        'type' => 'asignacion_proyector',
                        'title' => 'Proyector asignado',
                        'message' => $radicado
                            ? 'Se le ha asignado como proyector del radicado '.$radicado->num_radicado.'.'
                            : 'Se le ha asignado como proyector de un radicado.',
                        'notifiable_type' => 'App\Models\VentanillaUnica\Enviados\VentanillaRadicaEnviados',
                        'notifiable_id' => $radica_enviado_id,
                        'data' => [
                            'radica_enviado_id' => $radica_enviado_id,
                            'num_radicado' => $radicado?->num_radicado,
                            'asignado_por' => auth()->id(),
                        ],
                    ]);
                }
            }

            DB::commit();

            return $this->successResponse($proyectoresCreados, 'Proyectores asignados exitosamente', 201);
        } catch (ValidationException $e) {
            DB::rollBack();

            return $this->errorResponse('Error de validación', $e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al asignar proyectores', $e->getMessage(), 500);
        }
    }

    public function show($id)
    {
        try {
            $proyector = VentanillaRadicaEnviadosProyectores::with(['userCargo.user', 'userCargo.cargo', 'radicado'])->find($id);

            if (! $proyector) {
                return $this->errorResponse('Proyector no encontrado', null, 404);
            }

            return $this->successResponse($proyector, 'Proyector encontrado exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el proyector', $e->getMessage(), 500);
        }
    }

    public function update($id, UpdateProyectorEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $proyector = VentanillaRadicaEnviadosProyectores::find($id);

            if (! $proyector) {
                DB::rollBack();

                return $this->errorResponse('Proyector no encontrado', null, 404);
            }

            $updateData = $request->only(['radica_enviado_id', 'users_cargos_id']);
            $updateData = array_filter($updateData, fn ($v) => $v !== null && $v !== '');

            if (! empty($updateData)) {
                $proyector->update($updateData);
            }

            DB::commit();

            return $this->successResponse(
                $proyector->fresh(['userCargo.user', 'userCargo.cargo', 'radicado']),
                'Proyector actualizado exitosamente'
            );
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar el proyector', $e->getMessage(), 500);
        }
    }

    public function destroy($id)
    {
        try {
            DB::beginTransaction();

            $proyector = VentanillaRadicaEnviadosProyectores::find($id);

            if (! $proyector) {
                DB::rollBack();

                return $this->errorResponse('Proyector no encontrado', null, 404);
            }

            $proyector->delete();

            DB::commit();

            return $this->successResponse(null, 'Proyector eliminado exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al eliminar el proyector', $e->getMessage(), 500);
        }
    }

    public function getByRadicado($radica_enviado_id)
    {
        try {
            $proyectores = VentanillaRadicaEnviadosProyectores::with(['userCargo.user', 'userCargo.cargo'])
                ->where('radica_enviado_id', $radica_enviado_id)
                ->orderBy('created_at', 'desc')
                ->get();

            $proyectoresData = $proyectores->map(function ($p) {
                $user = $p->userCargo?->user;
                $cargo = $p->userCargo?->cargo;

                return [
                    'id' => $p->id,
                    'usuario' => $user ? ['id' => $user->id, 'nombres' => $user->nombres, 'apellidos' => $user->apellidos] : null,
                    'cargo' => $cargo ? ['id' => $cargo->id, 'nombre' => $cargo->nom_organico] : null,
                ];
            });

            return $this->successResponse($proyectoresData, 'Proyectores del radicado obtenidos exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener los proyectores', $e->getMessage(), 500);
        }
    }
}
