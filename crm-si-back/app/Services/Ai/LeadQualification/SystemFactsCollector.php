<?php

namespace App\Services\Ai\LeadQualification;

use App\Enums\AiBookingStatus;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\Task;
use App\Models\WhatsAppCheckout;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * Hechos que registró el sistema y no dependen de cómo se lea la charla:
 * turnos confirmados, carritos y pedidos de WhatsApp (pagados o no) y
 * facturas cobradas. Son la mejor evidencia que puede citar el calificador.
 */
class SystemFactsCollector
{
    private const LIMIT_PER_KIND = 5;

    /** @return array<string, string> Hechos por id ("F1" => "..."), del más viejo al más nuevo. */
    public function collect(Contact $contact, Opportunity $opportunity): array
    {
        $facts = [...$this->bookings($contact, $opportunity), ...$this->checkouts($contact, $opportunity), ...$this->invoices($contact)];
        ksort($facts);

        $byId = [];
        foreach (array_values($facts) as $index => $fact) {
            $byId['F'.($index + 1)] = $fact;
        }

        return $byId;
    }

    /** @return array<string, string> Ordenables por fecha (la clave empieza con la fecha). */
    private function bookings(Contact $contact, Opportunity $opportunity): array
    {
        return Task::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where(fn ($query) => $query->where('contact_id', $contact->id)->orWhere('opportunity_id', $opportunity->id))
            ->where('ai_booking_status', AiBookingStatus::CONFIRMED)
            ->whereNotNull('starts_at')
            ->latest('starts_at')
            ->limit(self::LIMIT_PER_KIND)
            ->get(['id', 'name', 'starts_at'])
            ->mapWithKeys(fn (Task $task) => [
                $task->starts_at->format('Y-m-d H:i').'-task-'.$task->id => sprintf('Turno confirmado para el %s: %s', $task->starts_at->format('d/m/Y H:i'), $task->name),
            ])
            ->all();
    }

    /**
     * Pedidos de WhatsApp del contacto. Los pagados van siempre, sin límite de
     * fecha, como los turnos y las facturas: son la prueba más fuerte y unos
     * carritos nuevos no los pueden desplazar. Los no pagados, solo los de la
     * ventana: armar el carrito o completar el formulario es la señal de compra
     * más fuerte, y esos mensajes (order, flow_response) no llegan como texto.
     *
     * @return array<string, string>
     */
    private function checkouts(Contact $contact, Opportunity $opportunity): array
    {
        $paid = $this->checkoutsOf($contact, $opportunity)
            ->where('status', WhatsAppCheckout::PAID)
            ->latest('paid_at');

        // Los reemplazados por uno nuevo no se cuentan: el nuevo es el que vale.
        $unpaid = $this->checkoutsOf($contact, $opportunity)
            ->where('status', '!=', WhatsAppCheckout::PAID)
            ->where('created_at', '>=', now()->subDays((int) config('services.ai.qualifier.max_days', 30)))
            ->whereNot(fn ($query) => $this->replaced($query))
            ->latest('updated_at');

        return $paid->limit(self::LIMIT_PER_KIND)->get()
            ->concat($unpaid->limit(self::LIMIT_PER_KIND)->get())
            ->mapWithKeys(function (WhatsAppCheckout $checkout) {
                $at = $checkout->paid_at ?? $checkout->closed_at ?? $checkout->updated_at;

                return [$at->format('Y-m-d H:i').'-checkout-'.$checkout->id => $this->describeCheckout($checkout, $at)];
            })
            ->all();
    }

    /** @return EloquentBuilder<WhatsAppCheckout> */
    private function checkoutsOf(Contact $contact, Opportunity $opportunity): EloquentBuilder
    {
        return WhatsAppCheckout::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where(fn ($query) => $query->where('contact_id', $contact->id)->orWhere('opportunity_id', $opportunity->id));
    }

    /**
     * Cancelado porque el cliente mandó otro carrito (WhatsAppCheckoutService::
     * closePrevious): el nuevo se crea antes de cerrar el viejo, así que hay
     * uno más nuevo de la misma charla creado hasta el cierre. Un cancelado
     * por la tienda o por falta de pago no tiene ese reemplazo.
     */
    private function replaced(Builder $query): Builder
    {
        return $query->where('whatsapp_checkouts.status', WhatsAppCheckout::CANCELLED)
            ->whereExists(fn ($newer) => $newer->selectRaw('1')
                ->from('whatsapp_checkouts as newer')
                ->whereColumn('newer.conversation_id', 'whatsapp_checkouts.conversation_id')
                ->whereColumn('newer.id', '>', 'whatsapp_checkouts.id')
                ->whereColumn('newer.created_at', '<=', 'whatsapp_checkouts.closed_at'));
    }

    private function describeCheckout(WhatsAppCheckout $checkout, CarbonInterface $at): string
    {
        $order = $checkout->external_order_number ? 'pedido #'.$checkout->external_order_number : 'pedido';
        $items = $this->checkoutItems($checkout);

        return match ($checkout->status) {
            WhatsAppCheckout::PAID => sprintf('Pedido%s pagado el %s por %s', $checkout->external_order_number ? ' #'.$checkout->external_order_number : '', $at->format('d/m/Y'), $checkout->total),
            WhatsAppCheckout::CART => "Armó carrito: {$items} · todavía no completó el formulario de compra",
            WhatsAppCheckout::PLACING, WhatsAppCheckout::AWAITING_PAYMENT => "Completó el formulario de compra: {$items} · {$order} esperando el pago",
            // Con número de pedido llegó a completar el formulario; sin número, nunca lo completó.
            default => $checkout->external_order_number
                ? sprintf('Completó el formulario pero no pagó: %s · %s %s el %s', $items, $order, $this->closedLabel($checkout), $at->format('d/m'))
                : sprintf('Armó carrito y no completó la compra: %s · %s el %s', $items, $this->closedLabel($checkout), $at->format('d/m')),
        };
    }

    private function closedLabel(WhatsAppCheckout $checkout): string
    {
        return $checkout->status === WhatsAppCheckout::CANCELLED ? 'cancelado' : 'vencido';
    }

    private function checkoutItems(WhatsAppCheckout $checkout): string
    {
        $items = array_map(
            fn (array $item) => $item['name'].($item['variant_label'] !== null ? " ({$item['variant_label']})" : '')." ×{$item['quantity']}",
            $checkout->itemSummaries(),
        );

        return $items === [] ? 'sin productos' : implode(', ', $items);
    }

    /** @return array<string, string> */
    private function invoices(Contact $contact): array
    {
        return Invoice::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where('contact_id', $contact->id)
            ->where('status', '!=', 'void')
            ->whereHas('payments', fn ($query) => $query->whereNull('reversed_at'))
            ->latest('id')
            ->limit(self::LIMIT_PER_KIND)
            ->get()
            ->mapWithKeys(function (Invoice $invoice) {
                $paid = $invoice->paidCents();
                $state = $invoice->paymentState($paid) === 'paid' ? 'pagada completa' : 'pagada en parte';

                return [$invoice->updated_at->format('Y-m-d H:i').'-invoice-'.$invoice->id => sprintf(
                    'Factura "%s" %s: %s de %s %s',
                    $invoice->concept,
                    $state,
                    number_format($paid / 100, 2, ',', '.'),
                    number_format($invoice->amount_cents / 100, 2, ',', '.'),
                    $invoice->currency,
                )];
            })
            ->all();
    }
}
