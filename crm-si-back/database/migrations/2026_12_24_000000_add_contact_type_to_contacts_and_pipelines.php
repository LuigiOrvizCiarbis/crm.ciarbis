<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->string('contact_type', 10)->default('lead');
            // system: lo puso una oportunidad ganada; manual: una persona. Null: nunca cambió.
            $table->string('contact_type_set_by', 10)->nullable();
            $table->date('customer_since')->nullable();
            // Tipo manual (p. ej. "Otro") que una venta pisó: vuelve si la venta se deshace.
            $table->string('contact_type_before_customer', 10)->nullable();
            $table->index(['tenant_id', 'contact_type']);
        });

        Schema::table('pipelines', function (Blueprint $table): void {
            $table->boolean('converts_to_customer')->default(false);
        });

        // Si la venta convirtió en cliente se fija al ganarla: cambiar después
        // la opción del embudo no reescribe ventas pasadas.
        Schema::table('opportunities', function (Blueprint $table): void {
            $table->boolean('converts_customer')->default(false);
        });

        // Ganar en el embudo predeterminado convierte en cliente; en los demás
        // (reclamos, postventa) lo activa el tenant. Los contactos existentes
        // no se tocan (cada negocio marca a sus clientes a mano), pero sus
        // ventas ganadas quedan registradas como hechos que convierten.
        DB::table('pipelines')->where('is_default', true)->update(['converts_to_customer' => true]);
        DB::table('opportunities')
            ->where('status', 'won')
            ->whereIn('pipeline_id', DB::table('pipelines')->where('converts_to_customer', true)->select('id'))
            ->update(['converts_customer' => true]);
    }

    public function down(): void
    {
        Schema::table('opportunities', function (Blueprint $table): void {
            $table->dropColumn('converts_customer');
        });

        Schema::table('pipelines', function (Blueprint $table): void {
            $table->dropColumn('converts_to_customer');
        });

        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'contact_type']);
            $table->dropColumn(['contact_type', 'contact_type_set_by', 'customer_since', 'contact_type_before_customer']);
        });
    }
};
