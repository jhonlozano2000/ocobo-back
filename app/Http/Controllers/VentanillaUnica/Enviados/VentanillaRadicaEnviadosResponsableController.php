<?php

namespace App\Http\Controllers\VentanillaUnica\Enviados;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ventanilla\Enviados\StoreResponsableEnviadoRequest;
use App\Http\Requests\Ventanilla\Enviados\UpdateResponsableEnviadoRequest;
use App\Http\Requests\Ventanilla\Generales\ListResponsablesEnviadoRequest;
use App\Http\Traits\ApiResponseTrait;
use App\Models\VentanillaUnica\Enviados\VentanillaRadicaEnviadosResponsable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class VentanillaRadicaEnviadosResponsableController extends Controller
{
    use ApiResponseTrait;

    public function __construct()
    {
        $this->middleware('can:Radicar -> Cores. Enviada -> Editar')->except(['getByRadicado']);
    }

    public function index(ListResponsablesEnviadoRequest $request)
    {
        try {
            $query = VentanillaRadicaEnviadosResponsable::with(['userCargo.user', 'userCargo.cargo', 'radicado']);

            if ($request->filled('radica_enviado_id')) {
                $query->where('radica_enviado_id', $request->radica_enviado_id);
            }

            if ($request->filled('user_id')) {
                $query->whereHas('userCargo', fn ($q) => $q->where('user_id', $request->user_id));
            }

            $query->orderBy('created_at', 'desc');

            if ($request->filled('per_page')) {
                $responsables = $query->paginate($request->per_page);
                $responsables->getCollection()->transform(fn ($r) => array_merge($r->toArray(), ['info' => $r->getInfoResponsable()]));
            } else {
                $responsables = $query->get();
                $responsables = $responsables->map(fn ($r) => array_merge($r->toArray(), ['info' => $r->getInfoResponsable()]));
            }

            return $this->successResponse($responsables, 'Listado de responsables obtenido exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el listado de responsables', $e->getMessage(), 500);
        }
    }

    public function store(StoreResponsableEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $validatedData = $request->validated();

            if (empty($validatedData['responsables'])) {
                DB::rollBack();

                return $this->errorResponse('Se debe enviar un array de responsables no vacío', null, 400);
            }

            $responsablesCreados = [];

            foreach ($validatedData['responsables'] as $item) {
                $radicaEnviadoId = $item['radica_enviado_id'] ?? null;
                if (! $radicaEnviadoId) {
                    DB::rollBack();

                    return $this->errorResponse('Cada responsable debe incluir radica_enviado_id', null, 400);
                }

                $responsable = VentanillaRadicaEnviadosResponsable::create([
                    'radica_enviado_id' => $radicaEnviadoId,
                    'users_cargos_id' => (int) $item['users_cargos_id'],
                    'custodio' => filter_var($item['custodio'], FILTER_VALIDATE_BOOLEAN),
                ]);
                $responsablesCreados[] = $responsable->load(['userCargo.user', 'userCargo.cargo', 'radicado']);
            }

            DB::commit();

            return $this->successResponse($responsablesCreados, 'Responsables asignados exitosamente', 201);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al asignar responsables', $e->getMessage(), 500);
        }
    }

    public function show($id)
    {
        try {
            $responsable = VentanillaRadicaEnviadosResponsable::with(['userCargo.user', 'userCargo.cargo', 'radicado'])->find($id);

            if (! $responsable) {
                return $this->errorResponse('Responsable no encontrado', null, 404);
            }

            $data = $responsable->toArray();
            $data['info'] = $responsable->getInfoResponsable();

            return $this->successResponse($data, 'Responsable encontrado exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener el responsable', $e->getMessage(), 500);
        }
    }

    public function update($id, UpdateResponsableEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $responsable = VentanillaRadicaEnviadosResponsable::find($id);

            if (! $responsable) {
                DB::rollBack();

                return $this->errorResponse('Responsable no encontrado', null, 404);
            }

            $updateData = $request->only(['radica_enviado_id', 'users_cargos_id', 'custodio']);
            $updateData = array_filter($updateData, fn ($v) => $v !== null && $v !== '');

            if (isset($updateData['custodio'])) {
                $updateData['custodio'] = filter_var($updateData['custodio'], FILTER_VALIDATE_BOOLEAN);
            }

            if (! empty($updateData)) {
                $responsable->update($updateData);
            }

            DB::commit();

            return $this->successResponse(
                $responsable->fresh(['userCargo.user', 'userCargo.cargo', 'radicado']),
                'Responsable actualizado exitosamente'
            );
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al actualizar el responsable', $e->getMessage(), 500);
        }
    }

    public function destroy($id)
    {
        try {
            DB::beginTransaction();

            $responsable = VentanillaRadicaEnviadosResponsable::find($id);

            if (! $responsable) {
                DB::rollBack();

                return $this->errorResponse('Responsable no encontrado', null, 404);
            }

            $responsable->delete();

            DB::commit();

            return $this->successResponse(null, 'Responsable eliminado exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al eliminar el responsable', $e->getMessage(), 500);
        }
    }

    public function getByRadicado($radica_enviado_id)
    {
        try {
            $responsables = VentanillaRadicaEnviadosResponsable::with(['userCargo.user', 'userCargo.cargo'])
                ->where('radica_enviado_id', $radica_enviado_id)
                ->orderBy('created_at', 'desc')
                ->get();

            $data = $responsables->map(fn ($r) => $r->getInfoResponsable())->filter()->values();

            return $this->successResponse($data, 'Responsables del radicado obtenidos exitosamente');
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al obtener los responsables', $e->getMessage(), 500);
        }
    }

    public function assignToRadicado($radica_enviado_id, StoreResponsableEnviadoRequest $request)
    {
        try {
            DB::beginTransaction();

            $validatedData = $request->validated();
            $responsables = $validatedData['responsables'] ?? [];

            if (empty($responsables)) {
                DB::rollBack();

                return $this->errorResponse('Se debe enviar un array de responsables no vacío', null, 400);
            }

            $responsablesCreados = [];

            foreach ($responsables as $item) {
                $responsable = VentanillaRadicaEnviadosResponsable::create([
                    'radica_enviado_id' => (int) $radica_enviado_id,
                    'users_cargos_id' => (int) $item['users_cargos_id'],
                    'custodio' => filter_var($item['custodio'], FILTER_VALIDATE_BOOLEAN),
                ]);
                $responsablesCreados[] = $responsable->load(['userCargo.user', 'userCargo.cargo', 'radicado']);
            }

            DB::commit();

            return $this->successResponse($responsablesCreados, 'Responsables asignados exitosamente', 201);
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

            return $this->errorResponse('Error al asignar responsables', $e->getMessage(), 500);
        }
    }

    public function marcarVisto($id): JsonResponse
    {
        try {
            $responsable = VentanillaRadicaEnviadosResponsable::with('userCargo')->findOrFail($id);

            if ((int) ($responsable->userCargo?->user_id) !== (int) auth()->id()) {
                return $this->errorResponse('Solo el responsable asignado puede registrar su acuse digital', null, 403);
            }

            if (! $responsable->marcarComoVisto()) {
                return $this->successResponse(
                    $responsable->fresh()->load(['userCargo.user', 'userCargo.cargo', 'radicado']),
                    'El radicado ya había sido marcado como visto anteriormente'
                );
            }

            return $this->successResponse(
                $responsable->fresh()->load(['userCargo.user', 'userCargo.cargo', 'radicado']),
                'Acuse digital registrado exitosamente'
            );
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse('Responsable no encontrado', null, 404);
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse('Error al registrar el acuse digital', $e->getMessage(), 500);
        }
    }
}
