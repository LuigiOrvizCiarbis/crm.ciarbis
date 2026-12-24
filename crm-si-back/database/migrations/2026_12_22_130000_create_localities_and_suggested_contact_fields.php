<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de referencia globales (no por tenant):
 *
 * - localities / neighborhoods: ciudades y sus barrios, para el selector
 *   "busca zona" y para el campo fijo "ciudad" del contacto.
 * - suggested_contact_fields: plantillas de campos por rubro que el owner
 *   suma a su CRM desde Ajustes › Campos › Sugeridos. Sumar un rubro nuevo es
 *   cargar filas acá (vía database/data/suggested_contact_fields.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('localities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('province', 120)->nullable();
            $table->string('country', 2)->default('AR');
            $table->unsignedInteger('population')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
        });

        Schema::create('neighborhoods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('locality_id')->constrained('localities')->cascadeOnDelete();
            $table->string('name', 160);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->unique(['locality_id', 'name']);
            $table->index(['locality_id', 'display_order']);
        });

        Schema::create('suggested_contact_fields', function (Blueprint $table) {
            $table->id();
            $table->string('industry_key', 60);
            $table->string('industry_label', 120);
            $table->unsignedInteger('industry_order')->default(0);
            $table->string('key', 60)->unique();
            $table->string('label', 120);
            $table->string('type', 30);
            $table->json('options')->nullable();
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->index(['industry_order', 'display_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggested_contact_fields');
        Schema::dropIfExists('neighborhoods');
        Schema::dropIfExists('localities');
    }
};
