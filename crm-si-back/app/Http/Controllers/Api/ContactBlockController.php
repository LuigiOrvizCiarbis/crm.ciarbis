<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Services\ContactBlockService;
use Illuminate\Http\JsonResponse;

/** Bloquear y desbloquear un contacto; `warnings` cuenta lo que no se pudo hacer en WhatsApp. */
class ContactBlockController extends Controller
{
    public function store(Contact $contact, ContactBlockService $blocks): JsonResponse
    {
        $this->authorize('update', $contact);

        return $this->respond($contact, $blocks->block($contact));
    }

    public function destroy(Contact $contact, ContactBlockService $blocks): JsonResponse
    {
        $this->authorize('update', $contact);

        return $this->respond($contact, $blocks->unblock($contact));
    }

    /** @param  list<string>  $warnings */
    private function respond(Contact $contact, array $warnings): JsonResponse
    {
        return response()->json(['data' => new ContactResource($contact->load('tags')), 'warnings' => $warnings]);
    }
}
