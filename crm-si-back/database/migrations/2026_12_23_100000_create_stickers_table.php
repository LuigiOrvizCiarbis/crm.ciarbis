<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biblioteca de stickers del workspace (V5.23): se guardan los que llegan y
 * los que se mandan, como en WhatsApp, y se pueden renombrar para buscarlos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stickers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80)->nullable();
            $table->string('path');
            $table->string('mime_type', 40)->default('image/webp');
            $table->char('sha256', 64);
            $table->unsignedInteger('size')->default(0);
            $table->string('source', 16)->default('received');
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'sha256']);
            $table->index(['tenant_id', 'last_used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stickers');
    }
};
