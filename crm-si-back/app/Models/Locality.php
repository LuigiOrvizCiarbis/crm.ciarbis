<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ciudad de referencia (global, no por tenant). Ver ReferenceDataSeeder.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $province
 * @property string $country
 * @property int|null $population
 * @property string|null $source_url
 * @property int $display_order
 */
class Locality extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'province',
        'country',
        'population',
        'source_url',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'population' => 'integer',
            'display_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<Neighborhood, $this>
     */
    public function neighborhoods(): HasMany
    {
        return $this->hasMany(Neighborhood::class)->orderBy('display_order')->orderBy('id');
    }
}
