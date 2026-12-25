<?php

namespace App\Enums;

enum ScheduledMessageStatus: string
{
    case Scheduled = 'scheduled';
    case Queued = 'queued';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    /**
     * Fuera de las 24 h de WhatsApp: ya salió el saludo (plantilla) y el mensaje
     * espera a que el cliente responda. Sin fecha: lo libera el primer entrante.
     */
    case AwaitingReply = 'awaiting_reply';

    /**
     * Estados que todavía no salieron hacia Meta: los programados de la barra
     * y los que esperan respuesta del cliente.
     *
     * @return list<self>
     */
    public static function pending(): array
    {
        return [self::Scheduled, self::Queued, self::Sending, self::AwaitingReply];
    }

    /**
     * Un fallido se puede reprogramar: vuelve a Scheduled con fecha nueva.
     * Uno que espera respuesta sólo cambia el texto.
     */
    public function isEditable(): bool
    {
        return in_array($this, [self::Scheduled, self::Failed, self::AwaitingReply], true);
    }

    public function isCancellable(): bool
    {
        return in_array($this, [self::Scheduled, self::Failed, self::AwaitingReply], true);
    }
}
