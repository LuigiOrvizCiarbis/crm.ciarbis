<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Origen de un contacto que no es un canal (Ajustes › Orígenes).
 * Los de sistema ("Manual", "Importado" y "Agenda de WhatsApp (número sin
 * identificar)") sólo se renombran; el resto se edita y se borra.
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

    public const KIND_IMPORTED = 'imported';

    /** Contactos de la agenda de WhatsApp cuyo número no se pudo identificar. */
    public const KIND_WHATSAPP_AGENDA = 'whatsapp_agenda';

    public const KIND_CUSTOM = 'custom';

    /** Orígenes de sistema: no se borran. Nombre por defecto y posición. */
    public const SYSTEM = [
        self::KIND_MANUAL => ['Manual', 0],
        self::KIND_IMPORTED => ['Importado', 1],
        self::KIND_WHATSAPP_AGENDA => ['Agenda de WhatsApp (número sin identificar)', 2],
    ];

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

    public function isSystem(): bool
    {
        return array_key_exists($this->kind, self::SYSTEM);
    }

    /**
     * Crea Manual, Importado, Referido, Calle y Evento si el tenant todavía no
     * tiene orígenes; a un tenant que ya los tiene sólo le agrega Manual e
     * Importado si faltan (idempotente). La agenda de WhatsApp se crea sólo
     * cuando hace falta (backfill).
     */
    public static function ensureDefaultsFor(int $tenantId): void
    {
        $kinds = DB::table('contact_origins')->where('tenant_id', $tenantId)->pluck('kind')->all();

        if ($kinds === []) {
            $now = now();
            $rows = [
                ['name' => self::SYSTEM[self::KIND_MANUAL][0], 'kind' => self::KIND_MANUAL],
                ['name' => self::SYSTEM[self::KIND_IMPORTED][0], 'kind' => self::KIND_IMPORTED],
            ];
            foreach (self::DEFAULT_CUSTOM as $name) {
                $rows[] = ['name' => $name, 'kind' => self::KIND_CUSTOM];
            }

            DB::table('contact_origins')->insert(array_map(
                fn (array $row, int $position) => [...$row, 'tenant_id' => $tenantId, 'position' => $position, 'created_at' => $now, 'updated_at' => $now],
                $rows,
                array_keys($rows),
            ));

            return;
        }

        foreach ([self::KIND_MANUAL, self::KIND_IMPORTED] as $kind) {
            if (! in_array($kind, $kinds, true)) {
                self::systemIdFor($tenantId, $kind);
            }
        }
    }

    /** Origen "Manual" del tenant, creándolo si faltara. */
    public static function manualIdFor(int $tenantId): int
    {
        self::ensureDefaultsFor($tenantId);

        return self::systemIdFor($tenantId, self::KIND_MANUAL);
    }

    /** Origen "Importado" del tenant (contactos que entran por CSV), creándolo si faltara. */
    public static function importedIdFor(int $tenantId): int
    {
        self::ensureDefaultsFor($tenantId);

        return self::systemIdFor($tenantId, self::KIND_IMPORTED);
    }

    /**
     * Id del origen de sistema `$kind` del tenant, creándolo si falta. Si el
     * tenant ya tenía un origen propio con ese nombre (p. ej. "Importado"), se
     * convierte en el de sistema en vez de duplicarlo.
     */
    public static function systemIdFor(int $tenantId, string $kind): int
    {
        [$name, $position] = self::SYSTEM[$kind];

        $id = DB::table('contact_origins')->where('tenant_id', $tenantId)->where('kind', $kind)->orderBy('id')->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        $sameName = DB::table('contact_origins')->where('tenant_id', $tenantId)->where('name', $name)->value('id');
        if ($sameName !== null) {
            DB::table('contact_origins')->where('id', $sameName)->update(['kind' => $kind, 'updated_at' => now()]);

            return (int) $sameName;
        }

        return (int) DB::table('contact_origins')->insertGetId([
            'tenant_id' => $tenantId, 'name' => $name, 'kind' => $kind, 'position' => $position,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
