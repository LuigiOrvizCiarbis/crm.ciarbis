<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            // Contacto bloqueado desde el CRM: sus mensajes entrantes se
            // descartan y no se le puede escribir por ningún canal.
            $table->timestamp('blocked_at')->nullable();
            // Bloqueos aplicados además en Meta: [{phone_number_id, user}]. El
            // desbloqueo sale de acá aunque después cambien el teléfono o las
            // conversaciones.
            $table->json('whatsapp_blocks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['blocked_at', 'whatsapp_blocks']);
        });
    }
};
