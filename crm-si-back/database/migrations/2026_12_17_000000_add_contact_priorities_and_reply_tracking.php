<?php

use App\Models\ContactPriority;
use App\Services\ConversationReplyState;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pestañas "Prioritarios" y "Demorados" de chats:
 * - prioridades del cliente por tenant (4 de sistema + 5 editables por defecto);
 * - contacts.priority_id;
 * - tenants.chat_delay_minutes (X de Demorados, 8 por defecto);
 * - columnas de espera/respuesta en conversations, rellenadas desde los mensajes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_priorities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // baja/media/alta/urgente: fijas, no se renombran ni se borran. Null en las editables.
            $table->string('system_key', 20)->nullable();
            $table->string('name', 40);
            $table->string('color', 20)->default('#64748b');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('goes_to_priority')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'system_key']);
            $table->index(['tenant_id', 'sort_order']);
        });

        Schema::table('contacts', function (Blueprint $table): void {
            $table->foreignId('priority_id')->nullable()->constrained('contact_priorities')->nullOnDelete();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedSmallInteger('chat_delay_minutes')->default(ConversationReplyState::DEFAULT_DELAY_MINUTES);
        });

        Schema::table('conversations', function (Blueprint $table): void {
            // Primer mensaje del cliente sin responder; null si está todo respondido.
            $table->timestamp('awaiting_reply_since')->nullable();
            // Última respuesta enviada al cliente.
            $table->timestamp('last_replied_at')->nullable();
            // Desde cuándo esperaba el cliente cuando llegó esa última respuesta.
            $table->timestamp('last_reply_wait_started_at')->nullable();

            $table->index(['tenant_id', 'awaiting_reply_since']);
            $table->index(['tenant_id', 'last_replied_at']);
        });

        $now = now();
        DB::table('tenants')->orderBy('id')->pluck('id')->chunk(500)->each(function ($tenantIds) use ($now): void {
            $rows = [];
            foreach ($tenantIds as $tenantId) {
                foreach (ContactPriority::defaultRows() as $row) {
                    $rows[] = [...$row, 'tenant_id' => $tenantId, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            DB::table('contact_priorities')->insert($rows);
        });

        app(ConversationReplyState::class)->recomputeAll();
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'awaiting_reply_since']);
            $table->dropIndex(['tenant_id', 'last_replied_at']);
            $table->dropColumn(['awaiting_reply_since', 'last_replied_at', 'last_reply_wait_started_at']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('chat_delay_minutes');
        });

        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('priority_id');
        });

        Schema::dropIfExists('contact_priorities');
    }
};
