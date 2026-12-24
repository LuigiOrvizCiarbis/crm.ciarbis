<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactOrigin;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Backfill del Origen de los contactos viejos e Importado para los que entran por CSV. */
class ContactOriginBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_fills_origins_by_first_chat_agenda_window_and_batches(): void
    {
        [$user, $tenant] = $this->owner();
        $t0 = CarbonImmutable::parse('2026-09-17 13:00:00');
        $wpA = $this->whatsapp($tenant, $user, 'WP Herramientas', $t0);
        $wpB = $this->whatsapp($tenant, $user, 'WP Autopartes', $t0->addMinutes(30));
        $ig = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::INSTAGRAM, 'name' => 'IG', 'status' => 'active']);
        $manualId = ContactOrigin::manualIdFor($tenant->id);
        $referido = ContactOrigin::where('tenant_id', $tenant->id)->where('name', 'Referido')->value('id');

        // Con chats: primero por IG y después por WP A → Origen IG, también en WP A.
        $chatted = $this->contact($tenant, 'whatsapp', $t0->subDays(10));
        Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $ig->id, 'contact_id' => $chatted->id, 'status' => 'open', 'created_at' => $t0->subDays(9)]);
        Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $wpA->id, 'contact_id' => $chatted->id, 'status' => 'open', 'created_at' => $t0->subDays(8)]);
        // Agenda: sólo en la ventana de A, sólo en la de B, en las dos, y antes de cualquiera.
        $agendaA = $this->contact($tenant, 'whatsapp', $t0->addMinutes(10));
        $agendaB = $this->contact($tenant, 'whatsapp', $t0->addMinutes(80));
        $agendaBoth = $this->contact($tenant, 'whatsapp', $t0->addMinutes(40));
        $agendaBefore = $this->contact($tenant, 'whatsapp', $t0->subDay());
        // Importados: 20 en el mismo segundo, la mitad con el Manual que puso la migración de V5.15.
        $batchAt = $t0->subDays(30);
        $imported = collect(range(1, 20))->map(fn (int $i) => $this->contact($tenant, 'manual', $batchAt, $i % 2 ? $manualId : null));
        $manual = $this->contact($tenant, 'manual', $t0->subDays(3));
        $kept = $this->contact($tenant, 'manual', $t0->subDays(2), $referido);
        // Simula datos previos a V5.15: los chats de arriba ya dejaron el canal; se borra.
        DB::table('contacts')->where('id', $chatted->id)->update(['origin_channel_id' => null]);

        $snapshot = fn () => DB::table('contacts')->where('tenant_id', $tenant->id)->orderBy('id')->get(['id', 'origin_channel_id', 'contact_origin_id', 'updated_at'])->toArray();
        $before = $snapshot();

        $this->artisan('contacts:backfill-origins', ['--tenant' => [$tenant->id], '--dry-run' => true])
            ->expectsOutputToContain('RESUMEN (simulación: no se cambió nada)')
            ->assertSuccessful();
        $this->assertEquals($before, $snapshot(), 'el dry-run no cambia nada');

        $this->artisan('contacts:backfill-origins', ['--tenant' => [$tenant->id]])->assertSuccessful();

        $importedId = ContactOrigin::where('tenant_id', $tenant->id)->where('kind', ContactOrigin::KIND_IMPORTED)->value('id');
        $agendaId = ContactOrigin::where('tenant_id', $tenant->id)->where('kind', ContactOrigin::KIND_WHATSAPP_AGENDA)->value('id');
        $this->assertNotNull($agendaId, 'crea la agenda sin número sólo cuando hace falta');

        $origin = fn (Contact $c) => [DB::table('contacts')->where('id', $c->id)->value('origin_channel_id'), DB::table('contacts')->where('id', $c->id)->value('contact_origin_id')];
        $this->assertSame([$ig->id, null], $origin($chatted));
        $this->assertSame([$wpA->id, null], $origin($agendaA));
        $this->assertSame([$wpB->id, null], $origin($agendaB));
        $this->assertSame([null, $agendaId], $origin($agendaBoth));
        $this->assertSame([null, $agendaId], $origin($agendaBefore));
        $imported->each(fn (Contact $c) => $this->assertSame([null, $importedId], $origin($c)));
        $this->assertSame([null, $manualId], $origin($manual));
        $this->assertSame([null, $referido], $origin($kept));
        $this->assertSame(
            DB::table('contacts')->where('id', $kept->id)->value('updated_at'),
            collect($before)->firstWhere('id', $kept->id)->updated_at,
            'no mueve "Últ. contacto"',
        );

        // Idempotente.
        $after = $snapshot();
        $this->artisan('contacts:backfill-origins', ['--tenant' => [$tenant->id]])->assertSuccessful();
        $this->assertEquals($after, $snapshot());

        // "Todos los WhatsApp" también trae la agenda sin número; un canal encuentra a quien sólo chateó por él.
        $ids = fn (string $query) => collect($this->getJson("/api/contacts?per_page=100&{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$chatted->id, $agendaA->id, $agendaB->id, $agendaBoth->id, $agendaBefore->id], $ids('origin_types=whatsapp'));
        $this->assertEqualsCanonicalizing([$chatted->id, $agendaA->id], $ids("origin_channels={$wpA->id}"));

        $counts = $this->getJson('/api/contacts/origin-counts')->assertOk()->json('data');
        $this->assertEquals([$ig->id => 1, $wpA->id => 2, $wpB->id => 1], $counts['channels']);
        $this->assertEquals(['whatsapp' => 5, 'instagram' => 1], $counts['types']);
        $this->assertEquals([$importedId => 20, $manualId => 1, $referido => 1, $agendaId => 2], $counts['origins']);
    }

    public function test_tenant_with_a_single_whatsapp_gets_all_agenda_contacts(): void
    {
        [$user, $tenant] = $this->owner();
        $only = $this->whatsapp($tenant, $user, 'WP', null);
        $old = $this->contact($tenant, 'whatsapp', CarbonImmutable::parse('2025-01-01 10:00:00'));

        $this->artisan('contacts:backfill-origins', ['--tenant' => [$tenant->id]])->assertSuccessful();

        $this->assertSame($only->id, (int) DB::table('contacts')->where('id', $old->id)->value('origin_channel_id'));
    }

    public function test_csv_import_sets_imported_origin(): void
    {
        [, $tenant] = $this->owner();
        $file = UploadedFile::fake()->createWithContent('contacts.csv', "name,phone\nJuan,+5491111\nMaria,+5492222\n");

        $this->postJson('/api/contacts/import', ['file' => $file, 'mapping' => json_encode(['name' => 0, 'phone' => 1])])
            ->assertOk()->assertJsonPath('data.imported', 2);

        $importedId = ContactOrigin::where('tenant_id', $tenant->id)->where('kind', ContactOrigin::KIND_IMPORTED)->value('id');
        $this->assertSame(2, Contact::where('tenant_id', $tenant->id)->where('contact_origin_id', $importedId)->count());
    }

    private function contact(Tenant $tenant, string $source, CarbonImmutable $at, ?int $originId = null): Contact
    {
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'C '.uniqid(), 'source' => $source]);
        DB::table('contacts')->where('id', $contact->id)->update(['created_at' => $at, 'updated_at' => $at, 'contact_origin_id' => $originId]);

        return $contact;
    }

    private function whatsapp(Tenant $tenant, User $user, string $name, ?CarbonImmutable $syncedAt): Channel
    {
        $config = new WhatsAppConfig(['phone_number_id' => 'P'.uniqid(), 'waba_id' => 'W'.uniqid(), 'display_phone_number' => '+54 11 0000-0000']);
        $config->setEncryptedToken('TOKEN');
        $config->contact_sync_first_webhook_at = $syncedAt;
        $config->save();

        return Channel::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::WHATSAPP,
            'name' => $name, 'status' => 'active', 'whatsapp_config_id' => $config->id,
        ]);
    }

    /** @return array{0: User, 1: Tenant} */
    private function owner(): array
    {
        $tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');
        Sanctum::actingAs($user);

        return [$user, $tenant];
    }
}
