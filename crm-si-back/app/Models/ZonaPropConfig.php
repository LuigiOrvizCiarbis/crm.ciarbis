<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Perfil de ZonaProp de la inmobiliaria (tenant). El primer sync es una
 * búsqueda: muestra lo encontrado y espera que la persona confirme que es su
 * inmobiliaria. Confirmada, sus avisos se importan al catálogo
 * (source='zonaprop') a mano o, con enabled, una vez por día.
 *
 * @property int $tenant_id
 * @property ?string $profile_url
 * @property bool $enabled
 * @property ?Carbon $confirmed_at
 * @property ?string $publisher_name
 * @property ?Carbon $last_synced_at
 * @property ?string $sync_status
 * @property ?string $sync_mode
 * @property ?int $sync_requested_by
 * @property ?array{publisher_name: string, total: int, samples: list<array{title: string, image_url: ?string}>} $preview
 * @property ?Carbon $preview_expires_at
 * @property ?string $sync_run_id
 * @property ?string $last_completed_run_id
 * @property ?string $apify_run_id
 * @property ?Carbon $sync_started_at
 * @property ?Carbon $sync_heartbeat_at
 * @property ?Carbon $sync_finished_at
 * @property ?array<string, mixed> $sync_result
 * @property ?string $sync_error
 */
class ZonaPropConfig extends Model
{
    use BelongsToTenant;

    public const SYNC_RUNNING = 'running';

    public const SYNC_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    public const SYNC_COMPLETED = 'completed';

    public const SYNC_FAILED = 'failed';

    public const MODE_SEARCH = 'search';

    public const MODE_IMPORT = 'import';

    /**
     * Perfil público de una inmobiliaria; el número final es el id del anunciante.
     * Acepta las páginas siguientes del listado (-pagina-N) y querystring.
     */
    public const PROFILE_URL_PATTERN = '#^https://(?:www\.)?zonaprop\.com\.ar/inmobiliarias/[a-z0-9-]+_(\d+)-inmuebles(?:-pagina-\d+)?\.html(?:\?.*)?$#i';

    protected $table = 'zonaprop_configs';

    protected $fillable = [
        'tenant_id',
        'profile_url',
        'enabled',
        'confirmed_at',
        'publisher_name',
        'last_synced_at',
        'sync_status',
        'sync_mode',
        'sync_requested_by',
        'preview',
        'preview_expires_at',
        'sync_run_id',
        'last_completed_run_id',
        'apify_run_id',
        'sync_started_at',
        'sync_heartbeat_at',
        'sync_finished_at',
        'sync_result',
        'sync_error',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'confirmed_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'preview' => 'array',
            'preview_expires_at' => 'datetime',
            'sync_started_at' => 'datetime',
            'sync_heartbeat_at' => 'datetime',
            'sync_finished_at' => 'datetime',
            'sync_result' => 'array',
        ];
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /**
     * Búsqueda terminada esperando el "¿Es tu inmobiliaria?" y todavía vigente.
     */
    public function awaitsConfirmation(): bool
    {
        return $this->sync_status === self::SYNC_AWAITING_CONFIRMATION
            && $this->preview_expires_at?->isFuture() === true;
    }

    /**
     * Id del anunciante de una URL de perfil, o null si no es una.
     */
    public static function publisherIdFromUrl(?string $url): ?string
    {
        return is_string($url) && preg_match(self::PROFILE_URL_PATTERN, trim($url), $match) === 1 ? $match[1] : null;
    }

    /**
     * Primera página del listado, sin querystring: es lo que se le pasa al actor.
     */
    public static function canonicalProfileUrl(?string $url): ?string
    {
        if (self::publisherIdFromUrl($url) === null) {
            return null;
        }

        $path = (string) parse_url(trim((string) $url), PHP_URL_PATH);

        return 'https://www.zonaprop.com.ar'.preg_replace('#-pagina-\d+\.html$#i', '.html', $path);
    }
}
