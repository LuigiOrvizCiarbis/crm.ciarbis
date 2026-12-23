<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V5.27.2: la zona horaria del tenant nacía en 'UTC' y nunca se cargaba. Los
 * que siguen en 'UTC' (o vacíos) pasan a Buenos Aires, que es la de la app, y
 * los nuevos nacen con ella. Desde ahora la elige el Owner en Ajustes › Workspace.
 */
return new class extends Migration
{
    private const DEFAULT = 'America/Argentina/Buenos_Aires';

    public function up(): void
    {
        DB::table('tenants')
            ->where(fn ($query) => $query->whereNull('timezone')->orWhereIn('timezone', ['UTC', '']))
            ->update(['timezone' => self::DEFAULT]);

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('timezone')->default(self::DEFAULT)->change();
        });
    }

    public function down(): void
    {
        // Sólo vuelve el default: no se puede distinguir quién eligió Buenos Aires a propósito.
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('timezone')->default('UTC')->change();
        });
    }
};
