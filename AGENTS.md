# AGENTS.md — OCOBO Backend

## Stack
- PHP 8.1+, Laravel 12, Sanctum 4.2 (SPA cookies, NO JWT), Spatie Permission v6, Laravel Reverb
- Base de datos: MySQL vía Laragon

## Dev Commands
```bash
composer run pint          # Laravel Pint (PSR-12)
composer run test          # PHPUnit
php artisan test --filter=NombreClase   # Test específico
php artisan route:list     # Ver rutas registradas
composer run cache-clear   # php artisan optimize:clear
```

## Arquitectura por Módulo
```
routes/{modulo}.php → Controllers/{Modulo}/ → Requests/{Modulo}/ → Models/{Modulo}/ → Services/ → Resources/
```

Reglas fijas:
- Rutas específicas SIEMPRE antes de `Route::apiResource()` (si no, Laravel las interpreta como `{id}`)
- Prefijo URL: `api/<modulo>` registrado en `RouteServiceProvider`
- Controladores usan `ApiResponseTrait` (respuesta: `{status, success, message, data|errors}`)
- Form Requests en español con `rules()`, `messages()`, `attributes()`
- Transacciones: `DB::beginTransaction()` + `try/catch` + `DB::rollBack()` en toda operación multi-tabla

## Estandarización de Respuestas de API y Códigos de Error (ApiResponseTrait)
> [!IMPORTANT]
> **REGLA ESTRICTA DE CONTROLADORES**:
> Está **ESTRICTAMENTE PROHIBIDO** usar `return response()->json(...)` de forma directa en cualquier controlador de la API.
> **Todas las respuestas de API DEBEN emitirse exclusivamente mediante los métodos de `App\Http\Traits\ApiResponseTrait.php`**.
> Cada controlador debe incluir `use ApiResponseTrait;`.
> Las respuestas devuelven siempre la estructura uniforme `{status: bool, success: bool, message: string, data?: mixed, errors?: mixed}`.
> Si se retorna un paginador (`LengthAwarePaginator` / `Paginator`), `$this->successResponse($paginator)` extrae automáticamente los items a `data` y agrega los metadatos a `pagination` (`total`, `per_page`, `current_page`, `last_page`).

Cada código de estado HTTP se mapea de forma semántica con el tipo de Toast mostrado en el frontend:

| Código HTTP | Significado REST / Negocio | Método en `ApiResponseTrait` | Toast Frontend (`toastr.js`) | Color / Tipo |
|---|---|---|---|---|
| **200** | Operación exitosa | `$this->successResponse($data, $message)` | `toastSuccess` | 🟢 Verde |
| **201** | Recurso creado exitosamente | `$this->createdResponse($data, $message)` | `toastSuccess` | 🟢 Verde |
| **204** | Sin contenido / Eliminación silenciosa | `$this->noContentResponse()` | — | — |
| **400** | Solicitud incorrecta / Parámetros inválidos | `$this->badRequestResponse($message, $error)` | `toastWarning` | 🟡 Amarillo |
| **401** | No autenticado / Sesión expirada | `$this->unauthorizedResponse($message)` | `toastWarning` + redirect login | 🟡 Amarillo |
| **403** | Sin permisos / Acceso prohibido | `$this->forbiddenResponse($message)` | `toastWarning` | Amarillo |
| **404** | Registro o entidad no encontrada | `$this->notFoundResponse($message)` | `toastInfo` | 🔵 Azul |
| **409** | Conflicto de concurrencia o estado | `$this->conflictResponse($message, $error)` | `toastWarning` | 🟡 Amarillo |
| **422** | Validación / Regla de negocio no cumplida | `$this->validationResponse($errors, $msg)` / `$this->warningResponse($msg)` | `toastWarning` | 🟡 Amarillo |
| **429** | Límite de peticiones superado | `$this->tooManyRequestsResponse($message)` | `toastWarning` | 🟡 Amarillo |
| **500** | Error interno no controlado del servidor | `$this->serverErrorResponse($message, $error)` | `toastError` | 🔴 Rojo |

