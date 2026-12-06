<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_qualifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pipeline_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('to_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            // moved | suggested | unchanged | low_confidence | failed
            $table->string('outcome', 20);
            // pending | accepted | rejected | expired (solo las sugeridas)
            $table->string('suggestion_status', 10)->nullable();
            // Por qué no se movió sola (ver QualificationPolicy).
            $table->string('suggest_reason', 30)->nullable();
            $table->text('reason')->nullable();
            $table->text('evidence')->nullable();
            // contact | seller | fact
            $table->string('evidence_source', 8)->nullable();
            $table->string('confidence', 6)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('corrected_at')->nullable();
            $table->string('ai_trace_id', 64)->nullable();
            $table->string('ai_observation_id', 64)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'opportunity_id', 'created_at']);
            $table->index(['tenant_id', 'pipeline_id', 'suggestion_status']);
        });

        // Una sola sugerencia pendiente por oportunidad (índice parcial: Postgres y SQLite).
        DB::statement("CREATE UNIQUE INDEX lead_qualifications_one_pending ON lead_qualifications (opportunity_id) WHERE suggestion_status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_qualifications');
    }
};
