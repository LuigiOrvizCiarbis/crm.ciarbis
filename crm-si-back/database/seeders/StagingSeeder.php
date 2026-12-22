<?php

namespace Database\Seeders;

use App\Models\Contact;
use App\Models\ContactPriority;
use App\Models\Conversation;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\ConversationReplyState;
use App\Support\RoleProvisioner;
use Database\Seeders\Staging\Catalog;
use Database\Seeders\Staging\ConversationScript;
use Database\Seeders\Staging\MetricsDemo;
use Database\Seeders\Staging\Timeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Datos de demo para STAGING: un tenant "Distribuidora Sur Hogar (Staging
 * Demo)" con 6 usuarios, 8 canales falsos (5 WhatsApp, 2 Instagram, 1
 * Facebook), ~885 chats con 60 días de historia, embudo, oportunidades,
 * etiquetas, notas, tareas y adjuntos reales (imágenes, PDF, audios,
 * stickers, contactos compartidos).
 *
 *   php artisan db:seed --class=ProductionSeeder --force   # una vez, base nueva
 *   php artisan db:seed --class=StagingSeeder --force
 *
 * Re-ejecución: si el tenant de staging ya existe sólo suma la demo de
 * Métricas (Staging\MetricsDemo, idempotente) y no toca nada más. Con
 * STAGING_SEED_RESET=true borra SOLO ese tenant (y sus usuarios) y lo vuelve a
 * crear igual (RNG con semilla fija). Nunca corre con APP_ENV=production.
 *
 * Seguridad: no hace llamadas HTTP ni despacha jobs/eventos. Los datos de
 * volumen van con insert() masivo del query builder, que no dispara
 * observers (MessageObserver encola jobs y transmite por Reverb;
 * Contact/Conversation/Opportunity disparan automatizaciones y la API de
 * conversiones de Meta). Además se falsean Bus/Queue/Mail/Notification y se
 * bloquea cualquier request HTTP saliente mientras corre.
 */
class StagingSeeder extends Seeder
{
    private const CHUNK = 1000;

    private const MEDIA_DIR = 'staging-demo';

    private int $now;

    private int $tenantId;

    /** @var array<string, int> email => id */
    private array $users = [];

    /** @var array<int, string> user id => nombre de pila */
    private array $firstNames = [];

    /** @var array<string, int> clave de etapa => id */
    private array $stages = [];

    private int $pipelineId;

    /** Nombre del embudo predeterminado: es el título de las oportunidades sembradas. */
    private string $pipelineName = 'Ventas';

    /** @var array<string, int> nombre => id */
    private array $tags = [];

    /** @var array<string, int> nombre de prioridad del cliente => id */
    private array $priorities = [];

    /** @var array<string, array{url:string, mime:string, filename:string}> */
    private array $media = [];

    private int $contactSeq = 0;

    /** @var list<array<string, mixed>> */
    private array $messageBuffer = [];

    /** @var array<string, int> */
    private array $counts = ['contacts' => 0, 'conversations' => 0, 'messages' => 0, 'opportunities' => 0, 'tasks' => 0, 'notes' => 0, 'taggables' => 0];

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('StagingSeeder: APP_ENV=production. No se ejecuta.');

