<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cada mensaje busca las oportunidades abiertas de su chat (actividad y alta
 * automática): sin este índice es un recorrido de toda la tabla en el webhook.
 */
return new class extends Migration
{
    /** PostgreSQL cannot create or drop indexes concurrently inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS opportunities_conversation_status_idx ON opportunities (conversation_id, status)');

            return;
        }

        Schema::table('opportunities', function (Blueprint $table): void {
            $table->index(['conversation_id', 'status'], 'opportunities_conversation_status_idx');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS opportunities_conversation_status_idx');

            return;
        }

        Schema::table('opportunities', function (Blueprint $table): void {
            $table->dropIndex('opportunities_conversation_status_idx');
        });
    }
};
