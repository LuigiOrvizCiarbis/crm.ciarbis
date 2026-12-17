<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            // Corte general del agente de IA en el canal, sea cual sea el
            // proveedor. No toca ai_autoreply_enabled de las conversaciones:
            // al volver a prenderlo cada chat retoma su propio estado.
            $table->boolean('ai_enabled')->default(true)->after('handoff_whatsapp_alert_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn('ai_enabled');
        });
    }
};