**Reglas de negocio para respuestas:**
- La selección del color del toast se centraliza exclusivamente en `src/utils/toastr.js` del frontend. El backend conserva códigos HTTP semánticos y mensajes específicos mediante `ApiResponseTrait`; nunca cambiar un 403 por 422 o 200 para alterar el color. Errores de API: `toastFromError`; 400/401/403/409/422/429 amarillo, 404 informativo, 5xx rojo y 2xx éxito.
- **Prohibido `response()->json()` directo**: Reemplazar todo `return response()->json(...)` por el método semántico correspondiente del trait.
- **Paginadores de Laravel**: Pasar directamente la instancia paginada a `$this->successResponse($paginados, '...')`; el trait desacopla `items()` en `data` y agrega el bloque `pagination` preservando compatibilidad completa con el frontend.
- **Validaciones de Formulario (HTTP 422)**: El campo `message` NUNCA debe ser un texto genérico estático como `"Error de validación."`. Debe contener siempre el primer error puntual de la validación (ej. `"El número de documento ya está en uso."`) para que el toast muestre el problema de inmediato, manteniendo el mapa completo en `errors`.
- **Reglas de Negocio / Advertencias (HTTP 422)**: Cuando una acción no pueda completarse por una regla del negocio (ej. *"El documento ya fue firmado"*, *"El usuario ya es responsable"*), retornar `warningResponse(...)` (HTTP 422) para que se muestre como advertencia (warning) y no como error de servidor 500.
- **Errores no controlados (HTTP 500)**: En los bloques `catch (\Exception $e)`, usar `$this->serverErrorResponse($mensaje, $e->getMessage())`. NUNCA retornar 500 manualmente con `response()->json(..., 500)`.


## Módulos (routes/*.php)
- `ventanilla-recibida.php` — Radicados recibidos (~30 endpoints con rate limiting diferenciado: api, radicacion, uploads, search)
- `ventanilla-enviada.php` — Radicados enviados
- `ventanilla-interno.php` — Radicados internos
- `ventanilla-pqrs.php` — PQRSD vinculados a radicados recibidos
- `configuracion.php` — Configuración general, listas, servidores
- `controlAcceso.php` — Usuarios, roles, permisos
- `clasifica_documental.php` — TRD (Series, Subseries, Tipos Documentales)

## Flujo Crítico: Radicado Recibido → PQRSD
- `VentanillaRadicaReciController@store()` crea radicado + PQRS en **misma transacción atómica**
- Si `crear_pqrs=true` → `PqrsService::crearDesdeRadicado()` se ejecuta dentro de la transacción
- **Estado:** ✅ HABILITADO - código PQRS activo desde 2026-06-03
- Si falla creación de PQRS → rollback automático del radicado (atomicidad garantizada)
- Relación: `VentanillaRadicaReci hasOne VentanillaPqrs` via `ventanilla_radica_reci_id`
- La PQRS hereda datos del tercero, asunto y clasificación documental del radicado
- Plazos de respuesta según tipo PQRS (Petición 15d, Tutela 2d, etc.)
- **Request validation:** `StoreRadicadoReciboRequest` valida `crear_pqrs`, `tipo_pqrs_id`, `prioridad` cuando `crear_pqrs=true`
- **Response:** incluye `data.radicado` y `data.pqrs` (null si no se creó PQRS)
- **Cache:** se limpian ambos caches `ventanilla_recibidos_estadisticas` y `ventanilla_pqrs_estadisticas`

