<?php

// @author Jhon Javer Lozano Arce | 2026-12-09

use App\Jobs\Ia\ProyectarBorradorIaJob;
use App\Models\User;
use App\Services\Ia\IaAsistenteService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$slug = config('services.ia.tenant');
if (! $app->environment('local') || DB::connection()->getDatabaseName() !== 'ocobo_back'
    || ! in_array($slug, ['hospital-espinal', 'hospital-ortega', 'alcaldia-espinal', 'aaa-espinal', 'alcaldia-ortega'], true)
    || ! preg_match('~^http://127\\.0\\.0\\.1:[0-9]{1,5}$~D', config('services.ia.url'))) {
    throw new RuntimeException('Se requiere Laragon local y un ámbito sintético autorizado.');
}
$queue = 'ia-'.$slug;
if (DB::table('ia_jobs')->where('queue', $queue)->exists()) {
    throw new RuntimeException('La cola de ensayo debe estar vacía.');
}
config(['cache.default' => 'array', 'session.driver' => 'array', 'broadcasting.default' => 'null']);
$kernel = $app->make(Kernel::class);
$users = [];
$queueId = null;
$queueUuid = null;
$worker = null;
$marker = 'ia-qa-'.Str::uuid();
$scenario = $argv[1] ?? 'proyeccion';

function verificar(bool $condicion, string $mensaje): void
{
    if (! $condicion) {
        throw new RuntimeException($mensaje);
    }
}

function consultar(Kernel $kernel, string $method, string $path, string $token, ?array $datos = null): array
{
    auth()->forgetGuards();
    $request = Request::create($path, $method, [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], $datos === null ? null : json_encode($datos, JSON_THROW_ON_ERROR));
    $res = $kernel->handle($request);
    $kernel->terminate($request, $res);

    return [$res->getStatusCode(), json_decode($res->getContent(), true)];
}

try {
    foreach (['titular', 'otro'] as $rol) {
        $users[] = User::factory()->create(['email' => "$marker-$rol@concurrency.invalid",
            'password' => bcrypt(Str::random(48)), 'estado' => 1, 'debe_cambiar_password' => false]);
    }
    [$user, $otro] = $users;
    $token = $user->createToken($marker)->plainTextToken;
    $otroToken = $otro->createToken($marker)->plainTextToken;
    $datos = ['id_radicado' => $marker, 'asunto' => 'Capacitación ficticia de archivo',
        'contenido' => 'Solicito el horario de la capacitación ficticia.'];
    $endpoint = '/api/ia-asistente/proyectar-borrador';
    if ($scenario === 'blanco') {
        $endpoint = '/api/ia/sugerir-documento-blanco';
        $datos = ['frase' => 'Preparar invitación ficticia a capacitación de archivo', 'tipo_documento' => 'oficio'];
    }
    $t = hrtime(true);
    [$status, $ack] = consultar($kernel, 'POST', $endpoint, $token, $datos);
    verificar($status === 202, "HTTP de admisión: $status");
    $aceptacion = (hrtime(true) - $t) / 1e9;
    $job = $ack['data']['job_id'];
    $path = '/api/ia-asistente/tareas/'.$job;
    $queueId = DB::table('ia_jobs')->where('queue', $queue)->value('id');
    $queueUuid = json_decode(DB::table('ia_jobs')->where('id', $queueId)->value('payload'), true)['uuid'];
    verificar(consultar($kernel, 'GET', $path, $token)[1]['data']['estado'] === 'pendiente', 'Falta pendiente');
    verificar(consultar($kernel, 'GET', $path, $otroToken)[0] === 404, 'Acceso de usuario ajeno');
    config(['services.ia.tenant' => 'otro-ambito']);
    verificar(consultar($kernel, 'GET', $path, $token)[0] === 404, 'Acceso de otra institución');
    config(['services.ia.tenant' => $slug]);

    $env = ['BROADCAST_CONNECTION' => 'null', 'BROADCAST_DRIVER' => 'null'];
    if ($scenario === 'error') {
        $env['IA_SERVICE_KEY'] = Str::random(48);
    }
    $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'ia', '--queue='.$queue,
        '--sleep=1', '--max-jobs='.($scenario === 'error' ? 2 : 1), '--timeout=720'], base_path(), $env);
    $worker->setTimeout(770)->start();
    $procesando = false;
    do {
        $worker->checkTimeout();
        usleep(400000);
        [$status, $poll] = consultar($kernel, 'GET', $path, $token);
        verificar($status === 200, "HTTP de consulta: $status");
        $estado = $poll['data']['estado'];
        $procesando = $procesando || $estado === 'procesando';
    } while ($worker->isRunning() && ! in_array($estado, ['error', 'completado'], true));
    $worker->wait();
    $total = (hrtime(true) - $t) / 1e9;
    $resultado = $poll['data']['resultado'];
    verificar($estado === ($scenario === 'error' ? 'error' : 'completado'), "Estado final: $estado");
    if ($scenario === 'proyeccion') {
        verificar(! empty($resultado['borrador_respuesta']) && ! $resultado['fallback']
            && $resultado['id_radicado'] === $marker && $resultado['citas'] === [], 'Proyección inválida');
        (new ProyectarBorradorIaJob($user->id, $job, $datos, tenant: $slug))->handle(app(IaAsistenteService::class));
        verificar(DB::table('ia_borradores_auditoria')->where('user_id', $user->id)->count() === 1, 'Publicación duplicada');
    } elseif ($scenario === 'blanco') {
        verificar(! empty($resultado['contenido_estructurado']) && ! empty($resultado['auditoria_id']), 'Documento sin auditar');
    }
    echo json_encode(['tenant' => $slug, 'escenario' => $scenario, 'estado' => $estado,
        'aceptacion_s' => round($aceptacion, 3), 'entrega_s' => round($total, 2),
        'espera_fastapi_s' => isset($resultado['tiempo_cola_ms']) ? round($resultado['tiempo_cola_ms'] / 1000, 2) : null,
        'inferencia_s' => isset($resultado['tiempo_llm_ms']) ? round($resultado['tiempo_llm_ms'] / 1000, 2) : null,
        'procesando_observado' => $procesando, 'fallback' => $resultado['fallback'] ?? null], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if ($worker?->isRunning()) {
        $worker->stop();
    }
    if ($queueId) {
        DB::table('ia_jobs')->where('id', $queueId)->where('queue', $queue)->delete();
    }
    if ($queueUuid) {
        DB::table('failed_jobs')->where('uuid', $queueUuid)->where('queue', $queue)->delete();
    }
    foreach ($users as $fixture) {
        $fixture->tokens()->where('name', $marker)->delete();
        DB::table('ia_borradores_auditoria')->where('user_id', $fixture->id)->delete();
        DB::table('users')->where('id', $fixture->id)->where('email', 'like', $marker.'-%')->delete();
    }
}
