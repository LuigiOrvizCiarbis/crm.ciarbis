<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\Pipeline;
use App\Services\AiReplyEligibility;

/** Si el calificador puede correr para un tenant. */
class LeadQualifierEligibility
{
    public function __construct(private AiReplyEligibility $aiReply) {}

    /** Durante el piloto solo los tenants de la lista; '*' lo abre a todos. */
    public function available(int $tenantId): bool
    {
        $pilot = trim((string) config('services.ai.qualifier.pilot_tenant_ids'));
        if ($pilot === '*') {
            return true;
        }

        return in_array((string) $tenantId, array_map('trim', explode(',', $pilot)), true);
    }

    /** Disponible, con algún embudo activo y una key de IA usable. Lo más barato primero. */
    public function canRun(int $tenantId): bool
    {
        return $this->available($tenantId)
            && Pipeline::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('ai_qualifier_mode')->exists()
            && $this->aiReply->hasUsableConfig($tenantId);
    }
}
