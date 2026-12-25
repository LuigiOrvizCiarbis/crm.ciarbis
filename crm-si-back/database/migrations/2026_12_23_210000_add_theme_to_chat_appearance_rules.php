<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Apariencia de los chats por tema: una regla vale para claro o para oscuro, no para
 * los dos (un fondo claro elegido en claro quedaba encendido en oscuro y al revés).
 *
 * Las reglas que ya existen se asignan al tema que corresponde a sus colores: el de
 * fondo si tiene, si no el del globo enviado y si no el del recibido; sin colores, claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->string('theme', 8)->default('light')->after('scope_value');
        });

        DB::table('chat_appearance_rules')->orderBy('id')->each(function (object $rule): void {
            $color = $rule->background_color ?? $rule->outgoing_bubble ?? $rule->incoming_bubble;
            $theme = $color !== null && self::isDark($color) ? 'dark' : 'light';
            DB::table('chat_appearance_rules')->where('id', $rule->id)->update(['theme' => $theme]);
        });

        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->dropUnique('chat_appearance_rules_scope_unique');
        });
        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'user_id', 'scope_type', 'scope_value', 'theme'], 'chat_appearance_rules_scope_unique')
                ->nullsNotDistinct();
        });
    }

    public function down(): void
    {
        // Volver atrás deja una sola regla por alcance: se descartan las de oscuro.
        DB::table('chat_appearance_rules')->where('theme', 'dark')->delete();

        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->dropUnique('chat_appearance_rules_scope_unique');
        });
        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->dropColumn('theme');
        });
        Schema::table('chat_appearance_rules', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'user_id', 'scope_type', 'scope_value'], 'chat_appearance_rules_scope_unique')
                ->nullsNotDistinct();
        });
    }

    /** Mismo criterio que el front (lib/chat-appearance.ts): luminancia WCAG, texto claro u oscuro. */
    private static function isDark(string $hex): bool
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            return false;
        }
        $linear = static function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $l = 0.2126 * $linear(hexdec(substr($hex, 0, 2)))
            + 0.7152 * $linear(hexdec(substr($hex, 2, 2)))
            + 0.0722 * $linear(hexdec(substr($hex, 4, 2)));
        $darkText = 0.2126 * $linear(0x11) + 0.7152 * $linear(0x18) + 0.0722 * $linear(0x27);

        return 1.05 / ($l + 0.05) >= ($l + 0.05) / ($darkText + 0.05);
    }
};
