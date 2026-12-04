<?php

namespace App\Models;

use App\Enums\AiInterventionReason;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valoración de un operador sobre una respuesta de la IA en el chat.
 *
 * @property int $user_id
 * @property int $message_id
 * @property int $rating 1 (buena) o -1 (mala)
 * @property ?AiInterventionReason $reason Qué salió mal; sólo acompaña a un 👎.
 * @property ?string $comment
 */
class AiMessageFeedback extends Model
{
    use BelongsToTenant;

    public const UP = 1;

    public const DOWN = -1;

    protected $table = 'ai_message_feedback';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'message_id',
        'rating',
        'reason',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'reason' => AiInterventionReason::class,
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class)->withTrashed();
    }
}