            return;
        }

        // Red de seguridad: nada sale del proceso mientras se siembra.
        Http::preventStrayRequests();
        Bus::fake();
        Queue::fake();
        Mail::fake();
        Notification::fake();

        $started = microtime(true);
        $this->now = intdiv(time(), 60) * 60;

        $existing = $this->findExistingTenant();
        if ($existing !== null) {
            if (! filter_var(env('STAGING_SEED_RESET', false), FILTER_VALIDATE_BOOL)) {
                // La demo de Métricas es idempotente: se suma también a un staging ya sembrado.
                $demo = MetricsDemo::seed((int) $existing->id, $this->now);
                $this->command?->info('StagingSeeder: demo de Métricas → '.collect($demo)->map(fn ($v, $k) => "{$k}={$v}")->implode(', '));
                $this->command?->warn("StagingSeeder: el tenant de staging ya existe (id {$existing->id}). El resto no se toca.");
                $this->command?->warn('Para regenerarlo: STAGING_SEED_RESET=true php artisan db:seed --class=StagingSeeder --force');
                $this->printCredentials();

                return;
            }
            $this->wipeTenant($existing);
        }

        $this->createTenantAndUsers();
        $this->loadPriorities();
        $this->loadPipeline();
        $this->createTags();
        $this->publishMedia();
        $channels = $this->createChannels();

        foreach ($channels as $key => $channel) {
            $this->seedChannel($key, $channel);
        }
        $this->seedLooseTasks();
        $this->seedReactions();
        // Los mensajes van con insert() masivo (sin MessageObserver): el estado
        // de espera/respuesta de Prioritarios y Demorados se calcula acá.
        $liveIds = $this->seedLiveQueue();
        app(ConversationReplyState::class)->recomputeAll($this->tenantId);
        $this->answerStaleWaits($liveIds);
        app(ConversationReplyState::class)->recomputeAll($this->tenantId);
        $this->reportReplyTabs();
        // Campos custom, anuncios y oportunidades sin etapa para ver Métricas completo.
        $this->counts += MetricsDemo::seed($this->tenantId, $this->now);

        $this->command?->info(sprintf('StagingSeeder listo en %.1f s.', microtime(true) - $started));
        $this->command?->table(['Entidad', 'Filas'], collect($this->counts)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->printCredentials();
    }

    // ── Tenant existente / reset ────────────────────────────────────────

    private function findExistingTenant(): ?Tenant
    {
        $tenant = Tenant::query()->where('name', Catalog::TENANT_NAME)->first();
        $emails = array_keys(Catalog::USERS);
        $foreign = User::query()
            ->whereIn('email', $emails)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', '!=', $tenant?->id ?? 0))
            ->pluck('email');

        if ($foreign->isNotEmpty()) {
            throw new RuntimeException('StagingSeeder: estos mails ya existen fuera del tenant de staging: '.$foreign->implode(', ').'. No se toca nada.');
        }

        return $tenant;
    }

    /**
     * Borra únicamente filas con tenant_id = el del tenant de staging (y sus
     * usuarios). Casi todo cuelga de tenants con ON DELETE CASCADE; lo que no
     * (o lo que se resolvería en un orden que choca con un RESTRICT) se borra
     * antes a mano, y al final se barre toda tabla con columna tenant_id.
     */
    private function wipeTenant(Tenant $tenant): void
    {
        $id = (int) $tenant->id;
        $this->command?->warn("StagingSeeder: STAGING_SEED_RESET=true, se borra el tenant de staging (id {$id}) y sus datos.");

        $userIds = User::query()->where('tenant_id', $id)->pluck('id')->all();
        // whatsapp_configs no tiene tenant_id: se borran las que usan sólo los
        // canales de este tenant (las fake_ que creó este seeder).
        $waConfigIds = DB::table('channels')->where('tenant_id', $id)->whereNotNull('whatsapp_config_id')->pluck('whatsapp_config_id')->all();

        DB::transaction(function () use ($id, $userIds, $waConfigIds): void {
            foreach (['message_reactions', 'messages', 'invoice_recurrences', 'invoices'] as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                    DB::table($table)->where('tenant_id', $id)->delete();
                }
            }
            if ($userIds !== []) {
                foreach (['model_has_roles', 'model_has_permissions'] as $table) {
                    DB::table($table)->where('model_type', User::class)->whereIn('model_id', $userIds)->delete();
                }
                Schema::hasTable('personal_access_tokens') && DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $userIds)->delete();
                DB::table('users')->whereIn('id', $userIds)->where('tenant_id', $id)->delete();
            }
            DB::table('tenants')->where('id', $id)->delete();

            DB::table('whatsapp_configs')
                ->whereIn('id', $waConfigIds)
                ->where('phone_number_id', 'like', 'fake\\_%')
                ->whereNotIn('id', DB::table('channels')->whereNotNull('whatsapp_config_id')->select('whatsapp_config_id'))
                ->delete();
        });

        // Barrido: tablas con tenant_id sin FK en cascada. Varias pasadas por
        // si alguna depende de otra.
        $tables = collect(Schema::getTables())->pluck('name')
            ->filter(fn ($t) => Schema::hasColumn($t, 'tenant_id'))->values()->all();
        for ($pass = 0; $pass < 3; $pass++) {
            $pending = false;
            foreach ($tables as $table) {
                try {
                    DB::table($table)->where('tenant_id', $id)->delete();
                } catch (\Throwable) {
                    $pending = true;
                }
            }
            if (! $pending) {
                break;
            }
        }

        Storage::disk('public')->deleteDirectory("messages/{$id}/".self::MEDIA_DIR);
        Storage::disk('public')->deleteDirectory("media-assets/{$id}/".self::MEDIA_DIR);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // ── Tenant, usuarios, embudo, etiquetas ─────────────────────────────

    private function createTenantAndUsers(): void
    {
        // Con eventos: Tenant::created crea el pipeline "Ventas" con sus etapas.
        $tenant = Tenant::create([
            'name' => Catalog::TENANT_NAME,
            'timezone' => Catalog::TIMEZONE,
            'plan_id' => Plan::query()->where('key', 'enterprise')->value('id') ?? Plan::query()->where('key', 'pro')->value('id'),
            'status' => 'active',
            'response_time_goal_minutes' => 15,
            'cycle_time_goal_days' => 21,
            'revenue_goal_monthly' => 60000000,
        ]);
        $this->tenantId = (int) $tenant->id;

        app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $tenant->refresh();

        $password = Hash::make(Catalog::PASSWORD);
        $joined = date('Y-m-d H:i:s', $this->now - 90 * 86400);
        foreach (Catalog::USERS as $email => [$name, $role, $job]) {
            $user = User::create([
                'tenant_id' => $tenant->id,
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'email_verified_at' => now(),
                'job_title' => $job,
            ]);
            $user->syncRoles([$role]);
            TenantMembership::firstOrCreate(
                ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                ['joined_at' => $joined],
            );
            $this->users[$email] = (int) $user->id;
            $this->firstNames[(int) $user->id] = explode(' ', $name)[0];
        }
    }

    /** Prioridades del cliente del tenant (Tenant::created ya crea las de defecto). */
    private function loadPriorities(): void
    {
        ContactPriority::ensureDefaultsFor($this->tenantId);
        $this->priorities = DB::table('contact_priorities')->where('tenant_id', $this->tenantId)->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Prioridad del cliente: la mayoría baja/media o ninguna, pocos VIP, Oro,
     * Plata o Urgente. Las que van a Prioritarios sólo en chats que terminan
     * respondidos: así la pestaña arranca con los de seedLiveQueue() y no con
     * cada chat viejo sin contestar.
     */
    private function priorityFor(array $plan): ?int
    {
        $answered = end($plan['turns'])['dir'] === 'out';
        $roll = $plan['rand'][4] % 100;
        $name = match (true) {
            $answered && $roll < 3 => 'VIP',
            $answered && $roll < 7 => 'Oro',
            $answered && $roll < 12 => 'Plata',
            $answered && $roll < 14 => 'Urgente',
            $answered && $roll < 16 => 'Diamante',
            $answered && $roll < 18 => 'Bronce',
            $roll < 18 => 'Baja',
            $roll < 26 => 'Alta',
            $roll < 50 => 'Media',
            $roll < 70 => 'Baja',
            default => null,
        };

        return $name !== null ? ($this->priorities[$name] ?? null) : null;
    }

    private function loadPipeline(): void
    {
        // Si se llamó desde un seeder con WithoutModelEvents, Tenant::created
        // no corrió: se crea el pipeline predeterminado con sus etapas.
        $pipeline = Pipeline::defaultFor($this->tenantId);
        $this->pipelineId = (int) $pipeline->id;
        $this->pipelineName = (string) ($pipeline->name ?: 'Ventas');
        if (! PipelineStage::withoutGlobalScopes()->where('pipeline_id', $pipeline->id)->exists()) {
            $ts = date('Y-m-d H:i:s', $this->now);
            PipelineStage::insert(array_map(fn (array $s) => [
                ...$s, 'tenant_id' => $this->tenantId, 'pipeline_id' => $pipeline->id, 'created_at' => $ts, 'updated_at' => $ts,
            ], PipelineStage::defaultBlueprint()));
        }

        $keys = [1 => 'lead', 'interesado', 'mes', 'reunion1', 'reunion2', 'negociacion', 'cierre', 'reserva', 'ganado', 'partner', 'perdido'];
        $stages = PipelineStage::withoutGlobalScopes()->where('pipeline_id', $pipeline->id)->orderBy('sort_order')->get(['id', 'sort_order', 'name']);
        foreach ($stages->values() as $i => $stage) {
            if (isset($keys[$i + 1])) {
                $this->stages[$keys[$i + 1]] = (int) $stage->id;
            }
        }
        if (count($this->stages) < count($keys)) {
            throw new RuntimeException('StagingSeeder: el pipeline predeterminado no tiene las 11 etapas esperadas.');
        }
    }

    private function createTags(): void
    {
        $ts = date('Y-m-d H:i:s', $this->now - 80 * 86400);
        $rows = [];
        foreach (Catalog::TAGS as [$name, $color, $type]) {
            $rows[] = [
                'tenant_id' => $this->tenantId, 'created_by' => $this->users['admin@staging.bims'],
                'name' => $name, 'slug' => Catalog::slug($name), 'color' => $color, 'type' => $type,
                'description' => null, 'is_system' => false, 'created_at' => $ts, 'updated_at' => $ts,
            ];
        }
        DB::table('tags')->insert($rows);
        $this->tags = DB::table('tags')->where('tenant_id', $this->tenantId)->pluck('id', 'name')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Copia los archivos de muestra al disco "public", que es de donde
     * MessageMediaController (GET /api/messages/{id}/media) los sirve:
     * media_url = "/storage/<ruta en el disco>".
     */
    private function publishMedia(): void
    {
        $disk = Storage::disk('public');
        $dir = "messages/{$this->tenantId}/".self::MEDIA_DIR;
        foreach (Catalog::MEDIA as $key => [$file, $mime]) {
            $disk->put("{$dir}/{$file}", file_get_contents(__DIR__.'/Staging/media/'.$file));
            $this->media[$key] = ['url' => "/storage/{$dir}/{$file}", 'mime' => $mime, 'filename' => $file];
        }

        // Biblioteca de medios (pantalla de archivos / plantillas).
        $libraryDir = "media-assets/{$this->tenantId}/".self::MEDIA_DIR;
        $ts = date('Y-m-d H:i:s', $this->now - 45 * 86400);
        $rows = [];
        foreach (['pdf_catalogo', 'pdf_presupuesto', 'pdf_garantia', 'img_aire', 'img_heladera', 'img_lavarropas', 'img_tv'] as $key) {
            [$file, $mime] = Catalog::MEDIA[$key];
            $contents = file_get_contents(__DIR__.'/Staging/media/'.$file);
            $disk->put("{$libraryDir}/{$file}", $contents);
            $rows[] = [
                'tenant_id' => $this->tenantId, 'uploaded_by' => $this->users['admin@staging.bims'], 'contact_id' => null,
                'name' => $file, 'path' => "{$libraryDir}/{$file}", 'mime_type' => $mime, 'size' => strlen($contents),
                'purpose' => 'library', 'created_at' => $ts, 'updated_at' => $ts, 'deleted_at' => null,
            ];
        }
        DB::table('media_assets')->insert($rows);
    }

    /** @return array<string, array{id:int, type:string, profile:string, chats:int, sellers:list<int>}> */
    private function createChannels(): array
    {
        $ts = date('Y-m-d H:i:s', $this->now - 75 * 86400);
        $owner = $this->users['owner@staging.bims'];
        $channels = [];
        $n = 0;
        foreach (Catalog::CHANNELS as $key => [$type, $name, $chats, $profile, $sellerNums]) {
            $n++;
            $suffix = sprintf('%d%03d', $this->tenantId, $n);
            $base = [
                'tenant_id' => $this->tenantId, 'branch_id' => null, 'user_id' => $owner, 'name' => $name,
                'status' => 'active', 'ai_enabled' => false, 'handoff_whatsapp_alert_enabled' => false,
                'whatsapp_config_id' => null, 'instagram_config_id' => null, 'messenger_config_id' => null,
                'external_id' => null, 'created_at' => $ts, 'updated_at' => $ts,
            ];

            if ($type === 'whatsapp') {
                $configId = DB::table('whatsapp_configs')->insertGetId([
                    'phone_number_id' => "fake_pnid_{$suffix}",
                    'display_phone_number' => '+54 9 11 5000-'.sprintf('%04d', $n),
                    'waba_id' => "fake_waba_{$suffix}",
                    'business_id' => "fake_business_{$suffix}",
                    'verify_token' => "fake_verify_{$suffix}",
                    'bussines_token' => Crypt::encryptString("fake_token_staging_{$suffix}_NO_ES_UN_TOKEN_REAL"),
                    'ai_autoreply_default' => false,
                    'created_at' => $ts, 'updated_at' => $ts,
                ]);
                $row = [...$base, 'type' => '1', 'whatsapp_config_id' => $configId];
            } elseif ($type === 'instagram') {
                $configId = DB::table('instagram_configs')->insertGetId([
                    'tenant_id' => $this->tenantId,
                    'ig_user_id' => "fake_ig_{$suffix}",
                    'page_id' => "fake_page_{$suffix}",
                    'username' => ltrim(strstr($name, '@') ?: 'surhogar.demo', '@'),
                    'page_access_token' => Crypt::encryptString("fake_token_staging_{$suffix}_NO_ES_UN_TOKEN_REAL"),
                    'ai_autoreply_default' => false,
                    'created_at' => $ts, 'updated_at' => $ts,
                ]);
                $row = [...$base, 'type' => '2', 'instagram_config_id' => $configId, 'external_id' => "fake_ig_{$suffix}"];
            } else {
                $configId = DB::table('messenger_configs')->insertGetId([
                    'tenant_id' => $this->tenantId,
                    'page_id' => "fake_page_{$suffix}",
                    'page_name' => $name,
                    'page_access_token' => Crypt::encryptString("fake_token_staging_{$suffix}_NO_ES_UN_TOKEN_REAL"),
                    'ai_autoreply_default' => false,
                    'created_at' => $ts, 'updated_at' => $ts,
                ]);
                $row = [...$base, 'type' => '3', 'messenger_config_id' => $configId, 'external_id' => "fake_page_{$suffix}"];
            }

            $channelId = DB::table('channels')->insertGetId($row);
            $sellers = array_map(fn ($i) => $this->users["vendedor{$i}@staging.bims"], $sellerNums);
            DB::table('channel_user')->insert(array_map(fn ($uid) => [
                'channel_id' => $channelId, 'user_id' => $uid, 'created_at' => $ts, 'updated_at' => $ts,
            ], $sellers));

            $channels[$key] = ['id' => $channelId, 'type' => $type, 'profile' => $profile, 'chats' => $chats, 'sellers' => $sellers];
        }

        return $channels;
    }

    // ── Conversaciones ──────────────────────────────────────────────────

    private function seedChannel(string $key, array $channel): void
    {
        $plans = [];
        for ($i = 0; $i < $channel['chats']; $i++) {
            mt_srand(crc32("staging-seed|{$key}|{$i}"));
            $plan = $this->planConversation($channel, $i);
            if ($plan !== null) {
                $plans[] = $plan;
            }
            if (count($plans) >= 50) {
                $this->persistBlock($plans, $channel);
                $plans = [];
            }
        }
        if ($plans !== []) {
            $this->persistBlock($plans, $channel);
        }
        $this->flushMessages();
        $this->command?->info(sprintf('  %-32s %4d chats', Catalog::CHANNELS[$key][1], $channel['chats']));
    }

    private function stageWeights(string $profile): array
    {
        return match ($profile) {
            'postventa' => ['soporte' => 68, 'ganado' => 10, 'interesado' => 8, 'none' => 14],
            'mayorista' => ['lead' => 12, 'interesado' => 20, 'mes' => 5, 'reunion1' => 8, 'negociacion' => 14, 'cierre' => 8, 'reserva' => 6, 'ganado' => 12, 'perdido' => 10, 'partner' => 3, 'none' => 2],
            'instagram', 'facebook' => ['lead' => 26, 'interesado' => 26, 'mes' => 5, 'reunion1' => 6, 'reunion2' => 3, 'negociacion' => 6, 'cierre' => 3, 'reserva' => 3, 'ganado' => 8, 'partner' => 2, 'perdido' => 7, 'none' => 5],
            default => ['lead' => 18, 'interesado' => 22, 'mes' => 6, 'reunion1' => 8, 'reunion2' => 5, 'negociacion' => 9, 'cierre' => 5, 'reserva' => 4, 'ganado' => 11, 'partner' => 2, 'perdido' => 8, 'none' => 6],
        };
    }

    private function planConversation(array $channel, int $index): ?array
    {
        $profile = $channel['profile'];
        $stage = (string) Catalog::weighted($this->stageWeights($profile));
        $product = (string) Catalog::weighted(['aire' => 25, 'aire45' => 10, 'heladera' => 15, 'lavarropas' => 13, 'tv' => 12, 'ventilador' => 8, 'microondas' => 6, 'freezer' => 5, 'cocina' => 6]);
        $qty = $profile === 'mayorista' ? Catalog::pick([5, 6, 8, 10, 12, 15, 20, 24, 30, 40]) : (Catalog::chance(0.08) ? 2 : 1);
        [$city, $area] = Catalog::pick(Catalog::CITIES);
        $first = Catalog::pick(Catalog::FIRST_NAMES);
        $full = $first.' '.Catalog::pick(Catalog::LAST_NAMES);

        // Asignación: mayormente a un vendedor del canal; algunos a otro; otros sin asignar.
        $sellerIds = array_values(array_map(fn ($i) => $this->users["vendedor{$i}@staging.bims"], [1, 2, 3, 4]));
        $advanced = in_array($stage, ['reunion1', 'reunion2', 'negociacion', 'cierre', 'reserva', 'ganado'], true);
        $roll = mt_rand(1, 100);
        $assigned = match (true) {
            $roll <= 72 || $advanced => Catalog::pick($channel['sellers']),
            $roll <= 82 => Catalog::pick($sellerIds),
            default => null,
        };
        $sender = $assigned ?? Catalog::pick([$this->users['admin@staging.bims'], $this->users['owner@staging.bims']]);
        $sellerName = $this->firstNames[$sender];

        $closedStage = in_array($stage, ['ganado', 'perdido', 'partner', 'none'], true);
        $status = match (true) {
            $closedStage => Catalog::chance(0.65) ? 'closed' : 'open',
            $stage === 'soporte' => Catalog::chance(0.5) ? 'closed' : 'open',
            default => Catalog::chance(0.85) ? 'open' : 'pending',
        };
        $wantUnread = $status !== 'closed' && Catalog::chance($assigned === null ? 0.55 : 0.28);

        $ctx = [
            'first' => $first, 'full' => $full, 'seller' => $sellerName, 'product' => $product,
            'city' => $city, 'profile' => $profile, 'stage' => $stage, 'qty' => $qty,
            'mes' => Catalog::MONTHS[(int) date('n', strtotime('first day of next month', $this->now))],
        ];

        $turns = [];
        $returning = false;
        // Clientes que vuelven: una compra anterior completa antes del chat actual.
        if (! in_array($stage, ['lead', 'none', 'partner'], true) && $profile !== 'mayorista' && Catalog::chance(0.28)) {
            $previous = (string) Catalog::pick(array_values(array_diff(array_keys(Catalog::PRODUCTS), [$product])));
            $turns = (new ConversationScript([...$ctx, 'product' => $previous, 'stage' => 'ganado', 'profile' => 'ventas']))->build();
            $returning = true;
        }
        $script = new ConversationScript($ctx);
        $current = $script->build();
        if ($turns !== []) {
            $current[0]['gap'] = 'session';
        }
        $turns = [...$turns, ...$current];
        if ($wantUnread) {
            $turns = [...$turns, ...$script->unreadTail()];
        }

        $lastDaysAgo = $wantUnread
            ? (int) Catalog::weighted([0 => 55, 1 => 30, 2 => 15])
            : match ((string) Catalog::weighted(['today' => 30, 'week' => 28, 'month' => 27, 'old' => 15])) {
                'today' => mt_rand(0, 1),
                'week' => mt_rand(2, 7),
                'month' => mt_rand(8, 30),
                default => mt_rand(31, 58),
            };
        $turns = Timeline::place($turns, $lastDaysAgo, $this->now);
        if ($turns === []) {
            return null;
        }

        $this->contactSeq++;

        return [
            'index' => $index,
            'profile' => $profile,
            'seq' => $this->contactSeq,
            'stage' => $stage,
            'product' => $product,
            'qty' => $qty,
            'city' => $city,
            'area' => $area,
            'first' => $first,
            'full' => $full,
            'assigned' => $assigned,
            'sender' => $sender,
            'status' => $status,
            'unread' => $wantUnread,
            'returning' => $returning,
            'manual_unread' => ! $wantUnread && $status === 'open' && Catalog::chance(0.02),
            'turns' => $turns,
            'rand' => [mt_rand(), mt_rand(), mt_rand(), mt_rand(), mt_rand(), mt_rand()],
        ];
    }

    private function persistBlock(array $plans, array $channel): void
    {
        $type = $channel['type'];
        $tid = $this->tenantId;

        // Contactos
        $contactRows = [];
        $keyOf = [];
        foreach ($plans as $p => $plan) {
            $created = date('Y-m-d H:i:s', $plan['turns'][0]['at']);
            $seq = $plan['seq'];
            $phone = null;
            $external = null;
            $name = $plan['full'];
            if ($type === 'whatsapp') {
                $phone = Catalog::waPhone($seq, $plan['area']);
                $key = $phone;
            } else {
                $external = ($type === 'instagram' ? 'fake_igsid_' : 'fake_psid_').$tid.'_'.str_pad((string) $seq, 8, '0', STR_PAD_LEFT);
                $key = $external;
                if ($type === 'instagram' && $plan['rand'][0] % 7 === 0) {
                    $name = 'Instagram '.substr(md5($external), 0, 6);
                }
            }
            $keyOf[$p] = $key;
            $email = $plan['rand'][1] % 4 === 0
                ? strtolower(Catalog::slug($plan['full'])).$seq.'@example.com'
                : null;
            $contactRows[] = [
                'tenant_id' => $tid, 'branch_id' => null, 'name' => $name, 'phone' => $phone, 'email' => $email,
                'external_id' => $external, 'source' => $type === 'whatsapp' ? 'whatsapp' : ($type === 'instagram' ? 'instagram' : 'facebook'),
                'custom_data' => json_encode(['localidad' => $plan['city']], JSON_UNESCAPED_UNICODE),
                'priority_id' => $this->priorityFor($plan),
                'created_at' => $created, 'updated_at' => date('Y-m-d H:i:s', end($plan['turns'])['at']),
            ];
        }
        DB::table('contacts')->insert($contactRows);
        $column = $type === 'whatsapp' ? 'phone' : 'external_id';
        $contactIds = DB::table('contacts')->where('tenant_id', $tid)->whereIn($column, array_values($keyOf))->pluck('id', $column)->all();

        // Conversaciones
        $convRows = [];
        foreach ($plans as $p => $plan) {
            $last = end($plan['turns']);
            $lastAt = $last['at'];
            $archived = $plan['status'] === 'closed' && $lastAt < $this->now - 20 * 86400 && $plan['rand'][2] % 10 < 4;
            $convRows[] = [
                'tenant_id' => $tid, 'branch_id' => null, 'channel_id' => $channel['id'], 'contact_id' => (int) $contactIds[$keyOf[$p]],
                'kind' => 'direct', 'assigned_to' => $plan['assigned'], 'status' => $plan['status'],
                'manual_unread' => $plan['manual_unread'], 'ai_autoreply_enabled' => false, 'contact_language' => null,
                'last_message_at' => date('Y-m-d H:i:s', $lastAt),
                'last_message_content' => $this->previewOf($last),
                'pipeline_stage_id' => $this->stages[$plan['stage']] ?? null,
                'archived_at' => $archived ? date('Y-m-d H:i:s', $lastAt + 86400) : null,
                'created_at' => date('Y-m-d H:i:s', $plan['turns'][0]['at']),
                'updated_at' => date('Y-m-d H:i:s', $lastAt),
            ];
        }
        DB::table('conversations')->insert($convRows);
        $convIds = DB::table('conversations')->where('channel_id', $channel['id'])
            ->whereIn('contact_id', array_column($convRows, 'contact_id'))->pluck('id', 'contact_id')->all();

        $oppRows = [];
        $extra = ['taggables' => [], 'notes' => [], 'conversation_user' => []];
        foreach ($plans as $p => $plan) {
            $contactId = (int) $contactIds[$keyOf[$p]];
            $convId = (int) $convIds[$contactId];
            $this->bufferMessages($plan, $channel, $contactId, $convId);
            $plans[$p]['contact_id'] = $contactId;
            $plans[$p]['conversation_id'] = $convId;

            if (($opp = $this->opportunityRow($plan, $contactId, $convId)) !== null) {
                $oppRows[] = $opp;
            }
            $this->collectExtras($plan, $contactId, $convId, $extra);
        }

        if ($oppRows !== []) {
            DB::table('opportunities')->insert($oppRows);
            $this->counts['opportunities'] += count($oppRows);
        }
        $oppIds = DB::table('opportunities')->where('tenant_id', $tid)
            ->whereIn('conversation_id', array_values($convIds))->pluck('id', 'conversation_id')->all();

        $taskRows = [];
        foreach ($plans as $plan) {
            if (($task = $this->taskRow($plan, $oppIds[$plan['conversation_id']] ?? null)) !== null) {
                $taskRows[] = $task;
            }
        }

        foreach (array_chunk($extra['taggables'], self::CHUNK) as $chunk) {
            DB::table('taggables')->insert($chunk);
        }
        if ($extra['notes'] !== []) {
            DB::table('notes')->insert($extra['notes']);
        }
        if ($extra['conversation_user'] !== []) {
            DB::table('conversation_user')->insert($extra['conversation_user']);
        }
        if ($taskRows !== []) {
            DB::table('tasks')->insert($taskRows);
        }

        $this->counts['contacts'] += count($contactRows);
        $this->counts['conversations'] += count($convRows);
        $this->counts['taggables'] += count($extra['taggables']);
        $this->counts['notes'] += count($extra['notes']);
        $this->counts['tasks'] += count($taskRows);
    }

    private function bufferMessages(array $plan, array $channel, int $contactId, int $convId): void
    {
        $turns = $plan['turns'];
        $count = count($turns);
        $isWa = $channel['type'] === 'whatsapp';

        // Cola de entrantes sin leer: el tramo final de mensajes del contacto.
        $unreadFrom = $count;
        if ($plan['unread'] || ($turns[$count - 1]['dir'] === 'in' && $plan['status'] !== 'closed'
            && $turns[$count - 1]['at'] > $this->now - 3 * 86400 && $plan['rand'][3] % 2 === 0)) {
            for ($i = $count - 1; $i >= 0 && $turns[$i]['dir'] === 'in'; $i--) {
                $unreadFrom = $i;
            }
        }

        foreach ($turns as $i => $turn) {
            $at = $turn['at'];
            $in = $turn['dir'] === 'in';
            $nextOther = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($turns[$j]['dir'] !== $turn['dir']) {
                    $nextOther = $turns[$j]['at'];
                    break;
                }
            }

            $delivered = $at + mt_rand(1, 6);
            $readAt = null;
            $failedAt = null;
            $error = null;
            if ($in) {
                if ($i < $unreadFrom) {
                    $readAt = min($nextOther ?? PHP_INT_MAX, $at + mt_rand(20, 1500), $this->now - 30);
                    $readAt = max($readAt, $at);
                }
            } elseif ($nextOther !== null) {
                $readAt = max($delivered, min($nextOther - mt_rand(0, 60), $at + mt_rand(30, 7200)));
            } elseif (mt_rand(1, 100) <= 60) {
                $readAt = min($at + mt_rand(60, 5400), $this->now - 30);
                $readAt = max($readAt, $delivered);
            }
            if (! $in && $isWa && $nextOther === null && mt_rand(1, 1000) <= 8) {
                $delivered = null;
                $readAt = null;
                $failedAt = $at + 2;
                $error = '(#131047) Re-engagement message: pasaron más de 24 h desde el último mensaje del cliente.';
            }

            $media = $turn['media'] !== null ? $this->media[$turn['media']] : null;
            $this->messageBuffer[] = [
                'tenant_id' => $this->tenantId,
                'conversation_id' => $convId,
                'sender_type' => $in ? 'contact' : 'user',
                'sender_id' => $in ? $contactId : $plan['sender'],
                'content' => $turn['content'],
                'message_type' => $turn['type'],
                'contacts' => $turn['contacts'] !== null ? json_encode($turn['contacts'], JSON_UNESCAPED_UNICODE) : null,
                'media_url' => $media['url'] ?? null,
                'media_mime_type' => $media['mime'] ?? null,
                'media_filename' => $media['filename'] ?? null,
                'direction' => $in ? 'inbound' : 'outbound',
                'sent_from_native_app' => false,
                'external_id' => ($isWa ? 'wamid.FAKE_STAGING_' : 'fake_mid_staging_').$convId.'_'.$i,
                'delivered_at' => $delivered !== null ? date('Y-m-d H:i:s', $delivered) : null,
                'read_at' => $readAt !== null ? date('Y-m-d H:i:s', $readAt) : null,
                'played_at' => $turn['type'] === 'audio' && $readAt !== null ? date('Y-m-d H:i:s', $readAt + mt_rand(1, 120)) : null,
                'failed_at' => $failedAt !== null ? date('Y-m-d H:i:s', $failedAt) : null,
                'error_message' => $error,
                'created_at' => date('Y-m-d H:i:s', $at),
                'updated_at' => date('Y-m-d H:i:s', $readAt ?? $at),
            ];

            if (count($this->messageBuffer) >= self::CHUNK) {
                $this->flushMessages();
            }
        }
    }

    private function flushMessages(): void
    {
        if ($this->messageBuffer === []) {
            return;
        }
        DB::table('messages')->insert($this->messageBuffer);
        $this->counts['messages'] += count($this->messageBuffer);
        $this->messageBuffer = [];
    }

    /** Mismo texto que arma WhatsAppMessageService para la vista previa del chat. */
    private function previewOf(array $turn): string
    {
        $content = $turn['content'];

        return match ($turn['type']) {
            'image' => '📷 '.($content ?: 'Imagen'),
            'sticker' => '🏷️ Sticker',
            'audio' => '🎵 Audio',
            'document' => '📄 '.($content ?: ($this->media[$turn['media']]['filename'] ?? 'Documento')),
            'contacts' => '👤 '.($content ?: 'Contactos compartidos'),
            default => $content,
        };
    }

    /**
     * Una oportunidad por contacto (como máximo), simple: el título es el nombre
     * del embudo, sin producto ni monto. Sólo algunas (una de cada cuatro de las
     * que llegaron a negociación/cierre/ganado y una de cada diez de las demás)
     * traen producto y precio, para que el demo tenga montos reales.
     */
    private function opportunityRow(array $plan, int $contactId, int $convId): ?array
    {
        $stage = $plan['stage'];
        if ($stage === 'none' || ($stage === 'soporte' && $plan['rand'][4] % 10 >= 4)) {
            return null;
        }
        $stageKey = $stage === 'soporte' ? 'ganado' : $stage;
        [$productName, $price] = Catalog::PRODUCTS[$plan['product']];
        $advanced = in_array($stageKey, ['negociacion', 'cierre', 'reserva', 'ganado'], true);
        $withProduct = $stageKey !== 'partner' && $plan['rand'][4] % ($advanced ? 4 : 10) === 0;
        $unit = $plan['qty'] >= 5 ? round($price * 0.82 / 100) * 100 : $price;
        $value = $withProduct
            ? ($advanced ? round($unit * 0.9 / 1000) * 1000 * $plan['qty'] : $unit * $plan['qty'])
            : null;
        $outcome = match ($stageKey) {
            'ganado' => 'won',
            'perdido' => 'lost',
            default => 'open',
        };
        $first = $plan['turns'][0]['at'];
        $last = end($plan['turns'])['at'];

        return [
            'tenant_id' => $this->tenantId, 'branch_id' => null, 'pipeline_id' => $this->pipelineId,
            'contact_id' => $contactId, 'conversation_id' => $convId,
            'pipeline_stage_id' => $this->stages[$stageKey], 'assigned_to' => $plan['assigned'],
            'title' => $this->pipelineName, 'status' => $outcome,
            'source_type' => $plan['rand'][5] % 10 === 0 ? 'manual' : 'conversation',
            'value' => $value,
            'product_id' => null,
            'product_name' => $withProduct ? ($plan['qty'] >= 5 ? "{$plan['qty']} x {$productName}" : $productName) : null,
            'notes' => null,
            'last_activity_at' => date('Y-m-d H:i:s', $last),
            'closed_at' => $outcome !== 'open' ? date('Y-m-d H:i:s', $last) : null,
            'stage_set_by' => 'user', 'stage_set_at' => date('Y-m-d H:i:s', $last),
            'created_at' => date('Y-m-d H:i:s', $first + 600), 'updated_at' => date('Y-m-d H:i:s', $last),
        ];
    }

    private function collectExtras(array $plan, int $contactId, int $convId, array &$extra): void
    {
        $by = $plan['assigned'] ?? $this->users['admin@staging.bims'];
        $ts = date('Y-m-d H:i:s', $plan['turns'][0]['at'] + 3600);
        $stage = $plan['stage'];
        $want = [];
        $roll = fn (int $pct) => mt_rand(1, 100) <= $pct;
        if (in_array($stage, ['lead', 'interesado'], true) && $roll(40)) {
            $want[] = 'Consulta precio';
        }
        if ($roll(15)) {
            $want[] = 'Cuotas';
        }
        if (in_array($stage, ['reserva', 'ganado'], true) && $roll(60)) {
            $want[] = 'Pagó seña';
        }
        if ($stage === 'ganado' && $roll(20)) {
            $want[] = 'Cliente VIP';
        }
        if ($plan['qty'] >= 5 && $roll(90)) {
            $want[] = 'Mayorista';
        }
        if ($stage === 'soporte' && $roll(60)) {
            $want[] = 'Reclamo';
        }
        if ($plan['area'] !== '11' && $roll(70)) {
            $want[] = 'Envío al interior';
        }
        if ($plan['profile'] === 'instagram' && $roll(40)) {
            $want[] = 'Vino por Instagram Ads';
        }
        if ($plan['returning']) {
            $want[] = 'Recompra';
        }
        if ($stage === 'perdido' && $roll(15)) {
            $want[] = 'No contactar';
        }
        foreach (array_unique($want) as $tag) {
            foreach ([[Contact::class, $contactId], [Conversation::class, $convId]] as [$type, $id]) {
                $extra['taggables'][] = [
                    'tenant_id' => $this->tenantId, 'tag_id' => $this->tags[$tag], 'taggable_type' => $type,
                    'taggable_id' => $id, 'assigned_by' => $by, 'created_at' => $ts, 'updated_at' => $ts,
                ];
            }
        }

        if ($roll(20)) {
            $turns = $plan['turns'];
            $at = $turns[intdiv(count($turns), 2)]['at'] + mt_rand(60, 1800);
            $extra['notes'][] = [
                'tenant_id' => $this->tenantId, 'contact_id' => $contactId, 'conversation_id' => $convId, 'created_by' => $by,
                'body' => str_replace('{city}', $plan['city'], Catalog::pick(Catalog::NOTES)),
                'created_at' => date('Y-m-d H:i:s', min($at, $this->now - 60)), 'updated_at' => date('Y-m-d H:i:s', min($at, $this->now - 60)),
            ];
        }

        // Derivaciones: el chat también quedó compartido con otro vendedor.
        if ($plan['assigned'] !== null && $roll(6)) {
            $others = array_values(array_diff(array_map(fn ($i) => $this->users["vendedor{$i}@staging.bims"], [1, 2, 3, 4]), [$plan['assigned']]));
            $extra['conversation_user'][] = [
                'conversation_id' => $convId, 'user_id' => Catalog::pick($others), 'assigned_by' => $this->users['admin@staging.bims'],
                'created_at' => $ts, 'updated_at' => $ts,
            ];
        }
    }

    private function taskRow(array $plan, ?int $oppId): ?array
    {
        $stage = $plan['stage'];
        $chance = match (true) {
            in_array($stage, ['interesado', 'mes', 'reunion1', 'reunion2', 'negociacion', 'cierre', 'reserva'], true) => 45,
            $stage === 'soporte' => 30,
            $stage === 'ganado' => 10,
            default => 0,
        };
        if (mt_rand(1, 100) > $chance) {
            return null;
        }

        $templates = match ($stage) {
            'soporte' => [Catalog::TASKS[3], Catalog::TASKS[6]],
            'reunion1', 'reunion2' => [Catalog::TASKS[4], Catalog::TASKS[2], Catalog::TASKS[1]],
            'negociacion', 'cierre' => [Catalog::TASKS[2], Catalog::TASKS[1], Catalog::TASKS[7]],
            'reserva', 'ganado' => [Catalog::TASKS[5], Catalog::TASKS[3]],
            default => [Catalog::TASKS[0], Catalog::TASKS[1], Catalog::TASKS[7]],
        };
        [$type, $nameTpl] = Catalog::pick($templates);
        $name = strtr($nameTpl, ['{name}' => $plan['full'], '{product}' => Catalog::PRODUCTS[$plan['product']][3], '{city}' => $plan['city']]);

        $today = strtotime('today', $this->now);
        $deadline = $today + mt_rand(-10, 14) * 86400 + mt_rand(9, 18) * 3600 + (mt_rand(0, 1) * 1800);
        $past = $deadline < $this->now;
        $status = $past
            ? (string) Catalog::weighted(['hecho' => 35, 'cancelado' => 5, 'nuevo' => 30, 'en-curso' => 20, 'en-espera' => 10])
            : (string) Catalog::weighted(['nuevo' => 55, 'en-curso' => 30, 'reprogramado' => 10, 'en-espera' => 5]);
        if ($stage === 'ganado') {
            $status = 'hecho';
        }
        $isMeeting = in_array($type, ['reunion', 'visita'], true);
        $created = min(end($plan['turns'])['at'], $deadline - 86400);

        return [
            'tenant_id' => $this->tenantId, 'contact_id' => $plan['contact_id'], 'conversation_id' => $plan['conversation_id'],
            'opportunity_id' => $oppId, 'assigned_to' => $plan['assigned'] ?? $this->users['admin@staging.bims'],
            'name' => $name, 'status' => $status,
            'priority' => (string) Catalog::weighted(['baja' => 20, 'media' => 50, 'alta' => 25, 'critica' => 5]),
            'type' => $type, 'deadline' => date('Y-m-d H:i:s', $deadline),
            'description' => $isMeeting ? 'Coordinado por chat. Confirmar el día anterior.' : null,
            'reminders' => null, 'recurrence' => null, 'depends_on' => null, 'checklist' => null, 'attachments' => null, 'synced_calendars' => null,
            'completed_at' => $status === 'hecho' ? date('Y-m-d H:i:s', min($deadline, $this->now - 3600)) : null,
            'starts_at' => $isMeeting ? date('Y-m-d H:i:s', $deadline) : null,
            'ends_at' => $isMeeting ? date('Y-m-d H:i:s', $deadline + 3600) : null,
            'meeting_timezone' => $isMeeting ? Catalog::TIMEZONE : null,
            'created_at' => date('Y-m-d H:i:s', $created), 'updated_at' => date('Y-m-d H:i:s', min($created + 3600, $this->now)),
        ];
    }

    /** Tareas internas sin chat asociado (stock, caja, etc.). */
    private function seedLooseTasks(): void
    {
        mt_srand(crc32('staging-seed|loose-tasks'));
        $today = strtotime('today', $this->now);
        $items = [
            ['Revisar stock de aires para la temporada', 'owner@staging.bims', -2, 'en-curso', 'alta'],
            ['Cargar lista de precios de enero', 'admin@staging.bims', 3, 'nuevo', 'media'],
            ['Reunión de equipo de ventas', 'owner@staging.bims', 1, 'nuevo', 'media'],
            ['Conciliar señas recibidas por transferencia', 'admin@staging.bims', -1, 'nuevo', 'critica'],
            ['Preparar publicación de Instagram (promo cuotas)', 'vendedor3@staging.bims', 2, 'en-espera', 'baja'],
            ['Llamar al flete por entregas del sábado', 'vendedor4@staging.bims', 0, 'en-curso', 'alta'],
        ];
        $rows = [];
        foreach ($items as [$name, $email, $days, $status, $priority]) {
            $deadline = $today + $days * 86400 + 11 * 3600;
            $rows[] = [
                'tenant_id' => $this->tenantId, 'contact_id' => null, 'conversation_id' => null, 'opportunity_id' => null,
                'assigned_to' => $this->users[$email], 'name' => $name, 'status' => $status, 'priority' => $priority,
                'type' => str_starts_with($name, 'Reunión') ? 'reunion' : (str_starts_with($name, 'Llamar') ? 'llamado' : 'seguimiento'),
                'deadline' => date('Y-m-d H:i:s', $deadline), 'description' => null,
                'reminders' => null, 'recurrence' => null, 'depends_on' => null, 'checklist' => null, 'attachments' => null, 'synced_calendars' => null,
                'completed_at' => null,
                'starts_at' => str_starts_with($name, 'Reunión') ? date('Y-m-d H:i:s', $deadline) : null,
                'ends_at' => str_starts_with($name, 'Reunión') ? date('Y-m-d H:i:s', $deadline + 3600) : null,
                'meeting_timezone' => str_starts_with($name, 'Reunión') ? Catalog::TIMEZONE : null,
                'created_at' => date('Y-m-d H:i:s', $today - 5 * 86400), 'updated_at' => date('Y-m-d H:i:s', $today - 5 * 86400),
            ];
        }
        DB::table('tasks')->insert($rows);
        $this->counts['tasks'] += count($rows);
    }

    /** Algunas reacciones: el vendedor le pone 👍/❤️ a fotos y comprobantes del cliente. */
    private function seedReactions(): void
    {
        $rows = DB::table('messages')
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.tenant_id', $this->tenantId)
            ->where('messages.direction', 'inbound')
            ->where('messages.message_type', 'image')
            ->whereNotNull('conversations.assigned_to')
            ->whereRaw('messages.id % 3 = 0')
            ->get(['messages.id', 'messages.conversation_id', 'messages.created_at', 'conversations.assigned_to']);

        $insert = [];
        foreach ($rows as $i => $row) {
            $reactedAt = date('Y-m-d H:i:sP', strtotime((string) $row->created_at) + 120);
            $insert[] = [
                'tenant_id' => $this->tenantId, 'message_id' => $row->id, 'conversation_id' => $row->conversation_id,
                'reactor_type' => 'user', 'reactor_id' => $row->assigned_to, 'emoji' => $i % 2 === 0 ? '👍' : '❤️',
                'external_id' => null, 'reacted_at' => $reactedAt, 'created_at' => $reactedAt, 'updated_at' => $reactedAt,
            ];
        }
        foreach (array_chunk($insert, self::CHUNK) as $chunk) {
            DB::table('message_reactions')->insert($chunk);
        }
        $this->counts['message_reactions'] = count($insert);
    }

    /**
     * Cola "en vivo" para que Prioritarios y Demorados tengan unos pocos chats
     * apenas termina el seed: clientes que escribieron hace minutos. Toma chats
     * de WhatsApp abiertos, respondidos y quietos hace más de un día.
     */
    /** @return list<int> ids de los chats de la cola */
    private function seedLiveQueue(): array
    {
        // [prioridad, minutos de espera, mensaje, respondido hace N segundos (o null)]
        $queue = [
            ['VIP', 2, 'Hola! Necesito confirmar hoy la entrega del pedido, ¿me ayudás?', null],
            ['Urgente', 1, 'Urgente: me llegó el equipo con la caja rota 😟', null],
            ['Oro', 4, 'Buenas, ¿me pasás el total con la instalación incluida?', null],
            ['Plata', 23, '¿Pudieron ver lo que les consulté recién?', null],
            ['Diamante', 14, 'Hola, ¿sigue vigente el precio mayorista?', null],
            ['Media', 18, 'Buenas tardes, ¿tienen stock del modelo que vimos?', null],
            [null, 37, 'Hola? ¿Alguien me puede responder?', null],
            ['Baja', 11, '¿Hacen envíos al interior?', null],
            ['VIP', 12, 'Te mando la dirección de entrega así lo agendás.', 20],
        ];

        $candidates = DB::table('conversations')
            ->join('channels', 'channels.id', '=', 'conversations.channel_id')
            ->where('conversations.tenant_id', $this->tenantId)
            ->where('channels.type', 1)
            ->where('conversations.status', 'open')
            ->whereNull('conversations.archived_at')
            ->where('conversations.manual_unread', false)
            ->where('conversations.last_message_at', '<', date('Y-m-d H:i:s', $this->now - 86400))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('messages as m')
                ->whereColumn('m.conversation_id', 'conversations.id')
                ->whereColumn('m.created_at', 'conversations.last_message_at')
                ->where('m.direction', 'outbound'))
            ->orderBy('conversations.id')
            ->limit(count($queue))
            ->get(['conversations.id', 'conversations.contact_id', 'conversations.assigned_to']);

        $replies = ['¡Hola! Ya lo reviso y te confirmo 🙌', 'Perfecto, ya te respondo con los detalles.'];
        foreach ($candidates as $i => $conversation) {
            [$priority, $waitMinutes, $text, $repliedAgo] = $queue[$i];
            DB::table('contacts')->where('id', $conversation->contact_id)
                ->update(['priority_id' => $priority !== null ? ($this->priorities[$priority] ?? null) : null]);

            // Hora real (no $this->now, redondeado al minuto): el minuto de gracia tiene que verse al terminar.
            $liveNow = time();
            $inboundAt = $liveNow - $waitMinutes * 60;
            $rows = [[
                'at' => $inboundAt, 'dir' => 'inbound', 'sender_type' => 'contact', 'sender_id' => $conversation->contact_id, 'content' => $text,
            ]];
            if ($repliedAgo !== null) {
                $rows[] = [
                    'at' => $liveNow - $repliedAgo, 'dir' => 'outbound', 'sender_type' => 'user',
                    'sender_id' => $conversation->assigned_to ?? $this->users['admin@staging.bims'], 'content' => $replies[$i % 2],
                ];
            }

            foreach ($rows as $n => $row) {
                $at = date('Y-m-d H:i:s', $row['at']);
                DB::table('messages')->insert([
                    'tenant_id' => $this->tenantId, 'conversation_id' => $conversation->id,
                    'sender_type' => $row['sender_type'], 'sender_id' => $row['sender_id'], 'content' => $row['content'],
                    'message_type' => 'text', 'direction' => $row['dir'], 'sent_from_native_app' => false,
                    'external_id' => 'wamid.FAKE_STAGING_LIVE_'.$conversation->id.'_'.$n,
                    'delivered_at' => $at, 'read_at' => $row['dir'] === 'outbound' ? null : ($repliedAgo !== null ? $at : null),
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                $this->counts['messages']++;
            }

            $last = end($rows);
            DB::table('conversations')->where('id', $conversation->id)->update([
                'last_message_at' => date('Y-m-d H:i:s', $last['at']),
                'last_message_content' => $last['content'],
                'updated_at' => date('Y-m-d H:i:s', $last['at']),
            ]);
        }

        return $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Muchos guiones terminan con un mensaje del cliente ("gracias!", la cola
     * sin leer). Sin respuesta, cientos de chats viejos caerían en Demorados.
     * Se responden todos salvo los 8 sin leer más recientes (la demora real de
     * la demo): los leídos con un cierre desde el CRM; los sin leer, desde el
     * celular (coexistence), que no los marca leídos y no tapa "No leídos".
     */
    private function answerStaleWaits(array $liveIds): void
    {
        $waiting = DB::table('conversations')
            ->where('tenant_id', $this->tenantId)
            ->whereNull('archived_at')
            ->whereNotNull('awaiting_reply_since')
            ->whereNotIn('id', $liveIds)
            ->orderByDesc('last_message_at')
            ->get(['id', 'assigned_to', 'last_message_at', 'channel_id']);
        $unreadIds = DB::table('messages')
            ->where('tenant_id', $this->tenantId)
            ->whereIn('conversation_id', $waiting->pluck('id'))
            ->where('direction', 'inbound')
            ->whereNull('read_at')
            ->distinct()
            ->pluck('conversation_id')
            ->flip();
        $waTypes = DB::table('channels')->where('tenant_id', $this->tenantId)->pluck('type', 'id');

        $closings = ['¡De nada! Cualquier cosa nos escribís 👋', 'Genial, quedamos así. ¡Gracias!', 'Perfecto 🙌 Te aviso cualquier novedad.'];
        $fromPhone = ['Te respondo en un rato 🙌', 'Ahora lo veo y te digo!', 'Dale, ya te confirmo.'];
        $keptUnread = 0;
        $rows = [];
        foreach ($waiting as $i => $conversation) {
            $unread = $unreadIds->has($conversation->id);
            if ($unread && $keptUnread < 8) {
                $keptUnread++;

                continue;
            }

            $lastAt = strtotime((string) $conversation->last_message_at);
            $at = min($lastAt + 120 + ($conversation->id % 13) * 60, $this->now - 5 * 60);
            $at = max($at, $lastAt + 1);
            $content = $unread ? $fromPhone[$i % 3] : $closings[$i % 3];
            $isWa = (int) ($waTypes[$conversation->channel_id] ?? 0) === 1;
            $ts = date('Y-m-d H:i:s', $at);
            $rows[] = [
                'tenant_id' => $this->tenantId, 'conversation_id' => $conversation->id,
                'sender_type' => 'user', 'sender_id' => $conversation->assigned_to ?? $this->users['admin@staging.bims'],
                'content' => $content, 'message_type' => 'text', 'direction' => 'outbound',
                'sent_from_native_app' => $unread && $isWa,
                'external_id' => ($isWa ? 'wamid.FAKE_STAGING_CLOSE_' : 'fake_mid_staging_close_').$conversation->id,
                'delivered_at' => $ts, 'read_at' => null, 'created_at' => $ts, 'updated_at' => $ts,
            ];
            DB::table('conversations')->where('id', $conversation->id)->update([
                'last_message_at' => $ts, 'last_message_content' => $content, 'updated_at' => $ts,
            ]);
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('messages')->insert($chunk);
        }
        $this->counts['messages'] += count($rows);
    }

    private function reportReplyTabs(): void
    {
        $priority = (new Conversation)->newQueryWithoutScopes()->where('tenant_id', $this->tenantId);
        $delayed = clone $priority;
        $state = app(ConversationReplyState::class);
        $state->applyPriorityFilter($priority);
        $state->applyDelayedFilter($delayed, ConversationReplyState::DEFAULT_DELAY_MINUTES);
        $this->command?->info(sprintf('Pestañas al terminar: Prioritarios %d · Demorados %d', $priority->count(), $delayed->count()));
    }

    private function printCredentials(): void
    {
        $front = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $this->command?->info("Login: {$front}/login   (FRONTEND_URL de este entorno)");
        $this->command?->table(
            ['Email', 'Nombre', 'Rol', 'Contraseña'],
            collect(Catalog::USERS)->map(fn ($u, $email) => [$email, $u[0], $u[1], Catalog::PASSWORD])->values()->all(),
        );
    }
}
