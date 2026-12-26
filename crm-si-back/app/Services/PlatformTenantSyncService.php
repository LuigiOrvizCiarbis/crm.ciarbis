<?php

namespace App\Services;

use App\Enums\ContactFieldType;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Refleja cada workspace registrado como un contacto del workspace de la
 * plataforma (config platform.tenant_id). Va en un solo sentido: nada de lo que
 * se edite en el contacto modifica al workspace.
 *
 * Corre sin usuario (job y comando), así que no usa los scopes globales. Guarda
 * sin eventos para no disparar las automatizaciones de contactos.
 */
class PlatformTenantSyncService
{
    public const CREATED = 'created';

    public const LINKED = 'linked';

    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    public const SKIPPED = 'skipped';

    private const SOURCE = 'platform';

    private const FIELD_WORKSPACE = 'workspace';

    private const FIELD_PLAN = 'plan';

    private const FIELD_TRIAL_END = 'fin_de_trial';

    private const FIELD_ACCOUNT_STATUS = 'situacion_de_la_cuenta';

    /** Lo completa el equipo a mano: la sincronización nunca lo escribe. */
    private const FIELD_CUSTOMER_STATUS = 'estado_del_cliente';

    private const ACCOUNT_ACTIVE = 'Vigente';

    private const ACCOUNT_PENDING_DELETION = 'Eliminación programada';

    private const ACCOUNT_DELETED = 'Eliminada';

    public function __construct(private readonly ContactTypeService $contactTypes) {}

    public function handles(int $tenantId): bool
    {
        $platformId = config('platform.tenant_id');

        return $platformId !== null
            && $tenantId !== $platformId
            && ! in_array($tenantId, config('platform.excluded_tenant_ids'), true);
    }

    /**
     * Lleva el estado actual del workspace a su contacto. Idempotente.
     *
     * @param  string|null  $paidSince  Día en que pasó de free a pago, si este aviso es por eso.
     */
    public function sync(int $tenantId, ?string $paidSince = null): string
    {
        if (! $this->handles($tenantId)) {
            return self::SKIPPED;
        }

        return DB::transaction(function () use ($tenantId, $paidSince): string {
            $tenant = Tenant::with('plan')->find($tenantId);
            $contact = $this->contacts()->where('linked_tenant_id', $tenantId)->lockForUpdate()->first();

            if ($tenant === null) {
                return $contact === null ? self::SKIPPED : $this->markDeleted($contact);
            }

            $outcome = self::UPDATED;
            if ($contact === null) {
                $owner = $this->owner($tenant);
                $contact = $this->contactToLink($owner);
                $outcome = $contact === null ? self::CREATED : self::LINKED;
                $contact ??= $this->newContact($tenant, $owner);
                $contact->linked_tenant_id = $tenant->id;
            }

            $this->fillCustomData($contact, $this->accountData($tenant));
            // Con fecha, pagó aunque ya haya vuelto a free antes de que corra este aviso.
            if ($paidSince !== null || ! $tenant->isFreePlan()) {
                $this->contactTypes->applyPaidPlan($contact, $paidSince);
            }

            return $this->save($contact) ? $outcome : self::UNCHANGED;
        });
    }

