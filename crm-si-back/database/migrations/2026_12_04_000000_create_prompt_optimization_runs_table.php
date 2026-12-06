<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cada pedido de "Optimizar prompt": el prompt sobre el que se
        // generaron las sugerencias, las sugerencias y qué hizo el cliente
        // con ellas. El prompt base permite detectar que cambió antes de aplicar.
        Schema::create('prompt_optimization_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            $table->text('base_prompt');
            $table->unsignedInteger('replies_with_signals')->default(0);
            $table->json('suggestions')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prompt_optimization_runs');
    }
};
