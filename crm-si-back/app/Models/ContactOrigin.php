<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Origen de un contacto que no es un canal (Ajustes › Orígenes).
 * "Manual" (kind manual) sólo se renombra; el resto se edita y se borra.
 * Los canales no viven acá: son origin_channel_id del contacto.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $kind
 * @property int $position
 */
class ContactOrigin extends Model
{
    use BelongsToTenant;

    public const KIND_MANUAL = 'manual';

    public const KIND_CUSTOM = 'custom';

    /** @var list<string> */
    public const DEFAULT_CUSTOM = ['Referido', 'Calle', 'Evento'];

    protected $fillable = ['tenant_id', 'name', 'kind', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function isManual(): bool
    {
        return $this->kind === self::KIND_MANUAL;
    }

    /** Crea Manual, Referido, Calle y Evento si el tenant todavía no tiene orígenes (idempotente). */
    public static function ensureDefaultsFor(int $tenantId): void
    {
        if (DB::table('contact_origins')->where('tenant_id', $tenantId)->exists()) {
            return;
        }

        $now = now();
        $rows = [['name' => 'Manual', 'kind' => self::KIND_MANUAL]];
        foreach (self::DEFAULT_CUSTOM as $name) {
            $rows[] = ['name' => $name, 'kind' => self::KIND_CUSTOM];
        }

        DB::table('contact_origins')->insert(array_map(
            fn (array $row, int $position) => [...$row, 'tenant_id' => $tenantId, 'position' => $position, 'created_at' => $now, 'updated_at' => $now],
            $rows,
            array_keys($rows),
        ));
    }

    /** Origen "Manual" del tenant, creándolo si faltara. */
    public static function manualIdFor(int $tenantId): int
    {
        self::ensureDefaultsFor($tenantId);

        $id = DB::table('contact_origins')
            ->where('tenant_id', $tenantId)
            ->where('kind', self::KIND_MANUAL)
            ->orderBy('id')
            ->value('id');

        if ($id === null) {
            $id = DB::table('contact_origins')->insertGetId([
                'tenant_id' => $tenantId, 'name' => 'Manual', 'kind' => self::KIND_MANUAL, 'position' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return (int) $id;
    }
}