    /**
     * Ids de todos los workspaces a reflejar, más los ya purgados que todavía
     * tienen contacto.
     *
     * @return Collection<int, int>
     */
    public function tenantIds(): Collection
    {
        return Tenant::query()->pluck('id')
            ->merge($this->contacts()->whereNotNull('linked_tenant_id')->pluck('linked_tenant_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->filter(fn (int $id): bool => $this->handles($id))
            ->sort()
            ->values();
    }

    /** Crea en el workspace de la plataforma los campos que falten; los existentes conservan nombre y orden. */
    public function ensureFields(): void
    {
        $platformId = (int) config('platform.tenant_id');
        $fields = ContactField::withoutGlobalScopes()->where('tenant_id', $platformId);
        $position = (int) (clone $fields)->max('display_order');

        foreach ($this->fieldDefinitions() as $key => [$label, $type, $choices]) {
            $field = (clone $fields)->where('key', $key)->first()
                ?? new ContactField(['tenant_id' => $platformId, 'key' => $key, 'label' => $label, 'type' => $type, 'display_order' => ++$position]);

            if ($field->type !== $type) {
                throw new RuntimeException("El campo '{$key}' ya existe con tipo '{$field->type->value}' y se necesita '{$type->value}'.");
            }

            if ($choices !== []) {
                $this->addMissingChoices($field, $choices);
            }

            $field->deleted_at = null;
            $field->save();
        }
    }

    /** @return array<string, array{string, ContactFieldType, list<string>}> */
    private function fieldDefinitions(): array
    {
        return [
            self::FIELD_WORKSPACE => ['Workspace', ContactFieldType::Text, []],
            self::FIELD_PLAN => ['Plan', ContactFieldType::Select, Plan::query()->orderBy('sort_order')->pluck('name')->all()],
            self::FIELD_TRIAL_END => ['Fin de trial', ContactFieldType::Date, []],
            self::FIELD_ACCOUNT_STATUS => ['Situación de la cuenta', ContactFieldType::Select, [self::ACCOUNT_ACTIVE, self::ACCOUNT_PENDING_DELETION, self::ACCOUNT_DELETED]],
            self::FIELD_CUSTOMER_STATUS => ['Estado del cliente', ContactFieldType::Select, ['Activo', 'Inactivo']],
        ];
    }

    /** @return array<string, string|null> */
    private function accountData(Tenant $tenant): array
    {
        $timezone = Tenant::whereKey(config('platform.tenant_id'))->value('timezone') ?: config('app.timezone');

        return [
            self::FIELD_WORKSPACE => $tenant->name,
            self::FIELD_PLAN => $tenant->plan?->name,
            self::FIELD_TRIAL_END => $tenant->trial_ends_at?->copy()->setTimezone($timezone)->toDateString(),
            self::FIELD_ACCOUNT_STATUS => $tenant->status === 'pending_deletion' ? self::ACCOUNT_PENDING_DELETION : self::ACCOUNT_ACTIVE,
        ];
    }

    /**
     * Solo escribe lo que la ficha acepta, porque al editarla se revalida todo
     * custom_data: claves con un campo vigente del tipo esperado, y opciones que
     * existan en el campo (la que falte se agrega). Un campo borrado no vuelve.
     *
     * @param  array<string, string|null>  $values
     */
    private function fillCustomData(Contact $contact, array $values): void
    {
        $definitions = $this->fieldDefinitions();
        $fields = ContactField::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->whereNull('deleted_at')
            ->whereIn('key', array_keys($values))
            ->orderBy('id')
            ->get()
            ->filter(fn (ContactField $field): bool => $field->type === $definitions[$field->key][1])
            ->keyBy('key');

        $values = array_intersect_key($values, $fields->all());
        foreach ($fields as $key => $field) {
            if ($field->type === ContactFieldType::Select && $values[$key] !== null) {
                $this->allowChoice($field, $values[$key]);
            }
        }
        $data = array_merge($contact->custom_data ?? [], $values);

        $contact->custom_data = array_filter(
            $data,
            fn ($value, string $key): bool => $value !== null || ! array_key_exists($key, $values),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function allowChoice(ContactField $field, string $choice): void
    {
        if (in_array($choice, (array) ($field->options['choices'] ?? []), true)) {
            return;
        }

        // Relee con bloqueo: otro job puede estar agregando otra opción al mismo campo.
        $locked = ContactField::withoutGlobalScopes()->lockForUpdate()->findOrFail($field->id);
        $this->addMissingChoices($locked, [$choice]);
        $locked->save();
    }

    /** @param  list<string>  $choices */
    private function addMissingChoices(ContactField $field, array $choices): void
    {
        $current = (array) ($field->options['choices'] ?? []);
        $field->options = [...($field->options ?? []), 'choices' => array_values(array_unique([...$current, ...$choices]))];
    }

    private function markDeleted(Contact $contact): string
    {
        $this->fillCustomData($contact, [self::FIELD_ACCOUNT_STATUS => self::ACCOUNT_DELETED]);

        return $this->save($contact) ? self::UPDATED : self::UNCHANGED;
    }

    private function owner(Tenant $tenant): ?User
    {
        $ownerId = $tenant->ownerUserId();

        return $ownerId === null ? null : User::withoutGlobalScopes()->find($ownerId);
    }

    /** Contacto existente del owner, solo si hay uno sin dudas y todavía no representa a otro workspace. */
    private function contactToLink(?User $owner): ?Contact
    {
        if ($owner === null) {
            return null;
        }

        $matches = $this->contacts()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($owner->email)])
            ->whereNull('linked_tenant_id')
            ->limit(2)
            ->lockForUpdate()
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function newContact(Tenant $tenant, ?User $owner): Contact
    {
        $contact = new Contact([
            'tenant_id' => config('platform.tenant_id'),
            'name' => $owner?->name ?: $tenant->name,
            'email' => $owner?->email,
            'phone' => $owner?->phone,
            'source' => self::SOURCE,
        ]);
        // Alta del workspace, no de la copia: si no, la primera carga contaría
        // a todos como contactos nuevos del mes.
        $contact->created_at = $tenant->created_at;

        return $contact;
    }

    /** Sin eventos, el modelo no avanza lock_version: se hace acá para no romper la edición concurrente. */
    private function save(Contact $contact): bool
    {
        if (! $contact->isDirty()) {
            return false;
        }

        if ($contact->exists) {
            $contact->lock_version = (int) $contact->lock_version + 1;
        }

        return $contact->saveQuietly();
    }

    private function contacts(): Builder
    {
        return Contact::withoutGlobalScopes()->where('tenant_id', config('platform.tenant_id'));
    }
}
