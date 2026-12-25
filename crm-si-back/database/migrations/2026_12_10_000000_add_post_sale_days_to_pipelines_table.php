<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pipelines', function (Blueprint $table): void {
            // Días después de una venta en que los mensajes del cliente no abren una oportunidad nueva: son postventa. 0 = siempre abre.
            $table->unsignedSmallInteger('post_sale_days')->default(0)->after('is_default');
        });
    }

    public function down(): void
    {
        Schema::table('pipelines', function (Blueprint $table): void {
            $table->dropColumn('post_sale_days');
        });
    }
};
