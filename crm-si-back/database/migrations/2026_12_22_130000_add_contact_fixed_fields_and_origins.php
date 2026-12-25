<?php

use App\Models\ContactField;
use App\Models\ContactOrigin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contactos (pedido del 22/12):
 *  - Campos fijos (apellido, empresa, puesto, dirección, ciudad, tipo de cliente, cumpleaños):
 *    filas de contact_fields con is_system, valores en custom_data con clave fija. Si el tenant
 *    ya tenía un campo con esa clave se reusa tal cual (mismo tipo y opciones): no se mueve ningún dato.
 *  - Orígenes: canal real (origin_channel_id) u origen manual del tenant (contact_origin_id).
 *  - Vista por defecto de la tabla de Contactos que fija el owner (tenants.contacts_table_layout).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_fields', function (Blueprint $table) {
            $table->boolean('is_system')->default(false)->after('is_unique');
        });

        Schema::create('contact_origins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 80);
            // manual: "Manual" (sólo se renombra) · custom: el resto (se edita y se borra).
            $table->string('kind', 20)->default('custom');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'position']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->foreignId('origin_channel_id')->nullable()->constrained('channels')->nullOnDelete();
            $table->foreignId('contact_origin_id')->nullable()->constrained('contact_origins')->nullOnDelete();
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->json('contacts_table_layout')->nullable();
        });

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            ContactField::ensureFixedFor((int) $tenantId);
            ContactOrigin::ensureDefaultsFor((int) $tenantId);
        }

        // Origen de canal: el canal de la primera conversación del contacto
        // (tenant_id en el filtro para usar conversations_tenant_contact_idx).
        DB::statement(<<<'SQL'
            UPDATE contacts SET origin_channel_id = (
                SELECT conversations.channel_id FROM conversations
                WHERE conversations.tenant_id = contacts.tenant_id
                  AND conversations.contact_id = contacts.id
                  AND conversations.channel_id IS NOT NULL
                ORDER BY conversations.created_at, conversations.id
                LIMIT 1
            )
            WHERE origin_channel_id IS NULL
              AND EXISTS (
                SELECT 1 FROM conversations
                WHERE conversations.tenant_id = contacts.tenant_id
                  AND conversations.contact_id = contacts.id
                  AND conversations.channel_id IS NOT NULL
              )
        SQL);

        // Cargados a mano: al origen "Manual" del tenant.
        DB::statement(<<<'SQL'
            UPDATE contacts SET contact_origin_id = (
                SELECT contact_origins.id FROM contact_origins
                WHERE contact_origins.tenant_id = contacts.tenant_id AND contact_origins.kind = 'manual'
                ORDER BY contact_origins.id
                LIMIT 1
            )
            WHERE origin_channel_id IS NULL AND contact_origin_id IS NULL AND source = 'manual'
        SQL);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('contacts_table_layout');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_origin_id');
            $table->dropConstrainedForeignId('origin_channel_id');
        });

        Schema::dropIfExists('contact_origins');

        Schema::table('contact_fields', function (Blueprint $table) {
            $table->dropColumn('is_system');
        });
    }
};
