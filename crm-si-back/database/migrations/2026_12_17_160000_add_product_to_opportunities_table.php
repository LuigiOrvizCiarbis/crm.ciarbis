<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Producto de la oportunidad, cargado a mano desde el chat ("producto y precio"):
 * texto libre o un producto del catálogo. El precio sigue siendo `value`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opportunities', function (Blueprint $table): void {
            $table->foreignId('product_id')->nullable()->after('value')->constrained('products')->nullOnDelete();
            $table->string('product_name')->nullable()->after('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('opportunities', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('product_name');
        });
    }
};
