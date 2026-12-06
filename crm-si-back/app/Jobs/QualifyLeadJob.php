<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\Message;
use App\Services\Ai\LeadQualification\LeadQualificationService;
use App\Services\Ai\LeadQualification\LeadQualifierEligibility;
use App\Services\Ai\LeadQualification\LeadTranscriptBuilder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Califica las oportunidades de un contacto cuando la charla se calmó: se
 * vuelve a encolar mientras sigan llegando mensajes y corre recién después de
 * quiet_minutes sin ninguno. Una marca en caché evita encolar uno por mensaje.
 */
class QualifyLeadJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    /** Solo una excepción real lo da por fallido; los release() del debounce no cuentan. */
    public int $maxExceptions = 1;

    public function __construct(
        public int $tenantId,
        public int $contactId,
        public bool $forceSuggest = false,
    ) {}

    public static function pendingKey(int $contactId): string
    {
        return 'lead-qualifier:pending:'.$contactId;
    }

    public static function countKey(int $contactId): string
    {
        return 'lead-qualifier:count:'.$contactId.':'.now()->toDateString();
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->addHours(6);
    }

    public function handle(LeadQualificationService $service, LeadQualifierEligibility $eligibility): void
    {
        $contact = Contact::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->find($this->contactId);
        if (! $contact || $contact->blocked_at !== null) {
            $this->clearPending();

            return;
        }

        if (! $this->forceSuggest && ($wait = $this->secondsUntilQuiet($contact)) > 0) {
            $this->release($wait);

            return;
        }

        $this->clearPending();

        if (! $eligibility->canRun($this->tenantId) || ! $this->takeDailySlot()) {
            return;
        }

        $service->run($contact, $this->forceSuggest);
    }

    public function failed(?\Throwable $e): void
    {
        $this->clearPending();
    }

    /** Segundos que faltan para cumplir quiet_minutes desde el último mensaje del contacto. */
    private function secondsUntilQuiet(Contact $contact): int
    {
        $last = Message::query()
            ->whereIn('conversation_id', LeadTranscriptBuilder::conversationIds($contact))
            ->max('created_at');

        if ($last === null) {
            return 0;
        }

        $quietAt = Carbon::parse($last)->addMinutes((int) config('services.ai.qualifier.quiet_minutes', 15));

        return max(0, (int) ceil(now()->diffInSeconds($quietAt, false)));
    }

    /** Tope de análisis por contacto por día: el costo lo paga el cliente con su key. */
    private function takeDailySlot(): bool
    {
        $key = self::countKey($this->contactId);
        Cache::add($key, 0, now()->endOfDay());

        return Cache::increment($key) <= (int) config('services.ai.qualifier.daily_cap', 6);
    }

    /**
     * La marca es del job que encoló un mensaje en vivo: uno del análisis
     * inicial no la toca, o un mensaje nuevo encolaría un segundo job mientras
     * el de la charla sigue esperando.
     */
    private function clearPending(): void
    {
        if (! $this->forceSuggest) {
            Cache::forget(self::pendingKey($this->contactId));
        }
    }
}
