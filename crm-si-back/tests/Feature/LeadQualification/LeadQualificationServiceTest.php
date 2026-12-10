<?php

namespace Tests\Feature\LeadQualification;

use App\Enums\AiBookingStatus;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Task;
use App\Models\UserNotification;
use App\Models\WhatsAppCheckout;
use App\Services\Ai\AiExtractionResult;
use App\Services\Ai\LeadQualification\LeadQualificationService;
use App\Services\Ai\LeadQualification\QualificationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLeadQualifierScenario;
use Tests\TestCase;

class LeadQualificationServiceTest extends TestCase
{
    use BuildsLeadQualifierScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQualifierScenario();
    }

    public function test_moves_forward_on_its_own_with_a_verified_quote_and_keeps_the_reason(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Hola! ¿Cuánto sale el plan mensual? Me interesa para mi local.');
        $this->provider->willReturn($this->decision($this->stage('Interesado'), 'cuánto sale el plan mensual', 'contact', 'medium'));

        app(LeadQualificationService::class)->run($contact);

        $opportunity->refresh();
        $this->assertSame($this->stage('Interesado')->id, $opportunity->pipeline_stage_id);
        $this->assertSame(Opportunity::STAGE_SET_BY_AI, $opportunity->stage_set_by);

        $qualification = LeadQualification::withoutGlobalScopes()->sole();
        $this->assertSame(LeadQualification::OUTCOME_MOVED, $qualification->outcome);
        $this->assertSame('El cliente avanzó en la conversación.', $qualification->reason);
        $this->assertSame('cuánto sale el plan mensual', $qualification->evidence);
        $this->assertNull($qualification->suggestion_status);

        // El modelo leyó las etapas con sus criterios y la conversación delimitada.
        $this->assertStringContainsString('Mostró interés concreto', $this->provider->calls[0]['text']);
        $this->assertStringContainsString('· Cliente] Hola! ¿Cuánto sale el plan mensual?', $this->provider->calls[0]['text']);
    }

    public function test_going_back_without_high_confidence_only_suggests_and_notifies(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Negociación'));
        $this->say($conversation, 'contact', 'La verdad lo voy a pensar un tiempo más');
        $this->provider->willReturn($this->decision($this->stage('Interesado'), 'lo voy a pensar un tiempo más', 'contact', 'medium'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Negociación')->id, $opportunity->fresh()->pipeline_stage_id);
        $qualification = LeadQualification::withoutGlobalScopes()->sole();
        $this->assertSame(LeadQualification::OUTCOME_SUGGESTED, $qualification->outcome);
        $this->assertSame(LeadQualification::SUGGESTION_PENDING, $qualification->suggestion_status);
        $this->assertSame(QualificationPolicy::REASON_NEEDS_HIGH_CONFIDENCE, $qualification->suggest_reason);

        $notification = UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->sole();
        $this->assertSame(NotificationType::LEAD_STAGE_SUGGESTED->value, $notification->type instanceof NotificationType ? $notification->type->value : $notification->type);
    }

    public function test_initial_analysis_leaves_suggestions_in_the_queue_without_notifying(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero saber el precio del plan anual');
        $this->provider->willReturn($this->decision($this->stage('Interesado'), 'quiero saber el precio del plan anual', 'contact'));

        app(LeadQualificationService::class)->run($contact, forceSuggest: true);

        $this->assertTrue(LeadQualification::withoutGlobalScopes()->sole()->isPending());
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
    }

    public function test_never_moves_into_a_locked_stage_even_when_the_client_says_they_paid(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Cierre'));
        $this->say($conversation, 'contact', 'Listo, ya te transferí la seña');
        $this->provider->willReturn($this->decision($this->stage('Oferta/Adelanto/Reserva'), 'ya te transferí la seña', 'contact'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Cierre')->id, $opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(QualificationPolicy::REASON_LOCKED, LeadQualification::withoutGlobalScopes()->sole()->suggest_reason);
    }

    public function test_suggest_mode_never_moves(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => Pipeline::QUALIFIER_SUGGEST]);
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero saber el precio del plan anual');
        $this->provider->willReturn($this->decision($this->stage('Interesado'), 'quiero saber el precio del plan anual', 'contact'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Lead/Prospecto')->id, $opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(QualificationPolicy::REASON_MODE_SUGGEST, LeadQualification::withoutGlobalScopes()->sole()->suggest_reason);
    }

    public function test_respects_a_stage_set_by_a_person(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->actingAs($this->owner);
        $opportunity->moveToStage($this->stage('1era Reunión'));
        auth()->forgetGuards();
        $this->assertSame(Opportunity::STAGE_SET_BY_USER, $opportunity->fresh()->stage_set_by);

        $this->say($conversation, 'contact', 'Ya hicimos la reunión, mandame la propuesta');
        $this->provider->willReturn($this->decision($this->stage('Negociación'), 'mandame la propuesta', 'contact'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('1era Reunión')->id, $opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(QualificationPolicy::REASON_HUMAN_OWNED, LeadQualification::withoutGlobalScopes()->sole()->suggest_reason);
    }

    public function test_two_open_opportunities_in_the_same_pipeline_are_only_suggested(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $first = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $second = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'), ['title' => 'Otro producto']);
        $this->say($conversation, 'contact', 'Me interesa el precio de los dos');
        $this->provider
            ->willReturn($this->decision($this->stage('Interesado'), 'me interesa el precio de los dos', 'contact'))
            ->willReturn($this->decision($this->stage('Interesado'), 'me interesa el precio de los dos', 'contact'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Lead/Prospecto')->id, $first->fresh()->pipeline_stage_id);
        $this->assertSame($this->stage('Lead/Prospecto')->id, $second->fresh()->pipeline_stage_id);
        $this->assertSame(
            [QualificationPolicy::REASON_MULTIPLE_OPPORTUNITIES, QualificationPolicy::REASON_MULTIPLE_OPPORTUNITIES],
            LeadQualification::withoutGlobalScopes()->orderBy('id')->pluck('suggest_reason')->all(),
        );
    }

    public function test_an_invented_quote_or_one_only_the_bot_said_does_not_move(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Interesado'));
        $this->say($conversation, 'contact', 'Dale, gracias');
        $this->say($conversation, 'bot', 'Perfecto, te agendé la reunión para el martes a las 10');
        $this->provider
            ->willReturn($this->decision($this->stage('1era Reunión'), 'te agendé la reunión para el martes', 'contact'))
            ->willReturn($this->decision($this->stage('1era Reunión'), 'confirmo la reunión del martes', 'contact'));

        app(LeadQualificationService::class)->run($contact);
        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Interesado')->id, $opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(
            [QualificationPolicy::REASON_UNVERIFIED_EVIDENCE, QualificationPolicy::REASON_UNVERIFIED_EVIDENCE],
            LeadQualification::withoutGlobalScopes()->orderBy('id')->pluck('suggest_reason')->all(),
        );
        // La sugerencia nueva reemplazó a la anterior.
        $this->assertSame(1, LeadQualification::withoutGlobalScopes()->pending()->count());
    }

    public function test_a_confirmed_booking_is_valid_evidence(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Interesado'));
        $this->say($conversation, 'contact', 'Dale, agendame');
        Task::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'name' => 'Reunión con Juana',
            'status' => TaskStatus::NEW,
            'type' => TaskType::MEETING,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
            'ai_booking_status' => AiBookingStatus::CONFIRMED,
        ]);
        $this->provider->willReturn($this->decision($this->stage('1era Reunión'), '', 'fact', 'high', 'move', 'F1'));

        app(LeadQualificationService::class)->run($contact);

        $this->assertStringContainsString('[F1] Turno confirmado', $this->provider->calls[0]['text']);
        $this->assertSame($this->stage('1era Reunión')->id, $opportunity->fresh()->pipeline_stage_id);
    }

    public function test_unpaid_carts_reach_the_model_as_facts_and_can_back_a_move(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', '¡Hola! Quiero más información');
        // El mensaje del carrito (order) no llega como texto: el hecho es lo único que lo muestra.
        $this->checkout($conversation, WhatsAppCheckout::EXPIRED, '3998');
        $this->checkout($conversation, WhatsAppCheckout::EXPIRED, null);
        $this->checkout($conversation, WhatsAppCheckout::CART, null);
        $this->provider->willReturn($this->decision($this->stage('Interesado'), '', 'fact', 'high', 'move', 'F1'));

        app(LeadQualificationService::class)->run($contact);

        $sent = $this->provider->calls[0]['text'];
        $this->assertStringContainsString('Completó el formulario pero no pagó: Conjunto Bebé Boca (2) ×1 · pedido #3998 vencido', $sent);
        $this->assertStringContainsString('Armó carrito y no completó la compra: Conjunto Bebé Boca (2) ×1', $sent);
        $this->assertStringContainsString('Armó carrito: Conjunto Bebé Boca (2) ×1 · todavía no completó el formulario de compra', $sent);
        $this->assertSame($this->stage('Interesado')->id, $opportunity->fresh()->pipeline_stage_id);
    }

    public function test_a_cart_replaced_by_a_newer_one_is_not_described_as_abandoned(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero el conjunto de Boca');

        // Cancelado por la tienda, sin reemplazo: sigue contando.
        $this->checkout($conversation, WhatsAppCheckout::CANCELLED, '4100', 'Talle 1');
        $this->travel(1)->hour();
        $old = $this->checkout($conversation, WhatsAppCheckout::CART, null, 'Talle 2');
        $this->travel(10)->minutes();
        // Como WhatsAppCheckoutService::closePrevious(): el nuevo se crea y recién después se cierra el viejo.
        $this->checkout($conversation, WhatsAppCheckout::CART, null, 'Talle 3');
        $old->update(['status' => WhatsAppCheckout::CANCELLED, 'closed_at' => now()]);

        app(LeadQualificationService::class)->run($contact);

        $sent = $this->provider->calls[0]['text'];
        $this->assertStringContainsString('Armó carrito: Conjunto Bebé Boca (3) ×1 · todavía no completó el formulario de compra', $sent);
        $this->assertStringContainsString('Completó el formulario pero no pagó: Conjunto Bebé Boca (1) ×1 · pedido #4100 cancelado', $sent);
        $this->assertStringNotContainsString('(2)', $sent);
    }

    public function test_paid_orders_are_never_pushed_out_by_newer_carts_or_age(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Interesado'));
        $this->say($conversation, 'contact', 'Quiero otro conjunto');

        // Al pagarse, el pedido queda vinculado a la oportunidad (WhatsAppCheckoutLifecycle).
        $paid = $this->checkout($conversation, WhatsAppCheckout::PAID, '3001', 'Talle 1');
        $paid->forceFill(['paid_at' => now()->subDays(45), 'created_at' => now()->subDays(45), 'opportunity_id' => $opportunity->id])->saveQuietly();
        // Más carritos que lugares: antes desplazaban al pagado.
        foreach (range(1, 6) as $i) {
            $this->checkout($conversation, WhatsAppCheckout::EXPIRED, null, 'Talle '.($i + 1));
        }

        app(LeadQualificationService::class)->run($contact);

        $sent = $this->provider->calls[0]['text'];
        $this->assertStringContainsString('Pedido #3001 pagado el '.now()->subDays(45)->format('d/m/Y'), $sent);
        $this->assertSame(5, substr_count($sent, 'Armó carrito y no completó la compra'));
    }

    public function test_orders_of_an_earlier_sale_are_not_evidence_for_a_new_opportunity(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $won = $this->openOpportunity($contact, $conversation, $this->stage('Cliente Convertido'));
        $paid = $this->checkout($conversation, WhatsAppCheckout::PAID, '4012', 'Talle 1');
        $paid->forceFill(['paid_at' => now(), 'opportunity_id' => $won->id])->saveQuietly();
        $this->checkout($conversation, WhatsAppCheckout::EXPIRED, null, 'Talle 3');

        // Días después vuelve a escribir por el envío y el sistema le abre otra oportunidad.
        $this->travel(3)->days();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', '¿Cuándo llega mi body?');

        app(LeadQualificationService::class)->run($contact);

        // Ni el pago ni el carrito de la compra anterior le sirven de prueba a la nueva.
        $sent = $this->provider->calls[0]['text'];
        $this->assertStringNotContainsString('#4012', $sent);
        $this->assertStringNotContainsString('(3)', $sent);
    }

    public function test_a_booking_or_cart_from_just_before_the_opportunity_still_counts(): void
    {
        [$contact, $conversation] = $this->makeLead();
        // Un turno por Flow se confirma antes del mensaje que abre la oportunidad.
        Task::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'contact_id' => $contact->id, 'name' => 'Reunión con Juana',
            'status' => TaskStatus::NEW, 'type' => TaskType::MEETING, 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'ai_booking_status' => AiBookingStatus::CONFIRMED,
        ]);
        $this->travel(1)->minutes();
        $this->openOpportunity($contact, $conversation, $this->stage('Interesado'));
        $this->say($conversation, 'contact', 'Listo, ya agendé');

        app(LeadQualificationService::class)->run($contact);

        $this->assertStringContainsString('Turno confirmado', $this->provider->calls[0]['text']);
    }

    public function test_a_cart_after_a_sale_counts_for_the_repurchase_created_by_hand(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Cliente Convertido'));
        // Dentro del plazo de postventa no se abre nada solo: arma el carrito y el vendedor crea la recompra después.
        $this->travel(2)->days();
        $this->checkout($conversation, WhatsAppCheckout::CART, null, 'Talle 4');
        $this->travel(1)->hours();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero otro más');

        app(LeadQualificationService::class)->run($contact);

        $this->assertStringContainsString('Armó carrito: Conjunto Bebé Boca (4) ×1', $this->provider->calls[0]['text']);
    }

    public function test_invoices_and_bookings_of_an_earlier_sale_are_not_evidence_but_later_ones_are(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->paidInvoice($contact, 'Plan anual 2025');
        Task::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'contact_id' => $contact->id, 'name' => 'Reunión de la venta anterior',
            'status' => TaskStatus::NEW, 'type' => TaskType::MEETING, 'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(), 'ai_booking_status' => AiBookingStatus::CONFIRMED,
        ]);
        $this->travel(1)->minutes();
        $this->openOpportunity($contact, $conversation, $this->stage('Cliente Convertido'));

        $this->travel(5)->days();
        $this->paidInvoice($contact, 'Plan anual 2026');
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero sumar otro plan');

        app(LeadQualificationService::class)->run($contact);

        $sent = $this->provider->calls[0]['text'];
        $this->assertStringContainsString('Plan anual 2026', $sent);
        $this->assertStringNotContainsString('Plan anual 2025', $sent);
        $this->assertStringNotContainsString('venta anterior', $sent);
    }

    private function paidInvoice(Contact $contact, string $concept): void
    {
        $invoice = Invoice::create([
            'tenant_id' => $this->tenant->id, 'contact_id' => $contact->id, 'number' => 'INV-'.$concept,
            'concept' => $concept, 'amount_cents' => 100000, 'currency' => 'ARS', 'status' => 'issued', 'due_on' => now()->toDateString(),
        ]);
        InvoicePayment::create(['tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id, 'amount_cents' => 100000, 'paid_on' => now()->toDateString()]);
    }

    public function test_reactivates_a_lost_lead_with_high_confidence_and_notifies(): void
    {
        $postventa = Pipeline::create(['tenant_id' => $this->tenant->id, 'name' => 'Postventa', 'is_default' => false, 'ai_qualifier_mode' => Pipeline::QUALIFIER_AUTO]);
        $lost = PipelineStage::create(['tenant_id' => $this->tenant->id, 'pipeline_id' => $postventa->id, 'name' => 'Perdido', 'sort_order' => 2, 'outcome' => PipelineStage::OUTCOME_LOST, 'ai_criteria' => 'No le interesa.']);
        $open = PipelineStage::create(['tenant_id' => $this->tenant->id, 'pipeline_id' => $postventa->id, 'name' => 'Seguimiento', 'sort_order' => 1, 'ai_criteria' => 'Quiere seguir comprando.']);
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $lost);
        $this->assertSame('lost', $opportunity->fresh()->status);
        $this->say($conversation, 'contact', 'Ahora sí, quiero volver a comprarles');
        $this->provider->willReturn($this->decision($open, 'quiero volver a comprarles', 'contact', 'high'));

        app(LeadQualificationService::class)->run($contact);

        $opportunity->refresh();
        $this->assertSame($open->id, $opportunity->pipeline_stage_id);
        $this->assertSame('open', $opportunity->status);
        $type = UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->sole()->type;
        $this->assertSame(NotificationType::LEAD_STAGE_CHANGED->value, $type instanceof NotificationType ? $type->value : $type);
    }

    public function test_low_confidence_and_invalid_output_are_recorded_without_touching_the_lead(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'hola');
        $this->provider
            ->willReturn($this->decision($this->stage('Interesado'), 'hola', 'contact', 'low'))
            ->willReturn(['decision' => 'move', 'stage_id' => 999999, 'reason' => 'x', 'evidence' => '', 'evidence_source' => 'none', 'fact_id' => '', 'confidence' => 'high'])
            ->willReturn(AiExtractionResult::failure('rate_limit', 'Too many requests'));

        app(LeadQualificationService::class)->run($contact);
        app(LeadQualificationService::class)->run($contact);
        app(LeadQualificationService::class)->run($contact);

        $this->assertSame($this->stage('Lead/Prospecto')->id, $opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(
            [[LeadQualification::OUTCOME_LOW_CONFIDENCE, null], [LeadQualification::OUTCOME_FAILED, 'invalid_output'], [LeadQualification::OUTCOME_FAILED, 'rate_limit']],
            LeadQualification::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($q) => [$q->outcome, $q->error_code])->all(),
        );
        $this->assertSame(0, LeadQualification::withoutGlobalScopes()->pending()->count());
    }

    public function test_pipelines_without_the_qualifier_are_ignored(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => null]);
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
        $this->say($conversation, 'contact', 'Quiero el precio');

        $this->assertSame([], app(LeadQualificationService::class)->run($contact));
        $this->assertSame([], $this->provider->calls);
    }

    private function checkout(Conversation $conversation, string $status, ?string $order, string $size = 'Talle 2'): WhatsAppCheckout
    {
        $product = Product::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'name' => 'Conjunto Bebé Boca'],
            ['price' => 24300],
        );
        $variant = ProductVariant::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'product_id' => $product->id, 'external_id' => $size],
            ['attribute_values' => ['Talle' => str_replace('Talle ', '', $size)], 'price' => 24300],
        );

        return WhatsAppCheckout::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'status' => $status,
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1]],
            'external_order_number' => $order,
            'closed_at' => in_array($status, [WhatsAppCheckout::CART, WhatsAppCheckout::AWAITING_PAYMENT], true) ? null : now(),
        ]);
    }
}
