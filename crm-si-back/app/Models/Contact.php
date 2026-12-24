<?php

namespace App\Models;

use App\Enums\ContactFieldType;
use App\Enums\ContactType;
use App\Enums\MarketingConsentStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranch;
use App\Models\Concerns\HasTags;
use App\Services\ContactAvatarService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $external_id
 * @property string|null $source
 * @property array<string, mixed> $custom_data
 * @property string|null $avatar_path
 * @property string|null $avatar_source
 * @property Carbon|null $avatar_checked_at
 * @property ContactType $contact_type
 * @property string|null $contact_type_set_by
 * @property Carbon|null $customer_since
 * @property ContactType|null $contact_type_before_customer
 * @property-read string|null $avatar_url
 */
class Contact extends Model
{
    use BelongsToTenant;
    use HasBranch;
    use HasTags;

    /** El tipo lo fijó un hecho (oportunidad ganada); se puede deshacer si el hecho se pierde. */
    public const TYPE_SET_BY_SYSTEM = 'system';

    /** El tipo lo fijó una persona; ningún proceso automático lo pisa hacia atrás. */
    public const TYPE_SET_BY_MANUAL = 'manual';

    // contact_type, contact_type_set_by, customer_since y
    // contact_type_before_customer NO son fillable: solo los escribe
    // ContactTypeService, que lleva quién lo decidió.
    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'phone',
        'email',
        'external_id',
        'source',
        'custom_data',
        'lock_version',
        'marketing_consent_status',
        'marketing_consent_source',
        'marketing_consent_at',
        'marketing_consent_evidence',
    ];

    protected $attributes = [
        'custom_data' => '{}',
        'contact_type' => 'lead',
    ];

    protected $hidden = [
        'avatar_path',
        'avatar_checked_at',
        'whatsapp_blocks',
    ];

    /**
     * `avatar_url` viaja en cualquier serialización del modelo, incluidas las
     * cargas con columnas acotadas (`contact:id,name,phone,avatar_path`) que
     * la bandeja y el kanban devuelven sin pasar por ContactResource.
     */
    protected $appends = [
        'avatar_url',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'custom_data' => 'array',
            'lock_version' => 'integer',
            'marketing_consent_status' => MarketingConsentStatus::class,
            'marketing_consent_at' => 'datetime',
            'avatar_checked_at' => 'datetime',
            'blocked_at' => 'datetime',
            'whatsapp_blocks' => 'array',
            'contact_type' => ContactType::class,
            'customer_since' => 'date:Y-m-d',
            'contact_type_before_customer' => ContactType::class,
        ];
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** Contacto bloqueado de un canal sin contacto resuelto todavía (comentarios de Instagram, mail). */
    public static function blockedExists(int $tenantId, \Closure $match): bool
    {
        return static::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('blocked_at')->where($match)->exists();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Chats list and filter each conversation's own tags, so tag changes made
     * on the contact are mirrored to all of its conversations.
     *
     * @param  array<int, array{tenant_id: int, assigned_by: int|null}>  $pivotData  keyed by tag id
     */
    public function addTags(array $pivotData): void
    {
        $this->tags()->syncWithoutDetaching($pivotData);

        foreach ($this->conversations as $conversation) {
            $conversation->tags()->syncWithoutDetaching($pivotData);
        }
    }

    /**
     * @param  list<int>  $tagIds
     */
    public function removeTags(array $tagIds): void
    {
        $this->tags()->detach($tagIds);

        foreach ($this->conversations as $conversation) {
            $conversation->tags()->detach($tagIds);
        }
    }

    /**
     * Conversations drop only the tags the contact lost, keeping tags that
     * were applied to a single conversation.
     *
     * @param  array<int, array{tenant_id: int, assigned_by: int|null}>  $pivotData  keyed by tag id
     */
    public function replaceTags(array $pivotData): void
    {
        $removedTagIds = $this->tags()->sync($pivotData)['detached'];

        foreach ($this->conversations as $conversation) {
            $conversation->tags()->detach($removedTagIds);
            $conversation->tags()->syncWithoutDetaching($pivotData);
        }
    }

    public function adReferrals(): HasMany
    {
        return $this->hasMany(AdReferral::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    public function scopeFromSource($query, string $source)
    {
        return $query->where('source', $source);
    }

    public function scopeWithEmail($query)
    {
        return $query->whereNotNull('email');
    }

    public function scopeWithPhone($query)
    {
        return $query->whereNotNull('phone');
    }

    public function scopeWhereCustomField(Builder $query, string $key, mixed $value): Builder
    {
        if (is_array($value)) {
            return $query->whereJsonContains("custom_data->{$key}", $value);
        }

        $stringValue = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

        return $query->whereRaw('custom_data ->> ? = ?', [$key, $stringValue]);
    }

    /**
     * Select: el valor es alguno de `$choices`. Multi-select: la lista guardada
     * contiene al menos uno de `$choices`.
     *
     * @param  list<string>  $choices
     */
    public function scopeWhereCustomFieldAny(Builder $query, string $key, ContactFieldType $type, array $choices): Builder
    {
        if ($type === ContactFieldType::MultiSelect) {
            return $query->where(function (Builder $any) use ($key, $choices) {
                foreach ($choices as $choice) {
                    $any->orWhereJsonContains("custom_data->{$key}", [$choice]);
                }
            });
        }

        $placeholders = implode(', ', array_fill(0, count($choices), '?'));

        return $query->whereRaw("custom_data ->> ? IN ({$placeholders})", [$key, ...$choices]);
    }

    /**
     * `false` incluye a los contactos que nunca cargaron el campo: en la ficha
     * se ven igual que un "No", y filtrar por "No" sin ellos los escondería.
     * Como en scopeOrderByCustomField, ->> devuelve 'true' en Postgres y 1 en
     * SQLite; comparar contra el texto cubre los dos motores.
     */
    public function scopeWhereCustomBoolean(Builder $query, string $key, bool $value): Builder
    {
        if ($value) {
            return $query->whereRaw("CAST(custom_data ->> ? AS TEXT) IN ('true', '1')", [$key]);
        }

        return $query->whereRaw(
            "(custom_data ->> ? IS NULL OR CAST(custom_data ->> ? AS TEXT) NOT IN ('true', '1'))",
            [$key, $key]
        );
    }

    /**
     * Filtra por un campo custom de tipo Date, Number o Currency dentro de un
     * rango inclusivo. `$type` decide el cast: los campos Date se comparan como
     * texto ISO (ya normalizados en escritura por ContactCustomDataNormalizer,
     * así el mismo SQL corre igual en el SQLite de los tests y el Postgres de
     * producción); los Number y Currency se castean a numeric porque se guardan
     * como número real en el JSON y comparar como texto ordenaría "9" > "10".
     * `$from`/`$to` llegan ya validados por el controller contra el tipo del
     * campo — acá no se revalida el formato.
     */
    public function scopeWhereCustomFieldRange(Builder $query, string $key, ContactFieldType $type, ?string $from, ?string $to): Builder
    {
        if ($from === null && $to === null) {
            return $query;
        }

        if (in_array($type, [ContactFieldType::Number, ContactFieldType::Currency], true)) {
            // CAST(x AS REAL) es portable entre el SQLite de los tests y el
            // Postgres de producción (a diferencia de ::numeric, solo Postgres).
            // Solo Postgres explota con un valor no numérico ("N/A" cargado a
            // mano); se excluye ANTES del cast (mismo patrón que
            // ConversationController::L98 para ilike/like según el driver).
            // SQLite castea silenciosamente a 0 en vez de fallar, y 0 cae
            // fuera de cualquier rango de vencimiento o contador real, así
            // que ahí no hace falta excluir nada aparte.
            if ($query->getConnection()->getDriverName() === 'pgsql') {
                $query->whereRaw("custom_data ->> ? ~ '^-?[0-9]+(\\.[0-9]+)?$'", [$key]);
            }
            $column = 'CAST(custom_data ->> ? AS REAL)';
        } else {
            $column = 'custom_data ->> ?';
        }

        if ($from !== null) {
            $query->whereRaw("{$column} >= ?", [$key, $from]);
        }
        if ($to !== null) {
            $query->whereRaw("{$column} <= ?", [$key, $to]);
        }

        return $query;
    }

    /**
     * Ordena por un campo custom guardado en `custom_data`.
     *
     * El cast depende del tipo, igual que en scopeWhereCustomFieldRange: los
     * numéricos se comparan como número (si no, "9" > "10"), los booleanos como
     * 0/1, y el resto como texto — las fechas ya se guardan normalizadas en ISO
     * por ContactCustomDataNormalizer, así que el orden lexicográfico coincide
     * con el cronológico.
     *
     * Los contactos sin el campo cargado van siempre al final, en cualquiera de
     * las dos direcciones: un valor ausente no es "el más chico", es la falta de
     * dato, y mezclarlo arriba al invertir el orden vacía la primera página.
     */
    public function scopeOrderByCustomField(Builder $query, string $key, ContactFieldType $type, string $direction): Builder
    {
        $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        $isNumeric = in_array($type, [ContactFieldType::Number, ContactFieldType::Currency], true);

        // Cada rama declara su SQL junto a sus bindings. Contar los `?` de la
        // expresión para deducirlos no sirve: el patrón numérico lleva `?`
        // dentro de un literal y esos no son placeholders.
        if ($isNumeric) {
            // CAST(x AS REAL) es portable entre el SQLite de los tests y el
            // Postgres de producción. En Postgres un valor no numérico cargado
            // a mano rompe el cast, así que se neutraliza antes con un CASE
            // sobre el patrón (SQLite castea a 0 sin fallar y no lo necesita).
            if ($query->getConnection()->getDriverName() === 'pgsql') {
                $expression = "CASE WHEN custom_data ->> ? ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN CAST(custom_data ->> ? AS REAL) END";
                $bindings = [$key, $key];
            } else {
                $expression = 'CAST(custom_data ->> ? AS REAL)';
                $bindings = [$key];
            }
        } elseif ($type === ContactFieldType::Boolean) {
            // El operador ->> no devuelve lo mismo en los dos motores: Postgres
            // entrega el texto 'true'/'false' y el SQLite de los tests un 1/0
            // entero. Comparar contra el texto castea el valor en ambos casos,
            // así que las dos formas de "verdadero" ordenan igual.
            $expression = "CASE WHEN CAST(custom_data ->> ? AS TEXT) IN ('true', '1') THEN 1 ELSE 0 END";
            $bindings = [$key];
        } else {
            $expression = 'custom_data ->> ?';
            $bindings = [$key];
        }

        // NULLS LAST no existe en SQLite, así que el "sin dato al final" se
        // expresa con una columna de orden previa (0 = tiene valor, 1 = no).
        $query->orderByRaw(
            "CASE WHEN custom_data ->> ? IS NULL OR custom_data ->> ? = '' THEN 1 ELSE 0 END",
            [$key, $key]
        );

        return $query
            ->orderByRaw("{$expression} {$direction}", $bindings)
            ->orderBy('id');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('contacts.view_any')) {
            return $query;
        }

        if (! $user->can('contacts.view_assigned')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->whereHas('conversations', fn (Builder $sub) => $sub->visibleTo($user))
                ->orWhereHas('opportunities', fn (Builder $sub) => $sub->where('assigned_to', $user->id));
        });
    }

    /**
     * Visibilidad de audiencia para difusiones.
     *
     * A diferencia de scopeVisibleTo, NO exige que el contacto tenga una
     * conversación del usuario: el criterio correcto para un envío masivo es
     * "¿puede este usuario difundir en este tenant?" —ya lo responde el
     * permiso templates.send en StoreBroadcastRequest— y no "¿es este
     * contacto suyo?". Usar scopeVisibleTo acá reintroduciría el bug que la
     * difusión por Contact viene a arreglar: un contacto sin conversación es
     * invisible para ese scope, así que la audiencia colapsaría de nuevo a
     * "solo los que ya escribieron".
     *
     * El estimate/store solo devuelven un conteo, nunca la lista, así que no
     * se exponen datos que el usuario no pueda ver en el CRM. BranchScope
     * sigue activo como global scope y acota por sucursal igual que siempre.
     */
    public function scopeVisibleForBroadcast(Builder $query, User $user): Builder
    {
        if ($user->can('contacts.view_any')) {
            return $query;
        }

        if (! $user->can('contacts.view_assigned')) {
            return $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function activeConversation()
    {
        return $this->conversations()->where('status', 'open')->latest()->first();
    }

    public function hasEmail(): bool
    {
        return ! is_null($this->email);
    }

    public function hasPhone(): bool
    {
        return ! is_null($this->phone);
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->name ?: $this->phone ?: $this->email ?: 'Sin nombre';
    }

    public function messages(): MorphMany
    {
        return $this->morphMany(Message::class, 'sender');
    }

    /**
     * URL pública de la foto, o null si no tiene. Mismo armado que
     * User::avatarUrl(). Lee el atributo crudo porque las cargas con columnas
     * acotadas pueden no haber traído `avatar_path`.
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $path = $this->attributes['avatar_path'] ?? null;
            if ($path === null) {
                return null;
            }

            return rtrim((string) config('app.url'), '/').'/storage/'.$path;
        });
    }

    /**
     * Avanza lock_version en cada modificación persistida.
     *
     * Vive acá y no en cada writer a propósito: el contacto se escribe desde el
     * CRUD, los webhooks entrantes, el import de CSV y la confirmación de una
     * extracción. Si el contador sólo lo tocara quien lo lee, una edición hecha
     * por cualquiera de las otras vías dejaría la versión igual y la
     * confirmación de una extracción pisaría ese cambio sin devolver 409, que
     * es justo lo que el contador viene a evitar.
     *
     * Se excluye el caso en que lock_version ya venga modificado en el mismo
     * save (la confirmación lo incrementa explícitamente), para no contarlo dos
     * veces.
     */
    protected static function booted(): void
    {
        static::updating(function (self $contact): void {
            if ($contact->isDirty('lock_version')) {
                return;
            }

            if ($contact->getDirty() === []) {
                return;
            }

            $contact->lock_version = (int) $contact->getOriginal('lock_version') + 1;
        });

        // La foto es un dato personal: no queda huérfana en el disco.
        static::deleted(function (self $contact): void {
            app(ContactAvatarService::class)->deleteFile($contact);
        });
    }
}
