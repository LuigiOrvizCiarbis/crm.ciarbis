<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ancho del menú lateral expandido que el Owner/Admin fija para toda la empresa (px).
 * Null = el de fábrica (SidebarPreferenceController::DEFAULT_WIDTH). Cada usuario puede
 * pisarlo con el suyo en users.preferences.sidebar_width.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sidebar_width')->nullable()->after('navigation_labels');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('sidebar_width');
        });
    }
};
