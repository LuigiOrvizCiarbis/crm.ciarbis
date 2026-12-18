<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunity_stage_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pipeline_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('to_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            // Vendedor de la oportunidad en el momento del cambio.
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            // Usuario autenticado que hizo el cambio; null en jobs/IA/sistema.
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            // user | ai | ai_accepted | system (Opportunity::STAGE_SET_BY_*); null en el alta.
            $table->string('set_by', 12)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['opportunity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opportunity_stage_changes');
    }
};
