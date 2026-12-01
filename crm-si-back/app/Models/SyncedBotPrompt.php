<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Última versión copiada de Langfuse de una regla común del bot (BotPrompt),
 * por etiqueta. Es lo que usa el bot si la caché se vació: sin esta tabla,
 * tras un cache:clear volvía al texto del código hasta el próximo sync.
 *
 * @property string $name
 * @property string $label
 * @property string $text
 * @property int $version
 */
class SyncedBotPrompt extends Model
{
    protected $fillable = [
        'name',
        'label',
        'text',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
