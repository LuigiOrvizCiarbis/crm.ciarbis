<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Barrios favoritos y barrios propios de cada empresa (selector de zona).
 *
 * - neighborhood_favorites: user_id NULL = favoritos por defecto de la
 *   empresa (los define el owner); user_id = lista de ese usuario (su orden y
 *   los que sumó él). is_own distingue los que sumó el usuario de los que
 *   vienen del default: estos últimos no los puede quitar.
 * - neighborhood_favorite_owners: usuarios que el owner habilitó para tener
 *   sus propios favoritos, sin el default (ej. un vendedor que trabaja solo
 *   tres barrios del sur).
 * - custom_neighborhoods: barrios que la empresa agregó con "+" y que no
 *   están en la lista oficial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('neighborhood_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('locality_id')->constrained('localities')->cascadeOnDelete();
            $table->string('name', 160);
            $table->boolean('is_own')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'locality_id', 'user_id']);
        });

        Schema::create('neighborhood_favorite_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
        });

        Schema::create('custom_neighborhoods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('locality_id')->constrained('localities')->cascadeOnDelete();
            $table->string('name', 160);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'locality_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_neighborhoods');
        Schema::dropIfExists('neighborhood_favorite_owners');
        Schema::dropIfExists('neighborhood_favorites');
    }
};
