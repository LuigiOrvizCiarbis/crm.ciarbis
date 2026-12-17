<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Qué salió mal según el operador que calificó con 👎. Vive en la fila
        // del voto para que el score de Langfuse siga al voto actual: pasar a
        // 👍 lo borra.
        Schema::table('ai_message_feedback', function (Blueprint $table) {
            $table->string('reason', 40)->nullable()->after('rating');
            $table->string('comment', 500)->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('ai_message_feedback', function (Blueprint $table) {
            $table->dropColumn(['reason', 'comment']);
        });
    }
};
