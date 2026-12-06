<?php

namespace App\Services\Ai\LeadQualification;

use App\Enums\AiBookingStatus;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\Task;
use App\Models\WhatsAppCheckout;

/**
 * Hechos que registró el sistema y no dependen de cómo se lea la charla:
 * turnos confirmados, pedidos pagados y facturas cobradas. Son la mejor
 * evidencia que puede citar el calificador.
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

    /** @return array<string, string> */
    private function checkouts(Contact $contact, Opportunity $opportunity): array
    {
        return WhatsAppCheckout::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where(fn ($query) => $query->where('contact_id', $contact->id)->orWhere('opportunity_id', $opportunity->id))
            ->where('status', WhatsAppCheckout::PAID)
            ->latest('paid_at')
            ->limit(self::LIMIT_PER_KIND)
            ->get(['id', 'external_order_number', 'total', 'paid_at', 'updated_at'])
            ->mapWithKeys(function (WhatsAppCheckout $checkout) {
                $paidAt = $checkout->paid_at ?? $checkout->updated_at;
                $order = $checkout->external_order_number ? ' #'.$checkout->external_order_number : '';

                return [$paidAt->format('Y-m-d H:i').'-checkout-'.$checkout->id => sprintf('Pedido%s pagado el %s por %s', $order, $paidAt->format('d/m/Y'), $checkout->total)];
            })
            ->all();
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
