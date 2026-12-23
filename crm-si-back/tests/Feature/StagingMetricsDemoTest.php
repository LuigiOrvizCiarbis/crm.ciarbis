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
use Database\Seeders\Staging\MetricsDemo;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame('Tipos de clientes', $fields[MetricsDemo::FIELD_CUSTOMER_TYPE]->label);
        $this->assertSame('multi_select', $fields[MetricsDemo::FIELD_INTEREST]->type->value);
        // Los campos fijos de Contactos (is_system) los crea el tenant, no el demo.
        $this->assertCount(2, $fields->reject(fn (ContactField $field) => $field->is_system));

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
}
