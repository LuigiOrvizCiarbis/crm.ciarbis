<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Models\AdReferral;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Support\ContactFieldRegistry;
use Database\Seeders\Staging\MetricsDemo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** La demo de Métricas del StagingSeeder se puede correr varias veces sin duplicar. */
class StagingMetricsDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_fields_ads_and_without_stage_once(): void
    {
        $tenant = $this->createTenantWithRoles();
        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        $pipeline = Pipeline::defaultFor($tenant->id);
        $stage = PipelineStage::withoutGlobalScopes()->where('pipeline_id', $pipeline->id)->orderBy('sort_order')->firstOrFail();

        $channels = [
            Channel::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'type' => ChannelType::WHATSAPP, 'name' => 'WA', 'status' => 'active']),
            Channel::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'type' => ChannelType::INSTAGRAM, 'name' => 'IG', 'status' => 'active']),
        ];

        // Un contacto ya tiene cargado el tipo: la demo no lo pisa.
        $kept = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Ya cargado', 'source' => 'manual', 'custom_data' => [MetricsDemo::FIELD_CUSTOMER_TYPE => 'Mayorista']]);
        for ($i = 0; $i < 120; $i++) {
            $contact = $i === 0 ? $kept : Contact::create(['tenant_id' => $tenant->id, 'name' => "Contacto {$i}", 'source' => 'manual']);
            $conversation = Conversation::create([
                'tenant_id' => $tenant->id,
                'channel_id' => $channels[$i % 2]->id,
                'contact_id' => $contact->id,
                'last_message_at' => now()->subDays($i % 30),
            ]);
            if ($i < 30) {
                Opportunity::create([
                    'tenant_id' => $tenant->id,
                    'pipeline_id' => $pipeline->id,
                    'contact_id' => $contact->id,
                    'conversation_id' => $conversation->id,
                    'pipeline_stage_id' => $stage->id,
                    'title' => 'Oportunidad',
                    'status' => 'open',
                    'source_type' => 'conversation',
                ]);
            }
        }

        $first = MetricsDemo::seed($tenant->id, time());
        $second = MetricsDemo::seed($tenant->id, time());

        $fields = ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get()->keyBy('key');
        // Tipo de cliente es el campo fijo con sus opciones de fábrica; la demo no crea uno propio.
        $this->assertTrue($fields[MetricsDemo::FIELD_CUSTOMER_TYPE]->is_system);
        $this->assertArrayNotHasKey(MetricsDemo::LEGACY_FIELD_CUSTOMER_TYPE, $fields->all());
        $factory = ContactFieldRegistry::TIPO_CLIENTE_CHOICES;
        Contact::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get()
            ->each(fn (Contact $contact) => isset($contact->custom_data[MetricsDemo::FIELD_CUSTOMER_TYPE])
                && $this->assertContains($contact->custom_data[MetricsDemo::FIELD_CUSTOMER_TYPE], $factory));
        $this->assertSame('multi_select', $fields[MetricsDemo::FIELD_INTEREST]->type->value);
        // Los campos fijos de Contactos (is_system) los crea el tenant, no el demo.
        $this->assertCount(1, $fields->reject(fn (ContactField $field) => $field->is_system));

        $this->assertSame(80, AdReferral::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        // Cada anuncio coincide con la plataforma de su canal.
        AdReferral::withoutGlobalScopes()->where('tenant_id', $tenant->id)->with('channel')->get()
            ->each(fn (AdReferral $ad) => $this->assertSame($ad->channel->type === ChannelType::WHATSAPP ? 'whatsapp' : 'instagram', $ad->platform));

        $this->assertSame(15, Opportunity::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('pipeline_stage_id')->count());
        $this->assertSame('Mayorista', $kept->fresh()->custom_data[MetricsDemo::FIELD_CUSTOMER_TYPE]);

        $filled = Contact::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get()
            ->filter(fn (Contact $contact) => isset($contact->custom_data[MetricsDemo::FIELD_INTEREST]))->count();
        $this->assertGreaterThan(40, $filled);
        $this->assertLessThan(120, $filled);

        $this->assertSame(80, $first['demo_ad_referrals']);
        $this->assertSame(15, $first['demo_without_stage']);
        $this->assertGreaterThan(0, $first['demo_custom_values']);
        $this->assertSame(['demo_custom_values' => 0, 'demo_ad_referrals' => 0, 'demo_without_stage' => 0], $second);
    }

    public function test_merges_the_old_demo_customer_type_field_into_the_fixed_one(): void
    {
        $tenant = $this->createTenantWithRoles();
        DB::table('contact_fields')->insert([
            'tenant_id' => $tenant->id,
            'key' => MetricsDemo::LEGACY_FIELD_CUSTOMER_TYPE,
            'label' => 'Tipos de clientes',
            'type' => 'select',
            'options' => json_encode(['choices' => ['Minorista', 'Mayorista']]),
            'is_required' => false,
            'is_unique' => false,
            'display_order' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $mapped = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Viejo', 'source' => 'manual', 'custom_data' => [MetricsDemo::LEGACY_FIELD_CUSTOMER_TYPE => 'Minorista']]);
        $kept = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Con fijo', 'source' => 'manual', 'custom_data' => [
            MetricsDemo::LEGACY_FIELD_CUSTOMER_TYPE => 'Mayorista',
            MetricsDemo::FIELD_CUSTOMER_TYPE => 'Partner',
        ]]);

        MetricsDemo::seed($tenant->id, time());

        $this->assertSame(['tipo_cliente' => 'Monotributista'], array_intersect_key($mapped->fresh()->custom_data, ['tipo_cliente' => 1, 'tipos_de_clientes' => 1]));
        $this->assertSame(['tipo_cliente' => 'Partner'], array_intersect_key($kept->fresh()->custom_data, ['tipo_cliente' => 1, 'tipos_de_clientes' => 1]));
        $this->assertFalse(DB::table('contact_fields')->where('tenant_id', $tenant->id)->where('key', MetricsDemo::LEGACY_FIELD_CUSTOMER_TYPE)->exists());
    }
}
