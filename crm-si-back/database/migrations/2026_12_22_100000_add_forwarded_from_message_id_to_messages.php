<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mensaje reenviado desde otro chat (Chats › Reenviar): el hilo lo marca como
 * «Reenviado». Sin FK: si el original se borra, la marca sigue valiendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('forwarded_from_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('forwarded_from_message_id');
        });
    }
};
