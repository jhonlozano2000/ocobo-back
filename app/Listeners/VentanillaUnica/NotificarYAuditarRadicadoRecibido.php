<?php

namespace App\Listeners\VentanillaUnica;

use App\Events\VentanillaUnica\RadicadoRecibidoCreado;
use App\Helpers\AcuseReciboHelper;
use App\Models\Configuracion\ConfigVarias;
use App\Models\VentanillaUnica\Recibidos\VentanillaRadicaHistorialNotificacion;
use App\Traits\VentanillaAuditTrait;

/**
 * Efectos posteriores al commit de la radicación recibida: acuse de recibo al remitente, registro
 * del acuse en el historial de notificaciones y asiento de auditoría (ISO 27001).
 *
 * Corre de forma síncrona dentro de la petición a propósito: `UsersActivityLog::log()` resuelve la
 * sesión activa y la IP desde el request en curso, y encolarlo perdería esa trazabilidad.
 */
class NotificarYAuditarRadicadoRecibido
{
    use VentanillaAuditTrait;

    public function handle(RadicadoRecibidoCreado $event): void
    {
        $radicado = $event->radicado;

        // Un solo acuse de recibo al remitente (con adjuntos según configuración)
        $conAdjuntos = ConfigVarias::getNotificarRadicadoAlTercero();

        if (AcuseReciboHelper::enviar($radicado, 'recibida', $conAdjuntos)) {
            VentanillaRadicaHistorialNotificacion::create([
                'radicado_id' => $radicado->id,
                'tipo' => 'acuse',
                'destinatarios' => [$radicado->tercero?->email],
                'total_enviados' => 1,
                'user_id' => $event->usuarioId,
            ]);
        }

        $this->auditVentanilla($radicado, 'created', $radicado->num_radicado);
    }
}
