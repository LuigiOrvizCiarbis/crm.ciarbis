<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zonaprop_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->onDelete('cascade');
            // Perfil público de la inmobiliaria en ZonaProp (/inmobiliarias/<slug>_<id>-inmuebles.html).
            // null: sin configurar o la persona rechazó la inmobiliaria encontrada.
            $table->string('profile_url')->nullable();
            // Sync diario automático.
            $table->boolean('enabled')->default(true);
            // La persona confirmó que la inmobiliaria encontrada es la suya (para
            // la profile_url actual). Sin confirmar, un sync es una búsqueda.
            $table->timestamp('confirmed_at')->nullable();
            $table->string('publisher_name')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('sync_status', 30)->nullable();
            // search: búsqueda inicial que termina esperando confirmación; import: actualización.
            $table->string('sync_mode', 10)->nullable();
            // Quien inició la corrida (recibe la notificación de la búsqueda).
            $table->foreignId('sync_requested_by')->nullable()->constrained('users')->nullOnDelete();
            // Lo encontrado por la búsqueda, para el "¿Es tu inmobiliaria?".
            $table->json('preview')->nullable();
            $table->timestamp('preview_expires_at')->nullable();
            // Identifica la corrida en curso: los jobs de una corrida reemplazada se descartan.
            $table->uuid('sync_run_id')->nullable();
            // Última corrida completada: un aviso se desactiva recién cuando
            // falta en dos corridas seguidas (ver ZonaPropCatalogWriter::deactivateMissing).
            $table->uuid('last_completed_run_id')->nullable();
            // Corrida del actor de Apify que está leyendo los avisos.
            $table->string('apify_run_id', 64)->nullable();
            $table->timestamp('sync_started_at')->nullable();
            // Último avance de la corrida; sin avance por un rato se la considera trabada.
            $table->timestamp('sync_heartbeat_at')->nullable();
            $table->timestamp('sync_finished_at')->nullable();
            $table->json('sync_result')->nullable();
            $table->text('sync_error')->nullable();
            $table->timestamps();

            $table->unique('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zonaprop_configs');
    }
};
