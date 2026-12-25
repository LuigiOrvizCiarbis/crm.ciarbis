<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int|null $user_id  null = default de la empresa
 * @property int $locality_id
 * @property string $name
 * @property bool $is_own
 * @property int $position
 */
class NeighborhoodFavorite extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id', 'locality_id', 'name', 'is_own', 'position'];

    protected function casts(): array
    {
        return [
            'is_own' => 'boolean',
            'position' => 'integer',
        ];
    }
}
