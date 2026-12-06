<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pipelines', function (Blueprint $table): void {
            // null = calificador apagado; 'suggest' | 'auto'.
            $table->string('ai_qualifier_mode', 10)->nullable()->after('is_default');
            $table->text('ai_qualifier_context')->nullable()->after('ai_qualifier_mode');
            // Quién pasó el embudo a automático y si en ese momento cumplía la meta de acierto.
            $table->foreignId('ai_qualifier_auto_enabled_by')->nullable()->after('ai_qualifier_context')->constrained('users')->nullOnDelete();
            $table->timestamp('ai_qualifier_auto_enabled_at')->nullable()->after('ai_qualifier_auto_enabled_by');
            $table->boolean('ai_qualifier_auto_validated')->default(false)->after('ai_qualifier_auto_enabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('pipelines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ai_qualifier_auto_enabled_by');
            $table->dropColumn(['ai_qualifier_mode', 'ai_qualifier_context', 'ai_qualifier_auto_enabled_at', 'ai_qualifier_auto_validated']);
        });
    }
};
