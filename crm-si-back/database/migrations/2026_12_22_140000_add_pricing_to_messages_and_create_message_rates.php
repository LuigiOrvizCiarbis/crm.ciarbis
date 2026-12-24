<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costo de los mensajes de WhatsApp en Métricas › Mensajes y costos.
 *
 * - messages.template_category: categoría de la plantilla al enviarla (sirve
 *   para estimar cuando Meta todavía no mandó el estado).
 * - messages.pricing_*: el objeto `pricing` que manda Meta en los webhooks de
 *   estado (billable, category, pricing_model, type).
 * - message_rates: tarifa en US$ por país y categoría que el workspace edita
 *   en Ajustes; sin filas se usan las de config/message_rates.php.
 *
 * Columnas nulas sin default: en Postgres es un cambio de catálogo, no
 * reescribe la tabla de mensajes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('template_category', 30)->nullable();
            $table->boolean('pricing_billable')->nullable();
            $table->string('pricing_category', 40)->nullable();
            $table->string('pricing_model', 20)->nullable();
            $table->string('pricing_type', 40)->nullable();
        });

        Schema::create('message_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // ISO 3166-1 alfa-2, o "*" para el resto de los países.
            $table->string('country', 2);
            $table->string('category', 20);
            $table->decimal('price_usd', 10, 4);
            $table->timestamps();

            $table->unique(['tenant_id', 'country', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_rates');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn(['template_category', 'pricing_billable', 'pricing_category', 'pricing_model', 'pricing_type']);
        });
    }
};
