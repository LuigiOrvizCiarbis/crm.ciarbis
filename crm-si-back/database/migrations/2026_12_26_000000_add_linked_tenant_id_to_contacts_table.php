<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            // Workspace que este contacto representa en el workspace de la
            // plataforma. Sin FK a propósito: al purgar el workspace el contacto
            // se conserva y hay que poder encontrarlo para marcarlo "Eliminada".
            $table->unsignedBigInteger('linked_tenant_id')->nullable();
            $table->unique(['tenant_id', 'linked_tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'linked_tenant_id']);
            $table->dropColumn('linked_tenant_id');
        });
    }
};
