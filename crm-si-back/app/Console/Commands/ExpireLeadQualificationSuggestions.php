<?php

namespace App\Console\Commands;

use App\Models\LeadQualification;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use Illuminate\Console\Command;

class ExpireLeadQualificationSuggestions extends Command
{
    protected $signature = 'lead-qualifier:expire-suggestions';

    protected $description = 'Vence las sugerencias de etapa de la IA que nadie revisó en '.LeadQualification::SUGGESTION_TTL_DAYS.' días';

    public function handle(LeadQualificationReview $review): int
    {
        $this->info("Sugerencias vencidas: {$review->expireStale()}");

        return self::SUCCESS;
    }
}
