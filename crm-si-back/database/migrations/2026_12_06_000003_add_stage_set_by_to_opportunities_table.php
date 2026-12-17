<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opportunities', function (Blueprint $table): void {
            // Origen del último cambio de etapa: user | ai | ai_accepted | system.
            $table->string('stage_set_by', 12)->nullable()->after('pipeline_stage_id');
            $table->timestamp('stage_set_at')->nullable()->after('stage_set_by');
        });
    }

    public function down(): void
    {
        Schema::table('opportunities', function (Blueprint $table): void {
            $table->dropColumn(['stage_set_by', 'stage_set_at']);
        });
    }
};
