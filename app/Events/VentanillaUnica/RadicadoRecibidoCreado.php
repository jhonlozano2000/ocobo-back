<?php

namespace App\Events\VentanillaUnica;

use App\Models\VentanillaUnica\Recibidos\VentanillaRadicaReci;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * La radicación recibida ya consumió el consecutivo oficial y está confirmada en base de datos
 * (se despacha después del commit, nunca dentro de la transacción).
 *
 * Quien escuche este evento solo puede producir efectos accesorios: el radicado es inmodificable
 * desde el momento en que se emitió su número (AGN), así que ningún listener debe intentar
 * corregirlo ni abortar la operación.
 */
class RadicadoRecibidoCreado
{
    use Dispatchable;

    public function __construct(
        public readonly VentanillaRadicaReci $radicado,
        public readonly ?int $usuarioId,
    ) {}
}
