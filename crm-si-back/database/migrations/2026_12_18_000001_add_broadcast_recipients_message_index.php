<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** PostgreSQL cannot create/drop an index concurrently inside a transaction. */
    public $withinTransaction = false;

    /**
     * Las métricas por vendedor descartan los envíos de difusiones con
     * NOT EXISTS sobre message_id; Postgres no indexa las foreign keys solo.
     * Parcial: la mayoría de los destinatarios pendientes o fallidos no tiene mensaje.
     */
    public function up(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';

        DB::statement("CREATE INDEX {$concurrently}IF NOT EXISTS broadcast_recipients_message_id_idx ON broadcast_recipients (message_id) WHERE message_id IS NOT NULL");
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';

        DB::statement("DROP INDEX {$concurrently}IF EXISTS broadcast_recipients_message_id_idx");
    }
};
