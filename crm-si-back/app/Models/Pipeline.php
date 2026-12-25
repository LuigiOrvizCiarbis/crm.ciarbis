<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pipeline extends Model
{
    use BelongsToTenant;

    /** Calificador de IA: propone movimientos que una persona acepta o rechaza. */
    public const QUALIFIER_SUGGEST = 'suggest';

    /** Calificador de IA: mueve solo cuando la evidencia alcanza; si no, sugiere. */
    public const QUALIFIER_AUTO = 'auto';

    protected $fillable = [
        'tenant_id',
        'name',
        'is_default',
        'post_sale_days',
        'ai_qualifier_mode',
        'ai_qualifier_context',
        'ai_qualifier_auto_enabled_by',
        'ai_qualifier_auto_enabled_at',
        'ai_qualifier_auto_validated',
        'converts_to_customer',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'converts_to_customer' => 'boolean',
            'post_sale_days' => 'integer',
            'ai_qualifier_auto_enabled_at' => 'datetime',
            'ai_qualifier_auto_validated' => 'boolean',
        ];
    }

    public function qualifierEnabled(): bool
    {
        return $this->ai_qualifier_mode !== null;
    }

    /**
     * Pipeline predeterminado del tenant. Lo crea si falta, para que las
     * entradas automáticas siempre tengan a dónde caer.
     */
    public static function defaultFor(int $tenantId): self
    {
        $default = static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->first();
        if ($default !== null) {
            return $default;
        }

        $first = ! static::withoutGlobalScopes()->where('tenant_id', $tenantId)->exists();

        return static::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'name' => 'Ventas'],
            ['is_default' => $first, 'converts_to_customer' => $first],
        );
    }

    /**
     * Etapa inicial: la marcada como predeterminada o, si ninguna lo está,
     * la primera según el orden.
     */
    public function entryStage(): ?PipelineStage
    {
        return $this->stages()->orderByDesc('is_default')->orderBy('sort_order')->first();
    }

    public function stages(): HasMany
    {
        return $this->hasMany(PipelineStage::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function leadQualifications(): HasMany
    {
        return $this->hasMany(LeadQualification::class);
    }
}
