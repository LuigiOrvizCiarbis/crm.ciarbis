<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Barrio que una empresa agregó con "+" en el selector de zona porque no
 * estaba en la lista oficial. Solo lo ve esa empresa.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $locality_id
 * @property string $name
 * @property int|null $created_by
 */
class CustomNeighborhood extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'locality_id', 'name', 'created_by'];
}
