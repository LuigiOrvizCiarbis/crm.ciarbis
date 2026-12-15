<?php

namespace Tests\Feature;

use App\Enums\ContactFieldType;
use App\Enums\UserRole;
use App\Jobs\SyncZonaPropCatalogJob;
use App\Models\Product;
use App\Models\ProductField;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\ZonaPropConfig;
use App\Services\ZonaProp\ZonaPropSyncException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Throwable;

class ZonaPropCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE_URL = 'https://www.zonaprop.com.ar/inmobiliarias/migale-barre-propiedades_30518924-inmuebles.html';

    private const PUBLISHER_ID = '30518924';

    private User $user;

    /** @var list<array<string, mixed>> filas del dataset del actor */
    private array $rows = [];

    /** @var list<string|int> estados que devuelve Apify en cada consulta, en orden (un int = código de error HTTP) */
    private array $statuses = ['RUNNING', 'SUCCEEDED'];

    /** @var list<array<string, mixed>> inputs con que se inició el actor */
    private array $startedInputs = [];

    /** @var list<string> corridas abortadas */
    private array $aborted = [];

    /** @var ?array{status: int, body: array<string, mixed>} respuesta forzada al iniciar el actor */
    private ?array $startResponse = null;

    /** Se corta la conexión al iniciar el actor (Apify pudo haber creado la corrida igual). */
    private bool $startConnectionDrops = false;

    /** Jobs ya ejecutados por runQueuedSync (sigue entre varias corridas del mismo test). */
    private int $handledJobs = 0;

    /** La primera página del dataset vuelve con un item menos que el limit. */
    private bool $shortFirstPage = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.apify.token' => 'apify_test',
            'services.apify.zonaprop_actor' => 'solidcode~zonaprop-scraper',
            'services.apify.zonaprop_max_results' => 1000,
        ]);

        $tenant = $this->createTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $this->user->assignRole('Owner');

        Queue::fake();
        Http::fake(fn (Request $request) => $this->apifyResponse($request));
        Sanctum::actingAs($this->user);
    }

    public function test_finds_the_agency_waits_for_confirmation_and_then_imports(): void
    {
        $this->putJson('/api/zonaprop-config', [
            'profile_url' => 'https://zonaprop.com.ar/inmobiliarias/migale-barre-propiedades_30518924-inmuebles-pagina-2.html?x=1',
            'enabled' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.profile_url', self::PROFILE_URL)
            ->assertJsonPath('data.confirmed', false)
            ->assertJsonPath('data.available', true);

        $old = $this->listingProduct('111', ['is_active' => true]);
        $this->rows = [
            $this->row('59959671', [
                'title' => 'Departamento en Pozo 2 Ambientes',
                'description' => "<p>Humboldt 501 &amp; Villa Crespo</p>\n Piso 11",
                'priceUsd' => 233000, 'priceDisplayCurrency' => 'USD', 'expensesArs' => 0,
                'rooms' => 2, 'bedrooms' => 1, 'bathrooms' => 1.5, 'totalAreaM2' => 90, 'coveredAreaM2' => 49,
                'age' => '11', 'condition' => 'a estrenar',
            ]),
            $this->row('59983903', [
                'title' => null, 'transactionType' => 'alquiler', 'propertyType' => 'Office',
                'priceArs' => 1050000, 'priceDisplayCurrency' => 'ARS', 'expensesArs' => 85000,
            ]),
            // Aviso de otra inmobiliaria: no se importa.
            $this->row('70000000', ['publisherUrl' => 'https://www.zonaprop.com.ar/inmobiliarias/otra_99999-inmuebles.html']),
        ];

        $this->postJson('/api/zonaprop-config/sync')
            ->assertStatus(202)
            ->assertJsonPath('data.sync.mode', 'search')
            ->assertJsonPath('data.sync.status', 'running');
        $this->runQueuedSync();

        // Primero se muestra lo encontrado; nada entra al catálogo sin confirmar.
        $this->getJson('/api/zonaprop-config')
            ->assertOk()
            ->assertJsonPath('data.sync.status', 'awaiting_confirmation')
            ->assertJsonPath('data.sync.preview.publisher_name', 'MIGALE BARRE PROPIEDADES')
            ->assertJsonPath('data.sync.preview.total', 2)
            ->assertJsonPath('data.sync.preview.expired', false)
            ->assertJsonPath('data.sync.preview.samples', [
                ['title' => 'Departamento en Pozo 2 Ambientes', 'image_url' => 'https://imgar.zonapropcdn.com/59959671.jpg'],
                ['title' => 'Propiedad', 'image_url' => 'https://imgar.zonapropcdn.com/59983903.jpg'],
            ]);
        $this->assertNull($this->findListing('59959671'));
        $this->assertTrue($old->fresh()->is_active);
        $found = UserNotification::withoutGlobalScopes()->where('user_id', $this->user->id)->where('type', 'zonaprop.found')->sole();
        $this->assertSame('MIGALE BARRE PROPIEDADES', $found->data['publisher_name']);

        $this->postJson('/api/zonaprop-config/confirm')
            ->assertStatus(202)
            ->assertJsonPath('data.confirmed', true)
            ->assertJsonPath('data.publisher_name', 'MIGALE BARRE PROPIEDADES')
            ->assertJsonPath('data.sync.mode', 'import');
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')
            ->assertOk()
            ->assertJsonPath('data.sync.status', 'completed')
            ->assertJsonPath('data.sync.result.created', 2)
            ->assertJsonPath('data.sync.result.skipped', 1)
            ->assertJsonPath('data.sync.result.deactivated', 1)
            ->assertJsonPath('data.sync.result.truncated', false);

        // Una sola lectura de ZonaProp: la confirmación importa lo ya leído.
        $this->assertSame([['startUrls' => [self::PROFILE_URL], 'maxResults' => 1000]], $this->startedInputs);
        $this->assertFalse($old->fresh()->is_active);
        $this->assertNull($this->findListing('70000000'));

        $sale = $this->findListing('59959671');
        $this->assertSame('Departamento en Pozo 2 Ambientes', $sale->name);
        $this->assertSame('Humboldt 501 & Villa Crespo Piso 11', $sale->description);
        $this->assertSame(233000.0, (float) $sale->price);
        $this->assertFalse($sale->requires_shipping);
        $this->assertSame('Venta', $sale->custom_data['operation']);
        $this->assertSame('Departamento', $sale->custom_data['property_type']);
        $this->assertSame('USD', $sale->custom_data['currency']);
        $this->assertNull($sale->custom_data['expenses_ars']);
        $this->assertSame(1.5, $sale->custom_data['bathrooms']);
        $this->assertSame(11, $sale->custom_data['age_years']);
        $this->assertSame('A estrenar', $sale->custom_data['condition']);
        $this->assertSame('https://www.zonaprop.com.ar/propiedades/clasificado/59959671.html', $sale->custom_data['listing_url']);

        $rent = $this->findListing('59983903');
        $this->assertSame('Oficina en Palermo', $rent->name);
        $this->assertSame(1050000.0, (float) $rent->price);
        $this->assertSame('ARS', $rent->custom_data['currency']);
        $this->assertSame('Alquiler', $rent->custom_data['operation']);
        $this->assertSame(85000, $rent->custom_data['expenses_ars']);

        // Los valores nuevos de los select quedan como opciones para que el
        // producto se pueda seguir editando sin errores de validación.
        $types = ProductField::withoutGlobalScopes()->where('key', 'property_type')->sole();
        $this->assertSame(ContactFieldType::Select, $types->type);
        $this->assertSame(['Departamento', 'Oficina'], $types->options['choices']);
    }

    public function test_listing_data_is_locked_in_the_crm(): void
    {
        $this->configure();
        $this->rows = [$this->row('59959671', ['title' => 'Depto', 'priceUsd' => 100000])];
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();
        $product = $this->findListing('59959671');

        $this->putJson("/api/products/{$product->id}", ['price' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['price' => 'ZonaProp']);
        $this->putJson("/api/products/{$product->id}", ['custom_data' => ['rooms' => 9]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('custom_data.rooms');
        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.managed_fields.0', 'name');
    }

    public function test_rejects_a_url_that_is_not_an_agency_profile(): void
    {
        $this->putJson('/api/zonaprop-config', [
            'profile_url' => 'https://www.zonaprop.com.ar/departamentos-venta-palermo.html',
            'enabled' => false,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('profile_url');
    }

    public function test_an_empty_read_fails_without_deactivating_anything(): void
    {
        $this->configure();
        $old = $this->listingProduct('111', ['is_active' => true]);

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'failed')
            ->assertJsonPath('data.sync.error', ZonaPropSyncException::NOT_FOUND);
        $this->assertTrue($old->fresh()->is_active);
    }

    public function test_a_failed_search_notifies_who_started_it(): void
    {
        $this->configure(confirmed: false);

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $notification = UserNotification::withoutGlobalScopes()->where('user_id', $this->user->id)->where('type', 'zonaprop.failed')->sole();
        $this->assertSame(ZonaPropSyncException::NOT_FOUND, $notification->data['error']);
    }

    public function test_no_es_otra_discards_the_search_and_the_address(): void
    {
        $this->configure(confirmed: false);
        $this->rows = [$this->row('1')];
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->postJson('/api/zonaprop-config/reject')
            ->assertOk()
            ->assertJsonPath('data.profile_url', null)
            ->assertJsonPath('data.sync', null);
        $this->postJson('/api/zonaprop-config/confirm')->assertStatus(422);
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(422);
        $this->assertNull($this->findListing('1'));
    }

    public function test_an_expired_search_cannot_be_confirmed(): void
    {
        $this->configure(confirmed: false);
        $this->rows = [$this->row('1')];
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->travel(4)->days();

        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.sync.preview.expired', true);
        $this->postJson('/api/zonaprop-config/confirm')
            ->assertStatus(422)
            ->assertJsonPath('message', ZonaPropSyncException::EXPIRED);
        $this->assertNull($this->findListing('1'));
    }

    public function test_changing_the_address_asks_for_a_new_confirmation(): void
    {
        $this->configure();

        $this->putJson('/api/zonaprop-config', [
            'profile_url' => 'https://www.zonaprop.com.ar/inmobiliarias/otra-inmobiliaria_12345-inmuebles.html',
            'enabled' => true,
        ])->assertOk()->assertJsonPath('data.confirmed', false);
        $this->postJson('/api/zonaprop-config/sync')->assertJsonPath('data.sync.mode', 'search');

        // Guardar la misma dirección (p. ej. solo el interruptor diario) no la pierde.
        ZonaPropConfig::withoutGlobalScopes()->delete();
        $this->configure();
        $this->putJson('/api/zonaprop-config', ['profile_url' => self::PROFILE_URL, 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.confirmed', true)
            ->assertJsonPath('data.enabled', false);
    }

    public function test_a_failed_apify_run_fails_the_sync(): void
    {
        $this->configure();
        $this->statuses = ['FAILED'];

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'failed')
            ->assertJsonPath('data.sync.error', ZonaPropSyncException::UNREACHABLE);
    }

    public function test_a_rejected_actor_input_fails_without_retrying(): void
    {
        $this->configure();
        $this->startResponse = ['status' => 400, 'body' => ['error' => ['type' => 'invalid-input']]];

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        // Sin try/catch: un error reintentable relanzaría la excepción para que la cola reintente.
        app()->call([Queue::pushed(SyncZonaPropCatalogJob::class)->first(), 'handle']);

        $this->assertCount(1, $this->startedInputs);
        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'failed')
            ->assertJsonPath('data.sync.error', ZonaPropSyncException::UNAVAILABLE);
    }

    public function test_a_failed_sync_aborts_its_apify_run(): void
    {
        $this->configure();
        // La consulta de estado falla hasta agotar los reintentos con la corrida todavía andando.
        $this->statuses = [503];

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->assertSame(['run-1'], $this->aborted);
        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'failed')
            ->assertJsonPath('data.sync.error', ZonaPropSyncException::UNREACHABLE);
    }

    public function test_a_dropped_connection_when_starting_is_not_retried(): void
    {
        $this->configure();
        $this->startConnectionDrops = true;

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        // Sin try/catch: un error reintentable relanzaría la excepción y la cola volvería a iniciar otra corrida.
        app()->call([Queue::pushed(SyncZonaPropCatalogJob::class)->first(), 'handle']);

        $this->assertCount(1, $this->startedInputs);
        $this->assertCount(1, Queue::pushed(SyncZonaPropCatalogJob::class));
        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'failed')
            ->assertJsonPath('data.sync.error', ZonaPropSyncException::UNREACHABLE);
    }

    public function test_a_listing_is_deactivated_only_after_missing_two_syncs_in_a_row(): void
    {
        $this->configure();
        $this->rows = [$this->row('1'), $this->row('2')];
        $this->syncOnce();

        // ZonaProp reordenó el listado durante la lectura: el aviso 2 no llegó.
        $this->rows = [$this->row('1')];
        $this->syncOnce();
        $this->assertTrue($this->findListing('2')->is_active);
        // El aviso 1 llegó igual que antes: no cuenta como "con cambios".
        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.result.created', 0)
            ->assertJsonPath('data.sync.result.updated', 0);

        $this->syncOnce();
        $this->assertFalse($this->findListing('2')->is_active);
        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.sync.result.deactivated', 1);
    }

    public function test_a_truncated_read_does_not_deactivate_missing_listings(): void
    {
        config(['services.apify.zonaprop_max_results' => 2]);
        $this->configure();
        $old = $this->listingProduct('111', ['is_active' => true]);
        $this->rows = [$this->row('1'), $this->row('2')];

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'completed')
            ->assertJsonPath('data.sync.result.truncated', true)
            ->assertJsonPath('data.sync.result.deactivated', 0);
        $this->assertTrue($old->fresh()->is_active);
    }

    public function test_imports_the_dataset_across_pages(): void
    {
        $this->configure();
        $this->rows = array_map(fn (int $i): array => $this->row((string) (1000 + $i)), range(1, 201));

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')
            ->assertJsonPath('data.sync.status', 'completed')
            ->assertJsonPath('data.sync.result.created', 201);
    }

    public function test_a_short_page_mid_dataset_is_not_taken_as_the_last_one(): void
    {
        $this->configure();
        $missing = $this->listingProduct('1201', ['is_active' => true]);
        $this->rows = array_map(fn (int $i): array => $this->row((string) (1000 + $i)), range(1, 201));
        // Apify devuelve menos que el limit en una página intermedia (p. ej.
        // items vacíos salteados) pero el total dice que hay más.
        $this->shortFirstPage = true;

        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();

        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.sync.status', 'completed');
        $this->assertTrue($missing->fresh()->is_active);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'clean='));
    }

    public function test_restarting_a_stalled_run_aborts_its_apify_run(): void
    {
        $config = $this->configure();
        $config->forceFill([
            'sync_status' => ZonaPropConfig::SYNC_RUNNING,
            'sync_run_id' => 'b0b0b0b0-0000-0000-0000-000000000000',
            'apify_run_id' => 'stuck-run',
            'sync_heartbeat_at' => now()->subHour(),
        ])->save();

        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.sync.stale', true);
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);

        $this->assertSame(['stuck-run'], $this->aborted);
    }

    public function test_daily_command_only_syncs_enabled_profiles(): void
    {
        $this->configure(enabled: false);
        $this->artisan('zonaprop:sync')->assertSuccessful();
        Queue::assertNothingPushed();

        ZonaPropConfig::withoutGlobalScopes()->update(['enabled' => true]);
        $this->artisan('zonaprop:sync')->assertSuccessful();
        Queue::assertPushed(SyncZonaPropCatalogJob::class, 1);
    }

    public function test_daily_command_skips_agencies_not_yet_confirmed(): void
    {
        $this->configure(confirmed: false);

        $this->artisan('zonaprop:sync')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_sync_is_unavailable_without_an_apify_token(): void
    {
        config(['services.apify.token' => null]);
        $this->configure();

        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.available', false);
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_requires_its_own_permissions_not_the_woocommerce_ones(): void
    {
        // Owner pasa todo por Gate::before: se prueba con un Admin sin los permisos de ZonaProp.
        Role::query()->where('tenant_id', $this->user->tenant_id)->where('name', 'Admin')->firstOrFail()
            ->revokePermissionTo(['zonaprop.view', 'zonaprop.manage']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::factory()->create(['tenant_id' => $this->user->tenant_id, 'role' => UserRole::ADMIN]);
        $admin->assignRole('Admin');
        $this->assertTrue($admin->can('woocommerce.manage'));
        Sanctum::actingAs($admin);

        $this->getJson('/api/zonaprop-config')->assertForbidden();
        $this->putJson('/api/zonaprop-config', ['profile_url' => self::PROFILE_URL, 'enabled' => true])->assertForbidden();
        $this->postJson('/api/zonaprop-config/sync')->assertForbidden();
        $this->postJson('/api/zonaprop-config/confirm')->assertForbidden();
        $this->postJson('/api/zonaprop-config/reject')->assertForbidden();
    }

    private function syncOnce(): void
    {
        $this->statuses = ['SUCCEEDED'];
        $this->postJson('/api/zonaprop-config/sync')->assertStatus(202);
        $this->runQueuedSync();
        $this->getJson('/api/zonaprop-config')->assertJsonPath('data.sync.status', 'completed');
    }

    private function configure(bool $enabled = true, bool $confirmed = true): ZonaPropConfig
    {
        return ZonaPropConfig::create([
            'tenant_id' => $this->user->tenant_id,
            'profile_url' => self::PROFILE_URL,
            'enabled' => $enabled,
            'confirmed_at' => $confirmed ? now() : null,
            'publisher_name' => $confirmed ? 'MIGALE BARRE PROPIEDADES' : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function row(string $listingId, array $overrides = []): array
    {
        return [
            'listingId' => $listingId,
            'url' => "https://www.zonaprop.com.ar/propiedades/clasificado/{$listingId}.html",
            'title' => "Aviso {$listingId}",
            'description' => 'Descripción',
            'transactionType' => 'venta',
            'propertyType' => 'Apartment',
            'priceArs' => null,
            'priceUsd' => 100000,
            'priceDisplayCurrency' => 'USD',
            'address' => 'Humboldt al 500',
            'neighborhood' => 'Palermo',
            'city' => 'Capital Federal',
            'photos' => ["https://imgar.zonapropcdn.com/{$listingId}.jpg"],
            'publisherUrl' => self::PROFILE_URL,
            'publisherName' => 'MIGALE BARRE PROPIEDADES',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function listingProduct(string $externalId, array $attributes = []): Product
    {
        return Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->user->tenant_id,
            'name' => "Aviso {$externalId}",
            'source' => 'zonaprop',
            'external_id' => $externalId,
            ...$attributes,
        ]);
    }

    private function findListing(string $externalId): ?Product
    {
        return Product::withoutGlobalScopes()
            ->where('tenant_id', $this->user->tenant_id)
            ->where('source', 'zonaprop')
            ->where('external_id', $externalId)
            ->first();
    }

    /**
     * Ejecuta los jobs encolados en orden, incluidos los que encola cada paso.
     * Un job que tira excepción se trata como agotado (failed()).
     */
    private function runQueuedSync(): void
    {
        while (($job = Queue::pushed(SyncZonaPropCatalogJob::class)->values()->get($this->handledJobs)) !== null) {
            $this->handledJobs++;
            try {
                app()->call([$job, 'handle']);
            } catch (Throwable $exception) {
                $job->failed($exception);
            }
        }
    }

    private function apifyResponse(Request $request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && $path === '/v2/acts/solidcode~zonaprop-scraper/runs') {
            $this->startedInputs[] = $request->data();

            if ($this->startConnectionDrops) {
                return Http::failedConnection();
            }

            return $this->startResponse
                ? Http::response($this->startResponse['body'], $this->startResponse['status'])
                : Http::response(['data' => ['id' => 'run-1', 'status' => 'READY']], 201);
        }

        if (preg_match('#^/v2/actor-runs/([^/]+)/abort$#', $path, $match)) {
            $this->aborted[] = $match[1];

            return Http::response(['data' => ['status' => 'ABORTING']]);
        }

        if ($path === '/v2/actor-runs/run-1') {
            $status = array_shift($this->statuses) ?? 'SUCCEEDED';

            return is_int($status)
                ? Http::response(['error' => ['type' => 'internal-error']], $status)
                : Http::response(['data' => ['id' => 'run-1', 'status' => $status]]);
        }

        if ($path === '/v2/actor-runs/run-1/dataset/items') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            $items = array_slice($this->rows, (int) $query['offset'], (int) $query['limit']);
            if ($this->shortFirstPage && (int) $query['offset'] === 0) {
                array_pop($items);
            }

            return Http::response($items, 200, ['X-Apify-Pagination-Total' => (string) count($this->rows)]);
        }

        return Http::response(['error' => 'unexpected '.$request->method().' '.$path], 500);
    }
}
