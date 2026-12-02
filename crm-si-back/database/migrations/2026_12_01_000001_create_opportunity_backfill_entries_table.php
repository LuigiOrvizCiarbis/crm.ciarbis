<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respaldo de opportunities:migrate-conversation-pipeline: qué oportunidad creó
 * y a qué chat le quitó la etapa, para poder deshacerlo con --rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunity_backfill_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // Sin FK: el rollback ignora lo que se borró después.
            $table->unsignedBigInteger('conversation_id');
            $table->string('action', 20);
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->unsignedBigInteger('previous_stage_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opportunity_backfill_entries');
    }
};