## ABAC (Attribute-Based Access Control)
- Policies en `app/Policies/` verifican con `$user->hasPermissionTo()`
- Middleware `can:` en rutas (ej: `can:Radicar -> Cores. Recibida -> Crear`)
- Scopes locales en modelos para filtros comunes (`scopeActivo`, `scopeEstadoTrabajo`, `scopeVencidos`)
- **✅ ABAC Jerárquico Automático** implementado desde 2026-06-03:
  - Trait `AbacHierarquico` en `app/Traits/AbacHierarquico.php`
  - Modelos: `VentanillaRadicaReci`, `VentanillaRadicaReciOptimizedView`
  - Scopes: `paraUsuario()`, `paraMiDependencia()`, `paraMisSubordinados()`, `conPermisoJerarquico()`
  - Filtrado automático por jerarquía organizacional (cod_organico)
  - Usuarios ven: sus propios registros + registros de su dependencia + subordinados
  - Permiso especial `Radicar -> Ver Todos` bypassa filtrado ABAC
  - Tests de integración en `tests/Feature/VentanillaUnica/FlujoPqrsAtomicTest.php`

## Flujo de Pase y Transferencia de Custodio (Recibidos e Internos)
- **Servicios Atómicos:** `PaseHistorialService` y `PaseHistorialInternoService`.
- **Regla de Negocio (Opción 1):**
  - Cada radicado posee funcionarios con un solo cargo activo asignado (`users_cargos`).
  - Al realizar un **Pase**, el funcionario que transfiere se desvincula de los responsables activos (`ventanilla_radica_reci_responsa` / `ventanilla_radica_interno_responsa`).
  - Si el funcionario que realiza el pase es el **custodio** (`custodio = 1`), la condición de custodia se hereda y transfiere automáticamente al nuevo responsable asignado (`custodio = 1`). Si no es custodio, se asigna con `custodio = 0`.
  - Se registra el evento en la tabla histórica (`ventanilla_radica_reci_pase_historial` / `ventanilla_radica_interno_pase_historial`).
- **Validaciones Preventivas:**
  - Endpoint rechaza con `HTTP 422` si se intenta transferir a uno mismo o a un usuario que ya es responsable activo.
  - El frontend excluye dinámicamente mediante `excludeIds` al usuario logueado y a los responsables actuales.

## Correspondencia Interna (VentanillaRadicaInterno)
- **Autorización Dual y Contextual de Consulta (Ventanilla Única vs Mi Bandeja):**
  - Los endpoints de consulta y detalle (`show`, `lineaTiempo`, sub-recursos de `responsables`, `destinatarios`, `proyectores`, `firmantes`, `respuestas`, archivos `digital` y `adjuntos`) admiten acceso tanto para usuarios con permiso de Ventanilla (`Radicar -> Cores. Interna -> Mostrar`) como para usuarios de bandeja personal (`Mi Bandeja - Internos -> Ver`).
  - Cuando un usuario no posee el rol/permiso de ventanilla pero sí el de bandeja (`Mi Bandeja - Internos -> Ver`), el modelo `VentanillaRadicaInterno` evalúa la autorización contextual mediante el método `tieneAccesoUsuario($user)`.
  - Se autoriza la lectura si el usuario es: creador, responsable activo, destinatario, proyector, firmante, o funcionario dentro de la jerarquía organizacional del usuario consultante (jefe de dependencia/oficina). Si no cumple ninguna de estas condiciones, se rechaza con `HTTP 403`.
  - El permiso `can:... -> Editar` se reserva estrictamente para endpoints de mutación (`POST`, `PUT`, `DELETE`).
- **Detalle de Radicados Internos (`show`):**
  - Incluye documentos relacionados (`getDocumentosRelacionados(true)`), información de clasificación documental con jerarquía, responsables, custodios, estado de trabajo y URL pública/firmada de archivo digital (`getUrlArchivoDigital()`).
  - El método de URL para el archivo digital principal debe invocarse vía `$this->getUrlArchivoDigital()` y no mediante llamadas sin argumentos a `$this->getArchivoUrl()`.
- **Firma Electrónica e Integridad Transversal:**
  - El modelo `VentanillaRadicaInterno` implementa la relación polimórfica `firmaEventos()` (`morphMany(FirmaEvento::class, 'documentable')`).
  - El servicio `FirmaValidacionService` y el controlador `FirmaValidacionController` validan la integridad verificando el `hash_firmado` del último `FirmaEvento` contra el `hash_sha256` actual del documento. Si no existe evento de firma, se retorna HTTP 404 con mensaje explicativo.
