<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial acumulativo del contacto, con autor y fecha en cada entrada:
 * - El historial de etapas usa la tabla opportunity_stage_changes de Lucas (2026_12_18_000000);
 *   antes de unir con main esta migración creaba su propia versión de esa tabla.
 * - notes.kind: la nota común y la llamada registrada ("Llamada") son entradas del mismo historial.
 * - tasks.created_by: quién agendó la tarea (el responsable puede ser otro).
 */
return new class extends Migration
{
    public function up(): void
    {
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
    }
};
