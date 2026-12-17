<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // Saliente escrito en la app nativa del canal (WhatsApp Business,
            // Instagram, Messenger), no en el CRM: Meta no dice quién lo escribió,
            // así que el front muestra la app en vez del dueño del canal.
            $table->boolean('sent_from_native_app')->default(false)->after('direction');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('sent_from_native_app');
        });
    }
};
