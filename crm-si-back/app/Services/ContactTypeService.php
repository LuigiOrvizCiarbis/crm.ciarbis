<?php

namespace App\Services;

use App\Enums\ContactType;
use App\Models\Contact;
use App\Models\Opportunity;
use Illuminate\Support\Carbon;

/**
 * Único lugar que escribe el tipo de contacto. Los hechos (una oportunidad
 * ganada en un embudo que convierte en cliente) solo lo hacen avanzar; si el
 * hecho se pierde, vuelve a Lead únicamente lo que puso el sistema. Lo que fijó
 * una persona no lo pisa ningún proceso automático.
 */
class ContactTypeService
{
    /**
     * Cambio hecho por una persona (ficha o acción en lote).
     *
     * "Cliente desde": si no se manda y el contacto ya era cliente, se conserva;
     * si pasa a cliente sin fecha, queda vacía y no cuenta como cliente nuevo.
     *
     * $explicitChoice: la persona eligió el tipo (acción en lote), así que
     * queda manual aunque el valor no cambie. Sin él, reenviar el mismo valor
     * (guardar la ficha) no cuenta como decisión.
     */
    public function setManually(Contact $contact, ContactType $type, ?string $customerSince = null, bool $customerSinceGiven = false, bool $explicitChoice = false): void
    {
        $since = null;
        if ($type === ContactType::Customer) {
            $since = $customerSinceGiven
                ? $customerSince
                : ($contact->contact_type === ContactType::Customer ? $contact->customer_since?->toDateString() : null);
        }

        // Reenviar el mismo valor (p. ej. al guardar la ficha) no es una decisión
        // nueva: marcarlo manual impediría que un hecho perdido lo deshaga.
        $unchanged = $type === $contact->contact_type && $since === $contact->customer_since?->toDateString();
        if ($unchanged && (! $explicitChoice || $contact->contact_type_set_by === Contact::TYPE_SET_BY_MANUAL)) {
            return;
        }

        $contact->forceFill([
            'contact_type' => $type,
            'contact_type_set_by' => Contact::TYPE_SET_BY_MANUAL,
            'customer_since' => $since,
            'contact_type_before_customer' => null,
        ])->save();
    }

    /**
     * El workspace que representa el contacto tiene un plan pago. Solo asigna:
     * guarda quien llama. Volver a free no lo deshace, porque ya fue cliente.
     * Una fecha que llega después completa "Cliente desde" si estaba vacía.
     */
    public function applyPaidPlan(Contact $contact, ?string $customerSince): void
    {
        // Lo que eligió una persona le gana al plan, también si una venta lo pisó
        // y está guardado para devolvérselo si la venta se deshace.
        if ($contact->contact_type_set_by === Contact::TYPE_SET_BY_MANUAL || $contact->contact_type_before_customer !== null) {
            return;
        }

        $contact->forceFill([
            'contact_type' => ContactType::Customer,
            'contact_type_set_by' => Contact::TYPE_SET_BY_PLAN,
            'customer_since' => $contact->customer_since?->toDateString() ?? $customerSince,
        ]);
    }

    /**
     * Recalcula el tipo a partir de las oportunidades ganadas del contacto que
     * convirtieron en cliente (converts_customer se fija al ganarlas, así que
     * cambiar la opción del embudo no reescribe ventas pasadas). Corre sin
     * usuario (webhooks, jobs): no usa los scopes globales.
     */
    public function syncFromOpportunities(int $contactId): void
    {
        $contact = Contact::withoutGlobalScopes()->find($contactId);
        if ($contact === null) {
            return;
        }

        $wins = Opportunity::withoutGlobalScopes()
            ->where('contact_id', $contactId)
            ->where('status', 'won')
            ->where('converts_customer', true);

        if ($wins->exists()) {
            if ($contact->contact_type === ContactType::Customer
                && in_array($contact->contact_type_set_by, [Contact::TYPE_SET_BY_MANUAL, Contact::TYPE_SET_BY_PLAN], true)) {
                return;
            }

            $firstWonAt = $wins->min('closed_at');

            // El tipo que eligió una persona (p. ej. "Otro") se guarda para
            // devolvérselo si la venta se deshace.
            $before = $contact->contact_type !== ContactType::Customer && $contact->contact_type_set_by === Contact::TYPE_SET_BY_MANUAL
                ? $contact->contact_type
                : $contact->contact_type_before_customer;

            $contact->forceFill([
                'contact_type' => ContactType::Customer,
                'contact_type_set_by' => Contact::TYPE_SET_BY_SYSTEM,
                'customer_since' => ($firstWonAt !== null ? Carbon::parse($firstWonAt) : now())->toDateString(),
                'contact_type_before_customer' => $before,
            ])->save();

            return;
        }

        if ($contact->contact_type === ContactType::Customer && $contact->contact_type_set_by === Contact::TYPE_SET_BY_SYSTEM) {
            $before = $contact->contact_type_before_customer;

            $contact->forceFill([
                'contact_type' => $before ?? ContactType::Lead,
                'contact_type_set_by' => $before !== null ? Contact::TYPE_SET_BY_MANUAL : Contact::TYPE_SET_BY_SYSTEM,
                'customer_since' => null,
                'contact_type_before_customer' => null,
            ])->save();
        }
    }
}
