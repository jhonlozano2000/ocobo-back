<?php

// @author Jhon Javer Lozano Arce | 2026-12-09

namespace App\Jobs\Ia;

use App\Events\Ia\BorradorIaGenerado;
use App\Models\Ia\IaBorradorAuditoria;
use App\Models\User;
use App\Services\Ia\IaAsistenteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Job asíncrono para proyección de borradores de IA en segundo plano (F2-03).
 *
 * Evita bloqueos de conexiones HTTP durante la inferencia en CPU (100–140 s),
 * registra la auditoría inmutable ISO 27001 y notifica al usuario vía Laravel Reverb.
 */
class ProyectarBorradorIaJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Número de intentos permitidos.
     */
    public int $tries = 2;

    /**
     * Tiempo límite de ejecución en segundos (máximo 720 s).
     */
    public int $timeout = 720;

    public int $backoff = 10;

    /**
     * @param  int  $userId  Usuario que solicita la proyección
     * @param  string  $jobId  UUID identificador de la tarea
     * @param  array  $datos  Parámetros validados de la solicitud
     * @param  string|null  $ipAddress  Dirección IP del cliente para auditoría
     * @param  string|null  $userAgent  User Agent del cliente para auditoría
     */
    public function __construct(
        public int $userId,
        public string $jobId,
        public array $datos,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public string $tipo = 'proyeccion',
        public string $tenant = ''
    ) {
        $this->onConnection('ia')->onQueue('ia-'.$this->tenant);
    }

    /**
     * Ejecuta el trabajo de inferencia y emisión de resultados.
     */
    public function handle(IaAsistenteService $iaService): void
    {
        if ($this->tenant === '' || $this->tenant !== config('services.ia.tenant')) {
            throw new \RuntimeException('El worker no pertenece al ámbito de esta tarea.');
        }
        $ejecucion = (string) Str::uuid();
        $tarea = $this->tarea();
        $registro = (clone $tarea)->first(['created_at']);
        $ahora = now();
        $tiempoColaMs = $registro?->created_at
            ? (int) round(max(0, Carbon::parse($registro->created_at)->diffInMilliseconds($ahora, false)))
            : 0;
        if (! (clone $tarea)->whereIn('estado', ['pendiente', 'procesando'])->update([
            'estado' => 'procesando',
            'progreso' => 50,
            'ejecucion' => $ejecucion,
            'iniciado_at' => $ahora,
            'tiempo_cola_ms' => $tiempoColaMs,
            'updated_at' => $ahora,
        ])) {
            return;
        }

        $user = User::findOrFail($this->userId);
        $tInicio = microtime(true);
        $resultado = $this->tipo === 'documento_blanco'
            ? $iaService->sugerirDocumentoBlanco($this->datos, $user)
            : $iaService->proyectarBorrador($this->datos, $user);
        if (! ($resultado['success'] ?? false) && ($resultado['estado'] ?? '') !== 'ABSTENCION_SIN_PRECEDENTE') {
            throw new \RuntimeException('El motor de IA no completó la solicitud.');
        }

        $tiempoEjecucionMs = (int) round((microtime(true) - $tInicio) * 1000);
        $publicado = DB::transaction(function () use ($iaService, $user, $resultado, $ejecucion, $tInicio, $tarea, $tiempoEjecucionMs) {
            if (! (clone $tarea)->where('ejecucion', $ejecucion)->lockForUpdate()->first()) {
                return false;
            }
            if ($this->tipo === 'documento_blanco') {
                $id = $iaService->registrarAuditoriaBorradorBlanco(
                    $this->datos, $resultado, $user, $this->ipAddress, $this->userAgent
                );
                if ($id === null) {
                    throw new \RuntimeException('No se pudo registrar la auditoría.');
                }
                unset($resultado['contexto_funcionario']);
            } else {
                $id = $this->auditarProyeccion($resultado, $tInicio);
            }
            $resultado['auditoria_id'] = $id;
            $tarea->update([
                'estado' => 'completado',
                'progreso' => 100,
                'ejecucion' => null,
                'finalizado_at' => now(),
                'tiempo_ejecucion_ms' => $tiempoEjecucionMs,
                'error_mensaje' => null,
                'resultado' => encrypt($resultado),
                'updated_at' => now(),
            ]);

            return true;
        });
        if ($publicado) {
            try {
                BorradorIaGenerado::dispatch($this->userId, $this->jobId, ['estado' => 'completado']);
            } catch (\Throwable) {
                Log::warning('Notificación IA no entregada.', ['job_id' => $this->jobId]);
            }
        }
    }

    private function tarea(): Builder
    {
        return DB::table('ia_tareas')->where('id', $this->jobId)
            ->where('tenant', $this->tenant)->where('user_id', $this->userId);
    }

    public function failed(?\Throwable $exception): void
    {
        if ($this->tenant === config('services.ia.tenant')) {
            $msg = $exception?->getMessage() ?? 'Error al procesar la solicitud de IA.';
            $esTimeout = $exception instanceof MaxAttemptsExceededException
                || stripos($msg, 'timeout') !== false
                || stripos($msg, 'timed out') !== false;

            $this->tarea()->whereIn('estado', ['pendiente', 'procesando'])
                ->update([
                    'estado' => $esTimeout ? 'timed_out' : 'error',
                    'progreso' => 100,
                    'ejecucion' => null,
                    'finalizado_at' => now(),
                    'error_mensaje' => $esTimeout
                        ? 'La inferencia de IA excedió el tiempo máximo permitido.'
                        : Str::limit($msg, 240),
                    'updated_at' => now(),
                ]);
        }
    }

    private function auditarProyeccion(array $resultado, float $tInicio): int
    {
        $asunto = (string) ($this->datos['asunto'] ?? '');
        $contenido = (string) ($this->datos['contenido'] ?? '');
        $asuntoHash = hash('sha256', $asunto);
        $promptHash = hash('sha256', $asunto.'|'.$contenido.'|'.json_encode($resultado['citas'] ?? []));

        $auditoria = IaBorradorAuditoria::create([
            'user_id' => $this->userId,
            'id_radicado' => $this->datos['id_radicado'] ?? null,
            'tipo_radicado' => $this->datos['tipo_solicitud'] ?? 'Derecho de Petición',
            'asunto_hash' => $asuntoHash,
            'prompt_hash' => $promptHash,
            'modelo_llm' => $resultado['modelo_usado'] ?? config('services.ia.model', 'qwen2.5:7b-instruct-q4_K_M'),
            'estado' => $resultado['estado'] ?? 'OK',
            'score_confianza' => $resultado['score_confianza'] ?? 0.0,
            'citas_utilizadas' => $resultado['citas'] ?? [],
            'advertencias' => $resultado['advertencias'] ?? [],
            'tokens_verificar' => $resultado['tokens_verificar'] ?? [],
            'borrador_generado' => $resultado['borrador_respuesta'] ?? '',
            'tiempo_retrieval_ms' => $resultado['tiempo_retrieval_ms'] ?? 0.0,
            'tiempo_reranking_ms' => $resultado['tiempo_reranking_ms'] ?? 0.0,
            'tiempo_llm_ms' => $resultado['tiempo_llm_ms'] ?? 0.0,
            'tiempo_total_ms' => $resultado['tiempo_total_ms'] ?? (round((microtime(true) - $tInicio) * 1000, 2)),
            'fallback' => (bool) ($resultado['fallback'] ?? false),
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
        ]);

        return $auditoria->id;
    }
}
