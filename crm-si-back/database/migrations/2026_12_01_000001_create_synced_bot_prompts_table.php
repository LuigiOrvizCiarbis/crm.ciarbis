<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reglas comunes del bot copiadas de Langfuse (langfuse:sync-prompts).
        // Sobreviven a un cache:clear y a una caída de Langfuse.
        Schema::create('synced_bot_prompts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('label');
            $table->text('text');
            $table->unsignedInteger('version');
            $table->timestamps();

            $table->unique(['name', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('synced_bot_prompts');
    }
};