- **Mi Bandeja Internos (Ordenamiento de Consultas):**
  - El endpoint de listado (`/api/mi-bandeja/internos/mis-radicados`) aplica ordenamiento descendente explícito por fecha de creación e id: `$query->orderBy('created_at', 'desc')->orderBy('id', 'desc');` para garantizar estabilidad y coherencia cronológica en la bandeja personal.

## Convenciones
- Modelos: `$fillable`, relaciones Eloquent explícitas, scopes para filtros
- Archivos: usar `ArchivoHelper` (no manipular `Storage` directamente)
- Hash SHA-256 para integridad documental (campo `hash_sha256`)
- Códigos de verificación: 10 dígitos con `random_int()`
- Notificaciones: `AcuseReciboHelper` + Mails (RadicadoNotification, PqrsNotificacionEmail)
- Eventos en tiempo real: Laravel Reverb para broadcasting
- **Vuexy Badges**: API Resources deben incluir `vuexy_badges` con clases semánticas:
  - Estados PQRS: `badge-light-warning` (Pendiente), `badge-light-info` (En Trámite), `badge-light-success` (Respondida), `badge-light-danger` (Vencida)
  - Prioridades: `badge-light-success` (Normal), `badge-light-warning` (Urgente), `badge-light-danger` (Tutela)
  - Vencimiento: `badge-light-danger` (Crítico ≤2d), `badge-light-warning` (Urgente ≤5d), `badge-light-info` (En término)
- **Documentación de Código (PHPDoc / DocBlocks)**:
  - Métodos en Controllers, Services, Repositories y Helpers deben incluir PHPDoc explicando el propósito del negocio (el *por qué*), parámetros `@param`, tipo de retorno `@return`, y excepciones lanzadas `@throws`.
  - En Models: documentar propiedades mágicas (`@property`), relaciones (`@method`) y scopes para permitir autocompletado estático y claridad de negocio.

## Testing
- Decisión del usuario (20/11/2026): no crear ni recrear entornos o bases aisladas de Ocobo. Se eliminaron `ocobo_back_testing`, `ocobo_scratch_m1913` y `phpunit.scratch.local.xml`. Esta decisión sustituye las instrucciones históricas de usar scratch.
- Autorización del usuario (20/11/2026): ejecutar integración de Workflows sobre `ocobo_back` con rollback, sin crear BD/entornos aislados. `phpunit.xml` apunta a desarrollo; usar `php vendor/phpunit/phpunit/phpunit --testsuite Workflows`.
- `DevelopmentDatabaseGuard` se valida antes de `parent::setUp()`: permite exclusivamente las 228 clases Feature enumeradas en `tests/Support/AuditedDevelopmentTests.php`, siempre con `DatabaseTransactions`; rechaza RefreshDatabase, DatabaseMigrations y DatabaseTruncation. Verifica MySQL/InnoDB, bloquea DDL y escrituras sin transacción. La suite Unit comprueba la integridad de todo el inventario. No habilitar automáticamente clases o namespaces nuevos ni retirar las barreras para hacer pasar pruebas.
- No ejecutar `migrate:fresh`, truncados ni restauraciones para preparar pruebas. Las pruebas de archivos usan Storage::fake; correo y broadcasting usan drivers sin salida externa. El rollback conserva filas; los contadores autoincrementales pueden avanzar por las inserciones temporales.
- PHPUnit v11 (Unit + Feature en `tests/Unit/` y `tests/Feature/`)
- `phpunit.xml`: `APP_ENV=testing`, `CACHE_DRIVER=array`, `QUEUE_CONNECTION=sync`
- DB_DATABASE=ocobo_back; DB_CONNECTION heredada de desarrollo (MySQL, no sqlite)
- Spatie Permission: requiere ejecutar seeds antes de tests de autorización
- Usar `DatabaseTransactions` trait para rollback automático entre tests
- Concurrencia real: `php tests/Concurrency/workflows.php` ejecuta cinco escenarios con ocho procesos/conexiones cada uno. No se incluye en PHPUnit: requiere fixtures confirmados visibles entre procesos. Crea un usuario y flujos con marcador aleatorio, limpia exclusivamente sus propios IDs y compara huella de las 140 tablas antes/después (AUTO_INCREMENT puede avanzar). No modifica ni desactiva DevelopmentDatabaseGuard. No crear una BD ni entorno aparte para este runner. Informe local ignorado por Git: `storage/logs/workflows-concurrency.json`.
- Certificación completa: `php vendor/phpunit/phpunit/phpunit --log-junit storage/logs/backend-certificacion.xml`. `Tests\TestCase` configura caché/limitador/sesión array, correo simulado, Storage::fake para los discos configurados, broadcasting null y rechazo de HTTP sin mock. La autorización de canales prueba Reverb localmente y vuelve a null antes de emitir eventos. Las alertas globales deben comprobar los destinatarios creados por el test, sin asumir que la BD está vacía. ExportarDocumentoTest descubre pdftotext en PATH/Laragon o mediante `PDFTOTEXT_BINARY`; no omitir esa validación en certificación.

