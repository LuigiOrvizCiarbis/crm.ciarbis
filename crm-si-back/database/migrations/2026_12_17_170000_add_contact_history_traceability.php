<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial acumulativo del contacto, con autor y fecha en cada entrada:
 * - opportunity_stage_changes: cada alta y cada cambio de etapa (de → a), quién y de dónde vino.
 * - notes.kind: la nota común y la llamada registrada ("Llamada") son entradas del mismo historial.
 * - tasks.created_by: quién agendó la tarea (el responsable puede ser otro).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunity_stage_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('pipeline_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('to_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // user | ai | ai_accepted | system, como opportunities.stage_set_by.
            $table->string('source', 12)->default('system');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['contact_id', 'created_at']);
        });

        Schema::table('notes', function (Blueprint $table): void {
            $table->string('kind', 20)->default('note')->after('body');
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
        });
        Schema::table('notes', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('opportunity_stage_changes');
    }
};
