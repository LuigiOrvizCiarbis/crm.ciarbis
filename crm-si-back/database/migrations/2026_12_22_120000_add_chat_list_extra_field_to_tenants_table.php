<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dato del contacto que se ve junto al nombre en la lista de chats, por defecto
 * para toda la empresa. Lo fija sólo el Owner; null = ninguno. Cada usuario lo
 * puede pisar con users.preferences.chat_list_extra_field.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('chat_list_extra_field', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('chat_list_extra_field');
        });
    }
};
