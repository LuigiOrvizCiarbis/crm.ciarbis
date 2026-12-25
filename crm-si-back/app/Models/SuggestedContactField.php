<?php

namespace App\Models;

use App\Enums\ContactFieldType;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de campo de contacto sugerida para un rubro (global, no por
 * tenant). El owner la suma a su CRM desde Ajustes › Campos › Sugeridos y
 * queda como un ContactField común: editable, reordenable y borrable.
 *
 * Los datos salen de database/data/suggested_contact_fields.php: un rubro
 * nuevo es una entrada más ahí, sin código.
 *
 * @property int $id
 * @property string $industry_key
 * @property string $industry_label
 * @property int $industry_order
 * @property string $key
 * @property string $label
 * @property ContactFieldType $type
 * @property array<string, mixed>|null $options
 * @property string|null $description
 * @property int $display_order
 */
class SuggestedContactField extends Model
{
    protected $fillable = [
        'industry_key',
        'industry_label',
        'industry_order',
        'key',
        'label',
        'type',
        'options',
        'description',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => ContactFieldType::class,
            'options' => 'array',
            'industry_order' => 'integer',
            'display_order' => 'integer',
        ];
    }
}
