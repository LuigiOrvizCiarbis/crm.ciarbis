<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Moneda del valor estimado de cada oportunidad (AR$ o US$). Sin conversión:
     * los montos de una moneda no se suman con los de la otra. Las existentes
     * quedan en pesos, que es lo que venían mostrando.
     */
    public function up(): void
    {
        Schema::table('opportunities', function (Blueprint $table) {
            $table->string('currency', 3)->default('ARS')->after('value');
        });
    }

    public function down(): void
    {
        Schema::table('opportunities', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
