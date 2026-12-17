<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pipeline_stages', function (Blueprint $table): void {
            // "Cuándo entra un lead acá": lo que lee el calificador de IA.
            $table->text('ai_criteria')->nullable()->after('outcome');
            // La IA no mueve leads hacia ni desde esta etapa: solo sugiere.
            $table->boolean('ai_locked')->default(false)->after('ai_criteria');
        });
    }

    public function down(): void
    {
        Schema::table('pipeline_stages', function (Blueprint $table): void {
            $table->dropColumn(['ai_criteria', 'ai_locked']);
        });
    }
};
