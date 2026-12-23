<?php

// @author Jhon Javer Lozano Arce | 2026-12-09

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ia_tareas', function (Blueprint $table) {
            if (! Schema::hasColumn('ia_tareas', 'tipo')) {
                $table->string('tipo', 32)->default('proyeccion')->after('user_id');
            }
            if (! Schema::hasColumn('ia_tareas', 'progreso')) {
                $table->unsignedTinyInteger('progreso')->default(0)->after('estado');
            }
            if (! Schema::hasColumn('ia_tareas', 'iniciado_at')) {
                $table->timestamp('iniciado_at')->nullable()->after('ejecucion');
            }
            if (! Schema::hasColumn('ia_tareas', 'finalizado_at')) {
                $table->timestamp('finalizado_at')->nullable()->after('iniciado_at');
            }
            if (! Schema::hasColumn('ia_tareas', 'tiempo_cola_ms')) {
                $table->unsignedInteger('tiempo_cola_ms')->nullable()->after('finalizado_at');
            }
            if (! Schema::hasColumn('ia_tareas', 'tiempo_ejecucion_ms')) {
                $table->unsignedInteger('tiempo_ejecucion_ms')->nullable()->after('tiempo_cola_ms');
            }
            if (! Schema::hasColumn('ia_tareas', 'error_mensaje')) {
                $table->string('error_mensaje', 255)->nullable()->after('tiempo_ejecucion_ms');
            }
            if (! Schema::hasIndex('ia_tareas', 'ia_tareas_tenant_user_estado_idx')) {
                $table->index(['tenant', 'user_id', 'estado'], 'ia_tareas_tenant_user_estado_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ia_tareas')) {
            return;
        }

        Schema::table('ia_tareas', function (Blueprint $table) {
            if (Schema::hasIndex('ia_tareas', 'ia_tareas_tenant_user_estado_idx')) {
                $table->dropIndex('ia_tareas_tenant_user_estado_idx');
            }
            foreach (['tipo', 'progreso', 'iniciado_at', 'finalizado_at', 'tiempo_cola_ms', 'tiempo_ejecucion_ms', 'error_mensaje'] as $col) {
                if (Schema::hasColumn('ia_tareas', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
