<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Usuario habilitado por el owner para tener sus propios barrios favoritos,
 * sin los del default de la empresa.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 */
class NeighborhoodFavoriteOwner extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id'];
}
