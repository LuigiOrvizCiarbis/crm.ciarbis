<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Tarifa en US$ de un mensaje de plantilla de WhatsApp para un país ("*" = el
 * resto) y una categoría. La edita el workspace en Ajustes › Tarifas de mensajes.
 */
class MessageRate extends Model
{
    use BelongsToTenant;

    public const OTHER_COUNTRIES = '*';

    protected $fillable = ['tenant_id', 'country', 'category', 'price_usd'];

    protected $casts = ['price_usd' => 'float'];
}
