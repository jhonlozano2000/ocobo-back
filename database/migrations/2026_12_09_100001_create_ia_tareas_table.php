<?php

// @author Jhon Javer Lozano Arce | 2026-12-09

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ia_tareas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('tenant', 63);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('estado', 16);
            $table->uuid('ejecucion')->nullable();
            $table->longText('resultado')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_tareas');
    }
};
