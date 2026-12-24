<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Opportunity;

/**
 * A qué oportunidad queda atada una nota o actividad.
 *
 * - Si viene una (panel del Embudo), esa; y si falta el contacto, sale de ella.
 * - Si no (perfil del contacto o chat), la única oportunidad abierta del contacto.
 *   Con cero o varias abiertas queda sin oportunidad: sólo en el historial del contacto.
 */
class ActivityOpportunityLink
{
    /**
     * @param  array{contact_id?: ?int, conversation_id?: ?int, opportunity_id?: ?int}  $data
     * @return array{contact_id: ?int, conversation_id: ?int, opportunity_id: ?int}
     */
    public static function resolve(int $tenantId, array $data): array
    {
        $contactId = isset($data['contact_id']) ? (int) $data['contact_id'] : null;
        $conversationId = isset($data['conversation_id']) ? (int) $data['conversation_id'] : null;
        $opportunityId = isset($data['opportunity_id']) ? (int) $data['opportunity_id'] : null;

        if ($opportunityId) {
            $opportunity = Opportunity::query()->where('tenant_id', $tenantId)->find($opportunityId);
            $contactId ??= $opportunity?->contact_id;
            $conversationId ??= $opportunity?->conversation_id;

            return ['contact_id' => $contactId, 'conversation_id' => $conversationId, 'opportunity_id' => $opportunity?->id];
        }

        $ownerId = $contactId ?? ($conversationId
            ? Conversation::query()->where('tenant_id', $tenantId)->whereKey($conversationId)->value('contact_id')
            : null);

        if ($ownerId) {
            $open = Opportunity::query()
                ->where('tenant_id', $tenantId)
                ->where('contact_id', $ownerId)
                ->where('status', 'open')
                ->limit(2)
                ->pluck('id');
            $opportunityId = $open->count() === 1 ? (int) $open->first() : null;
        }

        return ['contact_id' => $contactId, 'conversation_id' => $conversationId, 'opportunity_id' => $opportunityId];
    }
}
