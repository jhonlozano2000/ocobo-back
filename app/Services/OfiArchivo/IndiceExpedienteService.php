<?php

namespace App\Services\OfiArchivo;

use App\Models\OfiArchivo\OfiArchivoExpediente;
use App\Models\OfiArchivo\OfiArchivoExpedienteDocumento;
use App\Models\OfiArchivo\OfiArchivoExpedienteIndice;
use App\Models\OfiArchivo\OfiArchivoExpedienteIndiceVersion;
use App\Models\User;
use App\Services\Firma\TsaService;
use App\Services\ReportesExportService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Índice electrónico del expediente (Acuerdo 003 de 2015 AGN).
 *
 * M08-09: el cierre, el PDF y el XML se construyen con las mismas filas, de modo que el
 * `hash_indice` guardado al cerrar se puede recalcular y comparar contra lo que muestra el índice.
 * Los folios retirados se listan (la foliación no se reutiliza) pero marcados como retirados.
 *
 * B10: además, cada folio deja al incorporarse una fila encadenada en `ofi_archivo_expediente_indice`
 * y cada cierre congela el índice (XML + PDF) en una versión con firma electrónica interna (D2).
 */
class IndiceExpedienteService
{
    private static ?bool $disponible = null;

    /** Las tablas llegan con la migración 2026_10_19_130000. */
    public static function disponible(): bool
    {
        return self::$disponible ??= Schema::hasTable('ofi_archivo_expediente_indice');
    }

    /** Escribe la fila del folio al final de la cadena del índice de su expediente. */
    public function agregar(OfiArchivoExpedienteDocumento $doc): OfiArchivoExpedienteIndice
    {
        // El expediente ya está bloqueado al foliar (creating); en el backfill no hay concurrencia
        $anterior = OfiArchivoExpedienteIndice::where('expediente_id', $doc->expediente_id)
            ->orderByDesc('orden')->value('hash_cadena');
        $doc->loadMissing('documentable');

        $fila = new OfiArchivoExpedienteIndice([
            'expediente_id' => $doc->expediente_id,
            'documento_id' => $doc->id,
            'orden' => $doc->numero_folio,
            'numero_folio' => $doc->numero_folio,
            'tipo_documental_id' => $doc->tipo_documental_id,
            'tipo_documental' => mb_substr((string) ($doc->tipo_documental ?: 'Sin tipo documental'), 0, 200),
            'origen' => mb_substr($this->origen($doc), 0, 255),
            'asunto' => mb_substr((string) $this->asunto($doc), 0, 500) ?: null,
            'fecha_documento' => $doc->fecha_documento ?: null,
            'fecha_incorporacion' => ($doc->fecha_incorporacion ?? $doc->created_at ?? now())->format('Y-m-d H:i:s'),
            'hash_sha256' => $this->hashDocumento($doc),
            'algoritmo' => 'SHA-256',
            'formato' => $doc->formato_archivo ? mb_substr($doc->formato_archivo, 0, 20) : null,
            'tamano_bytes' => $doc->tamano_bytes,
            'hash_anterior' => $anterior,
        ]);
        if (! $doc->activo) {
            $fila->anulado_en = $doc->updated_at ?? now();
            $fila->motivo_anulacion = 'Retirado antes de habilitar la cadena del índice';
        }
        $fila->hash_cadena = self::huella($fila);
        $fila->save();

        return $fila;
    }

    /** El folio retirado sigue en el índice, anulado (la foliación no se reutiliza). */
    public function anular(OfiArchivoExpedienteDocumento $doc, ?string $motivo = null): void
    {
        OfiArchivoExpedienteIndice::where('documento_id', $doc->id)->whereNull('anulado_en')->first()?->update([
            'anulado_en' => now(),
            'motivo_anulacion' => $motivo ? mb_substr($motivo, 0, 500) : 'Retirado del expediente',
            'anulado_por' => Auth::id(),
        ]);
    }

    /** B07: tipificar el folio actualiza el índice sin tocar la cadena. */
    public function actualizarTipo(OfiArchivoExpedienteDocumento $doc): void
    {
        OfiArchivoExpedienteIndice::where('documento_id', $doc->id)->first()?->update([
            'tipo_documental_id' => $doc->tipo_documental_id,
            'tipo_documental' => mb_substr((string) $doc->tipo_documental, 0, 200),
        ]);
    }

