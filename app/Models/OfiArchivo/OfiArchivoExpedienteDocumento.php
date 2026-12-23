<?php

namespace App\Models\OfiArchivo;

use App\Models\ClasificacionDocumental\ClasificacionDocumentalTRD;
use App\Models\Concerns\RegistraMetricaArchivo;
use App\Models\User;
use App\Services\OfiArchivo\ExpedienteEventosService;
use App\Services\OfiArchivo\IndiceExpedienteService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OfiArchivoExpedienteDocumento extends Model
{
    use HasFactory, RegistraMetricaArchivo;

    protected $table = 'ofi_archivo_expedientes_documentos';

    protected $attributes = ['activo' => true];

    protected $fillable = [
        'expediente_id',
        'tipo',
        'tipo_documental',
        'tipo_documental_id',
        'orden',
        'fecha_documento',
        'asunto',
        'autor',
        'formato_archivo',
        'tamano_bytes',
        'documentable_type',
        'documentable_id',
        'detalle',
        'archivo_path',
        'hash_sha256',
        'nombre_original',
        'activo',
        'fecha_incorporacion',
        'usuario_id',
    ];

    protected $casts = [
        'fecha_incorporacion' => 'datetime',
        'numero_folio' => 'integer',
        'tipo_documental_id' => 'integer',
        'activo' => 'boolean',
    ];

    /**
     * Lógica de Foliación Automática (ISO 27001 - Integridad)
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($doc) {
            // M08-07: un folio nunca se reutiliza. Se cuentan también los documentos inactivos
            // (el índice único uk_expediente_folio los incluye) y se bloquea el expediente
            // para que dos incorporaciones simultáneas no calculen el mismo número.
            OfiArchivoExpediente::whereKey($doc->expediente_id)->lockForUpdate()->first();

            $ultimoFolio = self::where('expediente_id', $doc->expediente_id)
                ->max('numero_folio') ?? 0;
            $doc->numero_folio = $ultimoFolio + 1;

            if (! $doc->fecha_incorporacion) {
                $doc->fecha_incorporacion = now();
            }
        });

        static::created(function ($doc) {
            $doc->expediente->increment('total_folios_elec');

            app(ExpedienteEventosService::class)->registrar($doc->expediente_id, 'incorporacion', array_filter([
                'documento_id' => $doc->id,
                'numero_folio' => $doc->numero_folio,
                'tipo_documental' => $doc->tipo_documental,
                'origen' => $doc->documentable_type ? class_basename($doc->documentable_type).'#'.$doc->documentable_id : null,
                'nombre_original' => $doc->nombre_original,
                'hash_sha256' => $doc->hash_sha256,
            ], fn ($v) => $v !== null));

            // B10: el folio entra a la cadena del índice en la misma transacción que lo folia
            if (IndiceExpedienteService::disponible()) {
                app(IndiceExpedienteService::class)->agregar($doc);
            }
        });

        // No hay boot deleted: delete() override maneja el decremento
    }

    /**
     * Borrado lógico en vez de DELETE físico (ISO 27001 A.12.4.1)
     */
    public function delete()
    {
        $this->expediente->decrement('total_folios_elec');
        $this->update(['activo' => false]);

        app(ExpedienteEventosService::class)->registrar($this->expediente_id, 'retiro', [
            'documento_id' => $this->id,
            'numero_folio' => $this->numero_folio,
        ]);

        if (IndiceExpedienteService::disponible()) {
            app(IndiceExpedienteService::class)->anular($this);
        }

        return true;
    }

    /**
     * Scope: solo documentos activos
     */
    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }

    /** B07: nodo TipoDocumento de la TRD con el que se tipificó el folio. */
    public function tipoDocumental()
    {
        return $this->belongsTo(ClasificacionDocumentalTRD::class, 'tipo_documental_id');
    }

    public function expediente()
    {
        return $this->belongsTo(OfiArchivoExpediente::class, 'expediente_id');
    }

    public function documentable()
    {
        return $this->morphTo();
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * Métricas de archivos: folio con archivo del expediente electrónico.
     */
    public function datosMetricaArchivo(): array
    {
        return [
            'modulo' => 'gestion_archivo',
            'submodulo' => 'expedientes',
            'ruta' => $this->archivo_path,
            'bytes' => $this->tamano_bytes,
            'extension' => $this->formato_archivo,
            'mime' => null,
            'user_id' => $this->usuario_id,
        ];
    }

    /**
     * Un folio retirado (activo = false) deja de contar; los folios incorporados por referencia no tienen archivo.
     */
    public function archivoAlmacenadoMetrica(): bool
    {
        return filled($this->archivo_path) && (bool) $this->activo;
    }
}