## Archivos de Configuración Clave
- `.env` — `APP_URL=http://ocobo.test`, `SANCTUM_STATEFUL_DOMAINS=ocobo.test:3000`, `SESSION_DRIVER=cookie`
- `routes/ventanilla-recibida.php` — rate limits: `api` (120/min), `radicacion` (30/min), `uploads` (10/min), `search` (30/min)
- `.cursor/rules/` — ~20 reglas MDC detalladas (estructura módulo, naming, tests, migraciones, rutas, archivos, modelos)

## Mi Bandeja — Documentos Colaborativos (TempDocumentosRecibidos)

### Estructura
```
routes/mi-bandeja-temp-recibidos.php
├── Models/MiBandeja/TempDocumentosRecibidos/
│   ├── Documento.php          # Modelo principal con config de página, estados, roles
│   ├── Contenido.php          # Contenido Yjs con hash SHA256
│   ├── Version.php            # Control de versiones (máx 50 por doc)
│   ├── Comentario.php         # Comentarios anidados con selección de texto
│   ├── Cursor.php             # Cursores en tiempo real
│   ├── DocumentoUsuario.php   # Relación usuario-rol (firmante, responsable, proyector)
│   └── Sugerencia.php         # Modo revisión/track changes (nuevo)
├── Controllers/MiBandeja/TempDocumentosRecibidos/
│   ├── DocumentoController    # CRUD + sincronización + versiones + config página
│   ├── VersionController      # Listar, mostrar, comparar, restaurar versiones
│   ├── ComentarioController   # CRUD + resolver/desresolver comentarios
│   ├── CursorController       # Obtener/actualizar cursores
│   ├── SugerenciaController   # CRUD + aceptar/rechazar sugerencias (nuevo)
│   ├── DocumentoExportController  # Exportar a PDF, DOCX, HTML, TXT
│   └── DocumentoImportController  # Importar desde DOCX, HTML, TXT
├── Services/MiBandeja/TempDocumentosRecibidos/
│   ├── DocumentoExportService # Exportación con PhpWord + DomPDF
│   ├── DocumentoImportService # Importación con conversión a TipTap/Yjs
│   └── CursorService          # Gestión de cursores
├── Events/MiBandeja/TempReci/
│   ├── ContenidoActualizado   # Broadcast de cambios de contenido
│   ├── UsuarioConectado       # Broadcast de conexión
│   ├── UsuarioDesconectado    # Broadcast de desconexión
│   ├── ComentarioCreado       # Broadcast de nuevo comentario
│   └── CursorActualizado      # Broadcast de movimiento de cursor
└── Resources/MiBandeja/TempReci/
    ├── DocumentoResource      # JSON con estadísticas integradas
    └── (otros resources)
```

