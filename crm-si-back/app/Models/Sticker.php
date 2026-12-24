<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Sticker extends Model
{
    use BelongsToTenant;

    public const SOURCE_RECEIVED = 'received';

    public const SOURCE_SENT = 'sent';

    public const SOURCE_UPLOADED = 'uploaded';

    protected $fillable = [
        'tenant_id',
        'name',
        'path',
        'mime_type',
        'sha256',
        'size',
        'source',
        'uses',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'uses' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // Absoluta, como media_full_url: el front vive en otro origen.
            'url' => rtrim((string) config('app.url'), '/').'/storage/'.$this->path,
            'mime_type' => $this->mime_type,
            'source' => $this->source,
            'uses' => $this->uses,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
