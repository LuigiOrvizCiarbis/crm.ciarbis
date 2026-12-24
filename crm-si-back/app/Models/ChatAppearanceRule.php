<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Regla de apariencia de chats (ver migración create_chat_appearance_rules_table).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $user_id
 * @property string $scope_type
 * @property string|null $scope_value
 * @property string $theme
 * @property string|null $incoming_bubble
 * @property string|null $outgoing_bubble
 * @property string|null $background_color
 * @property string|null $background_preset
 * @property string|null $background_image_path
 */
class ChatAppearanceRule extends Model
{
    use BelongsToTenant;

    public const SCOPE_CHAT = 'chat';

    public const SCOPE_CHANNEL = 'channel';

    public const SCOPE_VIEW = 'view';

    public const SCOPE_GENERAL = 'general';

    public const SCOPES = [self::SCOPE_CHAT, self::SCOPE_CHANNEL, self::SCOPE_VIEW, self::SCOPE_GENERAL];

    /** Cada regla es de un tema: lo elegido en claro no se aplica en oscuro y al revés. */
    public const THEMES = ['light', 'dark'];

    /** Vistas de la bandeja que admiten apariencia propia ("Por revisar" son mails). */
    public const VIEWS = ['inbox', 'unread', 'waiting', 'priority', 'delayed', 'archived'];

    /** Fondos prediseñados (se dibujan en el front, lib/chat-appearance.ts); "none" = sin imagen. */
    public const PRESETS = ['none', 'dots', 'grid', 'diagonal', 'waves', 'doodles', 'hexagons', 'zigzag', 'confetti'];

    public const PROPERTIES = ['incoming_bubble', 'outgoing_bubble', 'background_color', 'background_preset', 'background_image_path'];

    /** Carpeta del disco public donde quedan las imágenes subidas, por tenant. */
    public static function imageDirectory(int $tenantId): string
    {
        return 'chat-backgrounds/'.$tenantId;
    }

    protected $fillable = [
        'tenant_id',
        'user_id',
        'scope_type',
        'scope_value',
        'theme',
        'incoming_bubble',
        'outgoing_bubble',
        'background_color',
        'background_preset',
        'background_image_path',
    ];

    protected $casts = [
        'user_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isEmpty(): bool
    {
        foreach (self::PROPERTIES as $property) {
            if ($this->{$property} !== null) {
                return false;
            }
        }

        return true;
    }

    public static function imageUrl(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/storage/'.$path;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'layer' => $this->user_id === null ? 'tenant' : 'user',
            'scope_type' => $this->scope_type,
            'scope_value' => $this->scope_value,
            'theme' => $this->theme,
            'incoming_bubble' => $this->incoming_bubble,
            'outgoing_bubble' => $this->outgoing_bubble,
            'background_color' => $this->background_color,
            'background_preset' => $this->background_preset,
            'background_image_path' => $this->background_image_path,
            'background_image_url' => self::imageUrl($this->background_image_path),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
