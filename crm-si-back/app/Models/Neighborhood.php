<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Barrio de una localidad de referencia (global, no por tenant).
 *
 * @property int $id
 * @property int $locality_id
 * @property string $name
 * @property int $display_order
 */
class Neighborhood extends Model
{
    protected $fillable = [
        'locality_id',
        'name',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Locality, $this>
     */
    public function locality(): BelongsTo
    {
        return $this->belongsTo(Locality::class);
    }
}
