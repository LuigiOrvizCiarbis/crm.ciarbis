<?php

use App\Enums\ChannelType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los echoes de Instagram y Messenger (mensajes que el negocio escribió desde
 * la app) se guardaban como enviados por el contacto, así que el chat los
 * mostraba como entrantes. Se atribuyen al dueño del canal, como los echoes de
 * coexistence de WhatsApp.
 */
return new class extends Migration
{
    private const CHANNEL_OWNER = <<<'SQL'
        SELECT channels.user_id FROM conversations
        JOIN channels ON channels.id = conversations.channel_id
        WHERE conversations.id = messages.conversation_id
        SQL;

    public function up(): void
    {
        DB::table('messages')
            ->where('direction', 'outbound')
            ->where('sender_type', 'contact')
            ->whereIn('conversation_id', DB::table('conversations')
                ->join('channels', 'channels.id', '=', 'conversations.channel_id')
                // channels.type es varchar en Postgres.
                ->whereIn('channels.type', [(string) ChannelType::INSTAGRAM->value, (string) ChannelType::FACEBOOK->value])
                ->select('conversations.id'))
            ->update([
                'sender_type' => 'user',
                'sender_id' => DB::raw('('.self::CHANNEL_OWNER.')'),
            ]);
    }

    /** Corrección de datos: no hay estado anterior que valga la pena restaurar. */
    public function down(): void {}
};