    public static function huella(OfiArchivoExpedienteIndice $fila): string
    {
        $datos = [];
        foreach (OfiArchivoExpedienteIndice::CAMPOS_ENCADENADOS as $campo) {
            $valor = $fila->getAttribute($campo);
            $datos[$campo] = $valor instanceof \DateTimeInterface ? $valor->format('Y-m-d H:i:s') : $valor;
        }

        return hash('sha256', ($fila->hash_anterior ?? '').'|'.json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Recorre la cadena del índice: cada fila debe enlazar con la anterior, conservar su huella
     * y la del archivo del folio. Cada documento debe tener una fila con el mismo estado de retiro.
     *
     * @return array{disponible: bool, integra: ?bool, total: int, hash_final: ?string, errores: list<array{numero_folio: ?int, motivo: string}>}
     */
    public function verificarCadena(OfiArchivoExpediente $expediente): array
    {
        if (! self::disponible()) {
            return ['disponible' => false, 'integra' => null, 'total' => 0, 'hash_final' => null, 'errores' => []];
        }

        $filas = OfiArchivoExpedienteIndice::where('expediente_id', $expediente->id)->orderBy('orden')->get();
        $documentos = $expediente->documentos()->with('documentable')->get()->keyBy('id');
        $errores = [];
        $anterior = null;

        foreach ($filas as $fila) {
            if ($fila->hash_anterior !== $anterior) {
                $errores[] = ['numero_folio' => $fila->numero_folio, 'motivo' => 'No enlaza con la fila anterior del índice'];
            }
            if (! hash_equals($fila->hash_cadena, self::huella($fila))) {
                $errores[] = ['numero_folio' => $fila->numero_folio, 'motivo' => 'Los datos de la fila fueron alterados'];
            }
            $doc = $documentos->get($fila->documento_id);
            if (! $doc) {
                $errores[] = ['numero_folio' => $fila->numero_folio, 'motivo' => 'El documento del folio ya no existe'];
            } else {
                if ($doc->activo !== ($fila->anulado_en === null)) {
                    $errores[] = ['numero_folio' => $fila->numero_folio, 'motivo' => $doc->activo
                        ? 'El documento está activo, pero figura retirado en el índice'
                        : 'El documento está retirado, pero figura activo en el índice'];
                }
                if ($fila->hash_sha256 !== $this->hashDocumento($doc)) {
                    $errores[] = ['numero_folio' => $fila->numero_folio, 'motivo' => 'La huella del documento no coincide con la del índice'];
                }
            }
            $anterior = $fila->hash_cadena;
        }

        foreach ($documentos->diffKeys($filas->keyBy('documento_id')) as $doc) {
            $errores[] = ['numero_folio' => $doc->numero_folio, 'motivo' => 'El folio no está en el índice'];
        }

        return [
            'disponible' => true,
            'integra' => $errores === [],
            'total' => $filas->count(),
            'hash_final' => $anterior,
            'errores' => $errores,
        ];
    }

    /**
     * Congela el índice del expediente (ya cerrado) en una versión firmada.
     * Firma electrónica interna (D2): HMAC con la llave de la aplicación sobre las huellas del XML
     * y del PDF, el firmante, la fecha y el código de verificación. El sello de tiempo RFC 3161
     * es opcional (ARCHIVO_INDICE_TSA) y su falla no impide el cierre.
     */
    public function versionar(OfiArchivoExpediente $expediente, User $firmante, string $motivo = 'cierre'): OfiArchivoExpedienteIndiceVersion
    {
        $cadena = $this->verificarCadena($expediente);
        if (! $cadena['disponible'] || ! Schema::hasTable('ofi_archivo_expediente_indice_versiones')) {
            throw ValidationException::withMessages(['indice' => 'No se puede firmar: el índice electrónico o su registro de versiones no está disponible.']);
        }
        if (! $cadena['integra']) {
            $error = $cadena['errores'][0];
            throw ValidationException::withMessages(['indice' => "No se puede firmar el índice. Folio {$error['numero_folio']}: {$error['motivo']}."]);
        }

        $firma = [
            'version' => (int) OfiArchivoExpedienteIndiceVersion::where('expediente_id', $expediente->id)->max('version') + 1,
            'firmante' => trim($firmante->nombres.' '.$firmante->apellidos) ?: 'Usuario #'.$firmante->id,
            'firmado_en' => now()->startOfSecond(),
            'codigo' => self::codigoVerificacion(),
        ];
        $xml = $this->xml($expediente, $firma);
        $pdf = $this->pdf($expediente, $firma);

        $version = new OfiArchivoExpedienteIndiceVersion([
            'expediente_id' => $expediente->id,
            'version' => $firma['version'],
            'motivo' => $motivo,
            'total_folios' => $expediente->documentos()->count(),
            'hash_indice' => $expediente->hash_indice ?: $this->hash($this->filas($expediente)),
            'hash_cadena' => $cadena['hash_final'],
            'xml' => $xml,
            'hash_xml' => hash('sha256', $xml),
            'pdf' => $pdf,
            'hash_pdf' => hash('sha256', $pdf),
            'firma_tipo' => 'electronica_interna',
            'firmado_por' => $firmante->id,
            'firmante' => mb_substr($firma['firmante'], 0, 255),
            'firmado_en' => $firma['firmado_en'],
            'codigo_verificacion' => $firma['codigo'],
        ]);
        $version->firma = self::firmar($version);

        if (ConfiguracionArchivo::indiceConTsa()) {
            try {
                $sello = app(TsaService::class)->solicitarTimestamp($version->hash_xml);
                $version->sello_tiempo = $sello['token'];
                $version->sello_tiempo_fecha = $sello['fecha'];
            } catch (\Throwable $e) {
                Log::warning('Índice del expediente firmado sin sello de tiempo', ['expediente_id' => $expediente->id, 'error' => $e->getMessage()]);
            }
        }

        $version->save();

        app(ExpedienteEventosService::class)->registrar($expediente->id, 'indice_firmado', [
            'version' => $version->version,
            'codigo_verificacion' => $version->codigo_verificacion,
            'hash_xml' => $version->hash_xml,
            'hash_pdf' => $version->hash_pdf,
            'cadena_integra' => $cadena['integra'],
        ]);

        return $version;
    }

    /** @return array{valida: bool, motivo: ?string} */
    public function verificarVersion(OfiArchivoExpedienteIndiceVersion $version): array
    {
        $motivo = match (true) {
            ! hash_equals($version->hash_xml, hash('sha256', (string) $version->xml)) => 'El XML no coincide con su huella',
            ! hash_equals($version->hash_pdf, hash('sha256', (string) $version->pdf)) => 'El PDF no coincide con su huella',
            ! hash_equals($version->firma, self::firmar($version)) => 'La firma no corresponde a la versión',
            default => null,
        };

        return ['valida' => $motivo === null, 'motivo' => $motivo];
    }

    /**
     * Filas del índice en orden de folio.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function filas(OfiArchivoExpediente $expediente): Collection
    {
        return $expediente->documentos()->with('documentable')->orderBy('numero_folio')->get()
            ->map(fn (OfiArchivoExpedienteDocumento $doc) => [
                'numero_folio' => (int) $doc->numero_folio,
                'fecha_documento' => $doc->fecha_documento,
                'fecha_incorporacion' => $doc->fecha_incorporacion?->toDateTimeString(),
                'tipo_documental' => $doc->tipo_documental,
                'origen' => $this->origen($doc),
                'asunto' => $this->asunto($doc),
                'hash_sha256' => $this->hashDocumento($doc),
                'activo' => (bool) $doc->activo,
            ])
            ->values();
    }

    /** Hash SHA-256 del índice; es el valor que se sella en `hash_indice` al cerrar. */
    public function hash(Collection $filas): string
    {
        // Conserva el formato del hash de cierre. La fecha documental queda cubierta
        // por las huellas del PDF y XML versionados.
        $datos = $filas->map(fn (array $fila) => Arr::except($fila, ['fecha_documento']));

        return hash('sha256', json_encode($datos->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array{version: int, firmante: string, firmado_en: \DateTimeInterface, codigo: string}|null  $firma  datos de la versión firmada (B10)
     */
    public function pdf(OfiArchivoExpediente $expediente, ?array $firma = null): string
    {
        $filas = $this->filas($expediente);
        $hashActual = $this->hash($filas);
        $detalles = ['Hash del índice (SHA-256)' => $hashActual];

        if ($expediente->hash_indice) {
            $detalles['Hash sellado al cierre'] = $expediente->hash_indice;
            $detalles['Verificación'] = hash_equals($expediente->hash_indice, $hashActual)
                ? 'El índice coincide con el sellado al cierre.'
                : 'El índice NO coincide con el sellado al cierre.';
        }

        if ($hoja = $this->referenciaHojaControl($expediente)) {
            $detalles['Expediente híbrido'] = "Documentos físicos relacionados en la hoja de control: {$hoja['folios']} folios en {$hoja['tomos']} tomo(s), firmada en el mismo cierre.";
        }

        $cadena = $this->verificarCadena($expediente);
        if ($cadena['disponible']) {
            $detalles['Cadena de integridad'] = $cadena['integra']
                ? "Íntegra ({$cadena['total']} folios), huella final {$cadena['hash_final']}"
                : 'ALTERADA en '.count($cadena['errores']).' punto(s).';
        }

        if ($firma) {
            $detalles['Firma electrónica'] = "Firmado por {$firma['firmante']} el ".$firma['firmado_en']->format('Y-m-d H:i:s')
                ." (versión {$firma['version']} del índice).";
            $detalles['Código de verificación'] = $firma['codigo'];
        }

        $detalles['Generado'] = 'Documento generado automáticamente por el Sistema de Gestión Documental OCOBO el '
            .($firma['firmado_en'] ?? now())->format('Y-m-d H:i').'.';

        return app(ReportesExportService::class)->renderizarPDF([
            'titulo' => 'Índice electrónico de expediente',
            'fecha_generacion' => ($firma['firmado_en'] ?? now())->format('d/m/Y h:i a'),
            'total' => $filas->count(),
            'resumen' => [
                'Dependencia' => $expediente->dependencia_nom ?? $expediente->dependencia?->nom_organico,
                'Serie' => $expediente->serieTrd?->nom,
                'Subserie' => $expediente->subserieTrd?->nom,
                'No. expediente' => $expediente->numero_expediente,
                'Nombre' => $expediente->nombre_expediente,
                'Fecha de apertura' => $expediente->fecha_apertura?->format('Y-m-d'),
                'Estado' => $expediente->estado,
                'Fecha de cierre' => $expediente->fecha_cierre?->format('Y-m-d'),
            ],
            'columnas' => ['Folio', 'Fecha del documento', 'Fecha de incorporación', 'Origen', 'Asunto / Detalle', 'Estado', 'Huella digital (SHA-256)'],
            'datos' => $filas->map(fn ($fila) => [
                'Folio' => $fila['numero_folio'],
                'Fecha del documento' => $fila['fecha_documento'],
                'Fecha de incorporación' => $fila['fecha_incorporacion'],
                'Origen' => $fila['origen'],
                'Asunto / Detalle' => $fila['asunto'] ?: 'Sin asunto',
                'Estado' => $fila['activo'] ? 'Activo' : 'Retirado',
                'Huella digital (SHA-256)' => $fila['hash_sha256'] ?? 'Sin hash registrado',
            ])->all(),
            'detalles' => $detalles,
        ], 'Indice_Expediente_'.$expediente->numero_expediente, 'landscape');
    }

    /** @param  array{version: int, firmante: string, firmado_en: \DateTimeInterface, codigo: string}|null  $firma */
    public function xml(OfiArchivoExpediente $expediente, ?array $firma = null): string
    {
        $filas = $this->filas($expediente);

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><IndiceElectronico/>');
        $exp = $xml->addChild('Expediente');
        $exp->addChild('Numero', htmlspecialchars((string) $expediente->numero_expediente));
        $exp->addChild('Nombre', htmlspecialchars((string) $expediente->nombre_expediente));
        $exp->addChild('Dependencia', htmlspecialchars((string) ($expediente->dependencia_nom ?? $expediente->dependencia?->nom_organico)));
        $exp->addChild('SerieSubserie', htmlspecialchars((string) $expediente->serieTrd?->nom));
        $exp->addChild('Serie', htmlspecialchars((string) $expediente->serieTrd?->nom));
        if ($subserie = $expediente->subserieTrd) {
            $exp->addChild('Subserie', htmlspecialchars((string) $subserie->nom));
        }
        $exp->addChild('Estado', htmlspecialchars((string) $expediente->estado));
        $exp->addChild('FechaApertura', $expediente->fecha_apertura?->format('Y-m-d'));
        $exp->addChild('FechaCierre', $expediente->fecha_cierre?->format('Y-m-d H:i:s'));

        $docs = $xml->addChild('Documentos');
        foreach ($filas as $fila) {
            $d = $docs->addChild('Documento');
            $d->addAttribute('folio', (string) $fila['numero_folio']);
            $d->addAttribute('estado', $fila['activo'] ? 'activo' : 'retirado');
            $d->addChild('FechaDocumento', (string) $fila['fecha_documento']);
            $d->addChild('FechaIncorporacion', (string) $fila['fecha_incorporacion']);
            $d->addChild('TipoDocumental', htmlspecialchars((string) $fila['tipo_documental']));
            $d->addChild('Origen', htmlspecialchars($fila['origen']));
            $d->addChild('Asunto', htmlspecialchars((string) $fila['asunto']));
            $huella = $d->addChild('Huella', (string) $fila['hash_sha256']);
            $huella->addAttribute('algoritmo', 'SHA-256');
        }

        if ($hoja = $this->referenciaHojaControl($expediente)) {
            $nodo = $xml->addChild('HojaControl');
            $nodo->addAttribute('folios', (string) $hoja['folios']);
            $nodo->addAttribute('tomos', (string) $hoja['tomos']);
            $nodo->addAttribute('huella', $hoja['huella']);
        }

        $integridad = $xml->addChild('Integridad');
        $integridad->addChild('HashIndice', $this->hash($filas))->addAttribute('algoritmo', 'SHA-256');
        if ($expediente->hash_indice) {
            $integridad->addChild('HashSelladoCierre', $expediente->hash_indice);
        }
        $cadena = $this->verificarCadena($expediente);
        if ($cadena['disponible']) {
            $nodo = $integridad->addChild('CadenaIndice', (string) $cadena['hash_final']);
            $nodo->addAttribute('estado', $cadena['integra'] ? 'integra' : 'alterada');
            $nodo->addAttribute('folios', (string) $cadena['total']);
        }
        if ($firma) {
            $f = $xml->addChild('Firma');
            $f->addAttribute('tipo', 'electronica_interna');
            $f->addChild('Version', (string) $firma['version']);
            $f->addChild('Firmante', htmlspecialchars($firma['firmante']));
            $f->addChild('Fecha', $firma['firmado_en']->format('Y-m-d H:i:s'));
            $f->addChild('CodigoVerificacion', $firma['codigo']);
        }

        return $xml->asXML();
    }

    private static function firmar(OfiArchivoExpedienteIndiceVersion $version): string
    {
        $datos = implode('|', [
            $version->expediente_id,
            $version->version,
            $version->hash_indice,
            $version->hash_cadena,
            $version->hash_xml,
            $version->hash_pdf,
            $version->firmado_por,
            $version->firmado_en->format('Y-m-d H:i:s'),
            $version->codigo_verificacion,
        ]);

        return hash_hmac('sha256', $datos, hash_hmac('sha256', 'ocobo-indice-expediente', (string) config('app.key')));
    }

    private static function codigoVerificacion(): string
    {
        return 'IE-'.implode('-', str_split(strtoupper(bin2hex(random_bytes(6))), 4));
    }

    /**
     * B19: el índice del híbrido remite a la hoja de control de sus documentos físicos.
     *
     * @return array{folios: int, tomos: int, huella: string}|null
     */
    private function referenciaHojaControl(OfiArchivoExpediente $expediente): ?array
    {
        if ($expediente->soporte !== 'hibrido' || ! HojaControlService::disponible()) {
            return null;
        }
        $hoja = app(HojaControlService::class);
        $tomos = $hoja->tomos($expediente);

        return ['folios' => (int) $tomos->sum('folios'), 'tomos' => $tomos->count(), 'huella' => $hoja->hash($expediente)];
    }

    private function asunto(OfiArchivoExpedienteDocumento $doc): ?string
    {
        return $doc->documentable?->asunto ?? $doc->asunto ?? $doc->detalle;
    }

    /** Hash del folio (documentos cargados) o, si no tiene, el del radicado incorporado. */
    private function hashDocumento(OfiArchivoExpedienteDocumento $doc): ?string
    {
        return $doc->hash_sha256 ?: ($doc->documentable?->hash_sha256 ?: null);
    }

    private function origen(OfiArchivoExpedienteDocumento $doc): string
    {
        $radicado = $doc->documentable?->num_radicado;

        if (str_contains((string) $doc->documentable_type, 'VentanillaRadica')) {
            return 'Radicado: '.($radicado ?? '#'.$doc->documentable_id);
        }

        return $doc->nombre_original ? 'Documento cargado: '.$doc->nombre_original : 'Documento cargado';
    }
}
