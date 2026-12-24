<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Apariencia de los chats (globos y fondo), en dos capas:
 * - de la empresa (user_id null): la fija el Owner o un Admin;
 * - propia de cada usuario: pisa a la de la empresa en el mismo alcance.
 *
 * Alcance: un chat, un canal, una vista de la bandeja o general (scope_value null).
 * Cada propiedad es opcional: null = la toma del alcance siguiente
 * (chat > canal > vista > general). Se resuelve en el front.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_appearance_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope_type', 16);
            $table->string('scope_value', 64)->nullable();
            $table->string('incoming_bubble', 7)->nullable();
            $table->string('outgoing_bubble', 7)->nullable();
            $table->string('background_color', 7)->nullable();
            $table->string('background_preset', 32)->nullable();
            $table->string('background_image_path')->nullable();
            $table->timestamps();

            // NULLS NOT DISTINCT: una sola regla de empresa (user_id null) y una sola general
            // (scope_value null) por alcance. En SQLite se ignora; el controlador igual hace upsert.
            $table->unique(['tenant_id', 'user_id', 'scope_type', 'scope_value'], 'chat_appearance_rules_scope_unique')
                ->nullsNotDistinct();
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_appearance_rules');
    }
};
