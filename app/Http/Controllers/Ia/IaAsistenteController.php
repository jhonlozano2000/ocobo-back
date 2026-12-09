<?php

// @author Jhon Javer Lozano Arce | 2026-12-09

namespace App\Http\Controllers\Ia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ia\BuscarPrecedentesIaRequest;
use App\Http\Requests\Ia\CrearDocumentoDesdeBorradorIaRequest;
use App\Http\Requests\Ia\ProyectarBorradorIaRequest;
use App\Http\Requests\Ia\SugerirDocumentoBlancoRequest;
use App\Http\Traits\ApiResponseTrait;
use App\Jobs\Ia\ProyectarBorradorIaJob;
use App\Models\Ia\IaBorradorAuditoria;
use App\Services\Ia\IaAprendizajeContinuoService;
use App\Services\Ia\IaAsistenteService;
use App\Services\Ia\IaDocumentoIntegracionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Controlador de Asistente de IA para el SGDEA OCOBO.
 *
 * Expone endpoints seguros para consulta de precedentes y proyección de respuestas oficiales
 * asistidas por RAG y el modelo LLM local, garantizando privacidad (Ley 1581) y control ABAC.
 */
class IaAsistenteController extends Controller
{
    use ApiResponseTrait;

    protected IaAsistenteService $iaService;

    public function __construct(IaAsistenteService $iaService)
    {
        $this->iaService = $iaService;
    }

    /**
     * Consulta el estado de operatividad de la IA local y la cola de procesamiento.
     */
    public function status(Request $request): JsonResponse
    {
        $estado = $this->iaService->obtenerEstado();

        if (! ($estado['online'] ?? false)) {
            return $this->warningResponse(
                $estado['error'] ?? 'El servicio de IA no se encuentra disponible en este momento.',
                ['online' => false]
            );
        }

        return $this->successResponse(
            $estado['data'],
            'Servicio de IA local operativo.'
        );
    }

    /**
     * Busca y recupera precedentes documentales institucionales con filtro ABAC por jerarquía.
     */
    public function buscarPrecedentes(BuscarPrecedentesIaRequest $request): JsonResponse
    {
        $user = $request->user();
        $consulta = (string) $request->input('consulta');
        $topK = (int) $request->input('top_k', 5);
        $flagHc = (bool) $request->input('flag_hc', false);
        $flagTutela = (bool) $request->input('flag_tutela', false);

        $resultado = $this->iaService->buscarPrecedentes(
            $consulta,
            $topK,
            $user,
            $flagHc,
            $flagTutela
        );

        if (! ($resultado['success'] ?? false)) {
            return $this->warningResponse(
                $resultado['error'] ?? 'No se pudieron recuperar los precedentes documentales.',
                $resultado
            );
        }

        return $this->successResponse(
            $resultado,
            'Precedentes documentales recuperados exitosamente.'
        );
    }

    /**
     * Proyecta un borrador formal de respuesta institucional a partir de un radicado.
     */
    public function proyectarBorradorAsync(ProyectarBorradorIaRequest $request): JsonResponse
    {
        return $this->encolar($request, 'proyeccion');
    }

