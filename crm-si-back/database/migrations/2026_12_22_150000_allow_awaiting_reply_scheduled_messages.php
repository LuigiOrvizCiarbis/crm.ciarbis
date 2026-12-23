<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mensajes que esperan la respuesta del cliente (fuera de las 24 h de WhatsApp):
 * no tienen hora, salen con el primer mensaje entrante.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->timestampTz('scheduled_for')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Los que esperaban respuesta no tienen hora: se cancelan antes de volver a exigirla.
        DB::table('scheduled_messages')->whereNull('scheduled_for')->update([
            'status' => 'cancelled',
            'scheduled_for' => now()->utc(),
        ]);

        Schema::table('scheduled_messages', function (Blueprint $table): void {
            $table->timestampTz('scheduled_for')->nullable(false)->change();
        });
    }
};
