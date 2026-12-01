<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_configs', function (Blueprint $table) {
            // Versión del system_prompt en Langfuse. Null mientras el texto
            // guardado no se publicó allá (lo publica langfuse:sync-prompts).
            $table->unsignedInteger('langfuse_prompt_version')->nullable()->after('system_prompt');
        });
    }

    public function down(): void
    {
        Schema::table('ai_configs', function (Blueprint $table) {
            $table->dropColumn('langfuse_prompt_version');
        });
    }
};