    /** Persiste la tarea y su mensaje en la misma transacción de la base institucional. */
    private function encolar(Request $request, string $tipo): JsonResponse
    {
        $tenant = config('services.ia.tenant');
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $tenant) || strlen($tenant) > 63 || ! config('services.ia.key')) {
            return $this->serverErrorResponse('Falta configurar el ámbito institucional de IA.');
        }
        $id = (string) Str::uuid();
        $userId = $request->user()->id;
        DB::transaction(function () use ($request, $tenant, $id, $userId, $tipo) {
            DB::table('ia_tareas')->insert([
                'id' => $id,
                'tenant' => $tenant,
                'user_id' => $userId,
                'tipo' => $tipo,
                'estado' => 'pendiente',
                'progreso' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            ProyectarBorradorIaJob::dispatch(
                $userId, $id, $request->validated(), $request->ip(), $request->userAgent(), $tipo, $tenant
            );
        });

        return $this->successResponse([
            'job_id' => $id,
            'estado' => 'pendiente',
            'status_canonico' => 'queued',
            'progreso' => 10,
            'tipo' => $tipo,
        ], 'Borrador encolado.', 202);
    }

    /** Recupera el estado y el resultado únicamente para la sesión propietaria de esta instancia. */
    public function consultarTarea(Request $request, string $id): JsonResponse
    {
        $tarea = DB::table('ia_tareas')->where('id', $id)
            ->where('tenant', config('services.ia.tenant'))->where('user_id', $request->user()->id)->first();
        if (! $tarea) {
            return $this->notFoundResponse('Tarea de IA no encontrada.');
        }

        $estado = $tarea->estado;
        $progreso = (int) ($tarea->progreso ?? match ($estado) {
            'pendiente' => 10,
            'procesando' => 50,
            default => 100,
        });
        $errorMensaje = $tarea->error_mensaje ?? null;

        // Expiración segura para tareas huérfanas que superen la ventana máxima de reserva (780 s)
        if (in_array($estado, ['pendiente', 'procesando'], true)
            && $tarea->created_at !== null
            && now()->diffInSeconds(Carbon::parse($tarea->created_at), true) > 780) {
            $estado = 'timed_out';
            $progreso = 100;
            $errorMensaje = 'Tiempo máximo de espera excedido en la cola de IA.';
            DB::table('ia_tareas')->where('id', $id)
                ->whereIn('estado', ['pendiente', 'procesando'])
                ->update([
                    'estado' => $estado,
                    'progreso' => 100,
                    'ejecucion' => null,
                    'finalizado_at' => now(),
                    'error_mensaje' => $errorMensaje,
                    'updated_at' => now(),
                ]);
        }

        $statusCanonico = match ($estado) {
            'pendiente' => 'queued',
            'procesando' => 'processing',
            'completado' => 'completed',
            'timed_out' => 'timed_out',
            default => 'failed',
        };

        return $this->successResponse([
            'job_id' => $id,
            'estado' => $estado,
            'status_canonico' => $statusCanonico,
            'progreso' => $progreso,
            'tipo' => $tarea->tipo ?? 'proyeccion',
            'tiempo_cola_ms' => $tarea->tiempo_cola_ms !== null ? (int) $tarea->tiempo_cola_ms : null,
            'tiempo_ejecucion_ms' => $tarea->tiempo_ejecucion_ms !== null ? (int) $tarea->tiempo_ejecucion_ms : null,
            'error_mensaje' => $errorMensaje,
            'resultado' => $tarea->resultado === null ? null : decrypt($tarea->resultado),
        ], 'Estado de la tarea.')->header('Cache-Control', 'private, no-store');
    }

    /**
     * Consulta el historial de auditoría de inferencias de IA (ISO 27001).
     */
    public function historialAuditoria(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = IaBorradorAuditoria::query()->recientes();

        // Si no tiene permiso de ver todos los registros de IA, filtrar solo los propios
        if (! $user->can('Asistente IA -> Ver Todos') && ! $user->can('Radicar -> Ver Todos')) {
            $query->paraUsuario($user->id);
        }

        if ($request->filled('estado')) {
            $query->estado((string) $request->input('estado'));
        }

        if ($request->filled('id_radicado')) {
            $query->where('id_radicado', 'like', '%'.$request->input('id_radicado').'%');
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $paginados = $query->paginate($perPage);

        return $this->successResponse(
            $paginados,
            'Historial de auditoría de IA recuperado exitosamente.'
        );
    }

    /**
     * Crea un documento colaborativo en Mi Bandeja a partir del borrador de la IA (F2-04).
     */
    public function crearDocumento(
        CrearDocumentoDesdeBorradorIaRequest $request,
        IaDocumentoIntegracionService $integracionService
    ): JsonResponse {
        $user = $request->user();
        $datos = $request->validated();

        $documento = $integracionService->crearDocumentoColaborativo($datos, $user);

        return $this->createdResponse(
            [
                'id' => $documento->id,
                'titulo' => $documento->titulo,
                'estado' => $documento->estado,
                'radica_reci_id' => $documento->radica_reci_id,
                'created_at' => $documento->created_at->toISOString(),
            ],
            'Documento colaborativo creado exitosamente a partir del borrador institucional.'
        );
    }

    /**
     * Exporta directamente el borrador de IA a un archivo .docx de Word con variables institucionales.
     */
    public function exportarDocx(
        CrearDocumentoDesdeBorradorIaRequest $request,
        IaDocumentoIntegracionService $integracionService
    ) {
        $user = $request->user();
        $datos = $request->validated();

        try {
            $resultado = $integracionService->exportarDocxDesdeBorrador($datos, $user);

            return response()->download(
                $resultado['ruta'],
                $resultado['nombre'],
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                ]
            )->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            return $this->serverErrorResponse(
                'No fue posible exportar el documento Word a partir del borrador.',
                $e->getMessage()
            );
        }
    }

    /**
     * Sugiere un borrador inicial estructurado para un documento en blanco a partir de una frase obligatoria.
     *
     * Soporta memorandos, actas, circulares y oficios con control ABAC, anonimización Ley 1581
     * y trazabilidad en auditoría ISO 27001 sin almacenar texto crudo sensible de la frase.
     *
     * @param  SugerirDocumentoBlancoRequest  $request  Solicitud validada (frase 10–240 chars y tipología)
     */
    public function sugerirDocumentoBlanco(SugerirDocumentoBlancoRequest $request): JsonResponse
    {
        return $this->encolar($request, 'documento_blanco');
    }

    /**
     * Registra si el borrador inicial sugerido fue insertado, editado, regenerado o descartado.
     *
     * @param  Request  $request  Petición con el campo accion (insertado|editado|descartado|regenerado)
     * @param  int  $auditoriaId  Identificador del registro de auditoría
     */
    public function registrarFeedbackDocumentoBlanco(Request $request, int $auditoriaId): JsonResponse
    {
        $validado = $request->validate([
            'accion' => ['required', 'string', 'in:insertado,editado,descartado,regenerado'],
        ], [
            'accion.required' => 'Debe indicar la acción realizada sobre la sugerencia.',
            'accion.in' => 'La acción indicada no es válida. Valores permitidos: insertado, editado, descartado o regenerado.',
        ]);

        $actualizado = $this->iaService->registrarFeedbackAuditoria(
            $auditoriaId,
            $validado['accion'],
            $request->user()?->id
        );

        if (! $actualizado) {
            return $this->notFoundResponse('Registro de auditoría de sugerencia no encontrado.');
        }

        return $this->successResponse(
            [
                'auditoria_id' => $auditoriaId,
                'accion' => $validado['accion'],
            ],
            'Trazabilidad de sugerencia IA actualizada correctamente.'
        );
    }

    /**
     * Retorna las métricas consolidadas del pipeline de aprendizaje continuo (HITL - Human in the Loop).
     *
     * Permite auditar la tasa de adherencia de los funcionarios a los borradores de IA,
     * el volumen de candidatos calificados para Replay Buffer y los descartados por reescritura.
     */
    public function metricasAprendizaje(IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $metricas = $aprendizajeService->obtenerMetricasAprendizaje();

        return $this->successResponse(
            $metricas,
            'Métricas de aprendizaje continuo recuperadas exitosamente.'
        );
    }

    /**
     * Retorna los candidatos SFT capturados (edit_ratio <= 0.40) para el pipeline de Replay Buffer.
     */
    public function candidatosSft(Request $request, IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $limit = $request->integer('limit', 100);
        $resultado = $aprendizajeService->exportarCandidatosSft(null, $limit);

        return $this->successResponse(
            $resultado,
            'Candidatos SFT para Replay Buffer recuperados exitosamente.'
        );
    }

    /**
     * Evalúa un modelo LoRA candidato contra el Golden Test Set a través del Gate de Promoción (F4-04).
     */
    public function gatePromocion(Request $request, IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $reporteCandidato = $request->input('reporte_candidato', []);
        $reporteBaseline = $request->input('reporte_baseline');
        $muestrasTextos = $request->input('muestras_textos', []);

        $decision = $aprendizajeService->evaluarGatePromocion(
            $reporteCandidato,
            $reporteBaseline,
            $muestrasTextos
        );

        if (! ($decision['success'] ?? false) && empty($decision['motivos_bloqueo'])) {
            return $this->serverErrorResponse('Error evaluando el gate de promoción', $decision['error'] ?? null);
        }

        return $this->successResponse(
            $decision,
            'Evaluación del Gate de Promoción LoRA ejecutada correctamente.'
        );
    }

    /**
     * Ejecuta el rollback de emergencia hacia el modelo seguro anterior (F4-04).
     */
    public function rollbackModelo(Request $request, IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $modelo = $request->string('modelo_fallback', 'ocobo-asistente:latest')->toString();
        $motivo = $request->string('motivo', 'Rollback administrativo ejecutado desde interfaz')->toString();

        $resultado = $aprendizajeService->ejecutarRollbackModelo($modelo, $motivo);

        if (! ($resultado['success'] ?? false)) {
            return $this->serverErrorResponse('Error ejecutando el rollback del modelo', $resultado['error'] ?? null);
        }

        return $this->successResponse(
            $resultado,
            'Rollback de modelo ejecutado exitosamente.'
        );
    }

    /**
     * Retorna el diagnóstico de recursos y alertas operativas en tiempo real (F4-05).
     */
    public function monitoreoOperativo(IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $diagnostico = $aprendizajeService->obtenerMonitoreoOperativo();

        return $this->successResponse(
            $diagnostico,
            'Telemetría operativa de IA recuperada exitosamente.'
        );
    }

    /**
     * Ejecuta la rotación y preservación SHA-256 de logs de auditoría mayores a 90 días (F4-05 / ISO 27001).
     */
    public function rotarLogs(Request $request, IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $dias = $request->integer('dias', 90);
        $resultado = $aprendizajeService->rotarLogsAuditoria($dias);

        if (! ($resultado['success'] ?? false)) {
            return $this->serverErrorResponse('Error en rotación de auditoría', $resultado['mensaje'] ?? null);
        }

        return $this->successResponse(
            $resultado,
            'Rotación de auditoría ISO 27001 completada exitosamente.'
        );
    }

    /**
     * Retorna el dictamen periódico de cumplimiento Ley 1581 / Res. 1995 (F4-05).
     */
    public function reportePrivacidad(Request $request, IaAprendizajeContinuoService $aprendizajeService): JsonResponse
    {
        $periodo = $request->input('periodo');
        $limite = $request->integer('limite', 200);

        $reporte = $aprendizajeService->generarReportePrivacidadLey1581($periodo, $limite);

        if (! ($reporte['success'] ?? false)) {
            return $this->serverErrorResponse('Error generando reporte de privacidad', $reporte['error'] ?? null);
        }

        return $this->successResponse(
            $reporte,
            'Reporte de auditoría de privacidad Ley 1581 generado exitosamente.'
        );
    }
}