### Funcionalidades Implementadas
- **Configuración de página**: tamaños (a4, carta, legal, oficio), orientación, márgenes, columnas, header/footer
- **Estados**: borrador → en_revision → firmado
- **Roles**: firmante, responsable, proyector (con colores diferenciados)
- **Sincronización Yjs**: contenido CRDT con hash SHA256 para detección de cambios
- **Versionado**: automático cada 5 min o cambios >100 chars, máximo 50 versiones por documento
- **Diff entre versiones**: endpoint GET `/documentos/{doc}/versiones/{vA}/comparar/{vB}`
- **Comentarios**: anidados, con selección de texto, resolución/desresolución
- **Sugerencias (modo revisión)**: inserción, eliminación, reemplazo, formato - aceptables/rechazables
- **Exportación**: PDF (DomPDF), DOCX (PhpWord), HTML, TXT
- **Importación**: DOCX, HTML, TXT → conversión automática a formato TipTap/Yjs
- **Cursores en tiempo real**: posición + selección, limpieza automática de inactivos
- **Rate limiting**: `documentos` (120/min), `sincronizacion` (60/min)

### Rutas Clave
```
GET    /comunicaciones-recibidas/documentos                    # Listar
POST   /comunicaciones-recibidas/documentos                    # Crear
GET    /comunicaciones-recibidas/documentos/{doc}              # Mostrar
PUT    /comunicaciones-recibidas/documentos/{doc}              # Actualizar
DELETE /comunicaciones-recibidas/documentos/{doc}              # Eliminar
POST   /comunicaciones-recibidas/documentos/{doc}/sincronizar  # Sync Yjs
PATCH  /comunicaciones-recibidas/documentos/{doc}/configuracion # Config página
POST   /comunicaciones-recibidas/documentos/{doc}/versiones    # Crear versión
GET    /comunicaciones-recibidas/documentos/{doc}/versiones/{vA}/comparar/{vB} # Diff
POST   /comunicaciones-recibidas/documentos/{doc}/versiones/{v}/restaurar # Restaurar
POST   /comunicaciones-recibidas/documentos/{doc}/sugerencias  # Crear sugerencia
POST   /comunicaciones-recibidas/documentos/{doc}/sugerencias/{s}/aceptar # Aceptar
POST   /comunicaciones-recibidas/documentos/{doc}/sugerencias/{s}/rechazar # Rechazar
GET    /comunicaciones-recibidas/documentos/{doc}/exportar/{formato} # Exportar
POST   /comunicaciones-recibidas/documentos/importar           # Importar archivo
```

### Reglas de Negocio
- Solo el creador puede eliminar documentos
- Solo el creador puede asignar usuarios
- Editores (firmante, responsable, proyector) pueden sincronizar contenido
- Versiones se crean automáticamente si: primera versión, >5 min desde última, o cambio >100 chars
- Sugerencias pendientes pueden aplicarse al contenido al ser aceptadas
- Cursores inactivos (>60 seg sin actividad) se limpian automáticamente
- Todas las operaciones multi-tabla usan `DB::transaction()`

## Mi Bandeja — Grupos Colaborativos (MiBandejaTemp)
- **Vinculación Polimórfica de Radicado**:
  - `mi_bandeja_temp` vincula radicados mediante `radicado_id` y `radicado_tipo` (`recibido`, `enviado`, `interno`).
  - No debe poseer foreign key rígida en base de datos hacia `ventanilla_radica_reci` (eliminada en migración `2026_10_01_160551_drop_foreign_radicado_id_on_mi_bandeja_temp`).
  - La integridad referencial se garantiza dinámicamente en el Form Request (`StoreMiBandejaTempRequest`) validando contra la tabla correspondiente (`ventanilla_radica_internos`, `ventanilla_radica_reci` o `ventanilla_radica_envia`).
  - El modelo `MiBandejaTemp` resuelve la relación mediante el accessor `getRadicadoAttribute()`.
