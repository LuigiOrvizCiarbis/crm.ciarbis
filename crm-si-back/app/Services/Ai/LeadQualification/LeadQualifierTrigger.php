<?php

namespace App\Services\Ai\LeadQualification;

use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Jobs\NotifyInboundMessageJob;
use App\Jobs\QualifyLeadJob;
use App\Models\Message;
use Illuminate\Support\Facades\Cache;

/**
 * Engancha el calificador a los mensajes: lo que escriben el cliente o un
 * vendedor puede cambiar la etapa; lo que manda el bot no. Encola un solo job
 * por contacto mientras haya uno pendiente.
 */
class LeadQualifierTrigger
{
    /** Más que el retryUntil del job: si un worker muere, la marca no bloquea para siempre. */
    private const PENDING_TTL_HOURS = 7;

    public function __construct(private LeadQualifierEligibility $eligibility) {}

    public function messageCreated(Message $message): void
    {
        $fromContact = $message->direction === MessageDirection::INBOUND && $message->sender_type === SenderType::CONTACT;
        $fromSeller = $message->direction === MessageDirection::OUTBOUND && $message->sender_type === SenderType::USER;
        $conversation = $message->conversation;

        if ((! $fromContact && ! $fromSeller) || ! $conversation || ! $conversation->contact_id || $conversation->isGroup()) {
            return;
        }

        // El historial importado (coexistencia) entra por acá con created_at de
        // hoy pero delivered_at de cuando se mandó: una charla de hace meses no
        // es actividad nueva. Ese caso lo cubre el análisis inicial del embudo,
        // con su ventana de 30 días y su costo estimado.
        if (($message->delivered_at ?? $message->created_at)->lt(now()->subMinutes(NotifyInboundMessageJob::MAX_AGE_MINUTES))) {
            return;
        }

        $tenantId = (int) $conversation->tenant_id;
        $contactId = (int) $conversation->contact_id;

        // De más barato a más caro: config (fuera del piloto no se paga nada),
        // Redis (ya hay uno esperando) y recién ahí la base (embudo activo y key).
        if (! $this->eligibility->available($tenantId)
            || Cache::has(QualifyLeadJob::pendingKey($contactId))
            || ! $this->eligibility->canRun($tenantId)) {
            return;
        }

        if (Cache::add(QualifyLeadJob::pendingKey($contactId), true, now()->addHours(self::PENDING_TTL_HOURS))) {
            QualifyLeadJob::dispatch($tenantId, $contactId)
                ->delay(now()->addMinutes((int) config('services.ai.qualifier.quiet_minutes', 15)))
                ->afterCommit();
        }
    }
}
