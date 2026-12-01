<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Services\Concerns\ResolvesWhatsAppCredentials;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Bloqueo de un contacto desde el CRM: sus mensajes entrantes se descartan y
 * no se le puede escribir por ningún canal. En WhatsApp además se bloquea en
 * Meta, que sólo lo permite si el contacto escribió en las últimas 24 h; si no
 * se puede, el bloqueo del CRM rige igual y se avisa.
 *
 * `whatsapp_blocks` guarda cada bloqueo aplicado en Meta como
 * {phone_number_id, user}: el desbloqueo sale de ahí, no de las conversaciones
 * ni del teléfono actual, que pueden haber cambiado o desaparecido. Es una
 * lista y no un mapa por número del negocio: si el teléfono cambió entre un
 * desbloqueo fallido y un nuevo bloqueo, quedan los dos números pendientes.
 *
 * Si Meta rechaza un desbloqueo, el contacto sigue bloqueado en el CRM: refleja
 * que todavía no puede escribir y deja reintentar con el mismo botón. Si el
 * número del negocio ya no está conectado no hay cómo reintentar: el CRM lo
 * desbloquea igual, avisa y guarda el pendiente por si el número vuelve.
 */
class ContactBlockService
{
    use ResolvesWhatsAppCredentials;

    private const WINDOW_CLOSED_WARNING = 'En WhatsApp no se pudo bloquear porque no te escribió en las últimas 24 h. Igual queda bloqueado en el CRM.';

    public function __construct(
        private readonly MessagingWindowService $window,
        private readonly WhatsAppMessageService $whatsApp,
    ) {}

    /** @return list<string> avisos para mostrar */
    public function block(Contact $contact): array
    {
        $warnings = [];
        $blocks = (array) ($contact->whatsapp_blocks ?? []);

        foreach ($this->whatsAppConversations($contact) as $conversation) {
            if (! $this->window->isOpen($conversation)) {
                $warnings[] = self::WINDOW_CLOSED_WARNING;

                continue;
            }

            $user = $this->whatsApp->normalizePhoneForWhatsApp($contact->phone);
            $phoneId = $this->callMeta($conversation->channel, $user, 'post', 'added_users', $warnings, 'En WhatsApp no se pudo bloquear');
            $entry = ['phone_number_id' => $phoneId, 'user' => $user];
            if ($phoneId !== null && ! in_array($entry, $blocks, true)) {
                $blocks[] = $entry;
            }
        }

        $contact->forceFill([
            'blocked_at' => $contact->blocked_at ?? now(),
            'whatsapp_blocks' => $blocks ?: null,
        ])->save();

        return array_values(array_unique($warnings));
    }

    /** @return list<string> avisos para mostrar */
    public function unblock(Contact $contact): array
    {
        $warnings = [];
        $pending = [];
        $retryable = false;

        foreach ((array) ($contact->whatsapp_blocks ?? []) as $entry) {
            $channel = $this->whatsAppChannel($contact->tenant_id, $entry['phone_number_id']);
            if ($channel === null || ! $channel->isActive()) {
                $warnings[] = 'En WhatsApp no se pudo desbloquear: el número del negocio donde se bloqueó ya no está conectado al CRM. Puede seguir bloqueado ahí.';
                $pending[] = $entry;

                continue;
            }

            if ($this->callMeta($channel, $entry['user'], 'delete', 'removed_users', $warnings, 'En WhatsApp no se pudo desbloquear') === null) {
                $pending[] = $entry;
                $retryable = true;
            }
        }

        if ($retryable) {
            $warnings[] = 'El contacto sigue bloqueado. Probá desbloquearlo de nuevo en unos minutos.';
        }

        $contact->forceFill([
            'blocked_at' => $retryable ? $contact->blocked_at : null,
            'whatsapp_blocks' => $pending ?: null,
        ])->save();

        return array_values(array_unique($warnings));
    }

    /**
     * Conversaciones 1:1 de WhatsApp del contacto, una por número del negocio.
     *
     * @return Collection<int, Conversation>
     */
    private function whatsAppConversations(Contact $contact): Collection
    {
        if (! $contact->phone) {
            return collect();
        }

        return Conversation::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where('contact_id', $contact->id)
            ->where('kind', 'direct')
            ->whereHas('channel', fn ($query) => $query->withoutGlobalScopes()->where('type', ChannelType::WHATSAPP))
            ->with(['channel' => fn ($query) => $query->withoutGlobalScopes()->with('whatsappConfig')])
            ->get()
            ->unique('channel_id');
    }

    private function whatsAppChannel(int $tenantId, string $phoneId): ?Channel
    {
        return Channel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', ChannelType::WHATSAPP)
            ->whereHas('whatsappConfig', fn ($query) => $query->withoutGlobalScopes()->where('phone_number_id', $phoneId))
            ->with('whatsappConfig')
            ->first();
    }

    /**
     * Bloquea o desbloquea $user en Meta. Devuelve el phone_number_id si Meta
     * lo aplicó; si no, agrega el motivo a $warnings.
     *
     * @param  list<string>  $warnings
     */
    private function callMeta(Channel $channel, string $user, string $method, string $resultKey, array &$warnings, string $failurePrefix): ?string
    {
        try {
            ['business_phone_id' => $phoneId, 'business_token' => $token] = $this->resolveWhatsAppCredentials($channel);

            /** @var Response $response */
            $response = Http::withToken($token)->timeout(10)->{$method}(
                'https://graph.facebook.com/'.config('services.facebook.graph_version', 'v26.0')."/{$phoneId}/block_users",
                ['messaging_product' => 'whatsapp', 'block_users' => [['user' => $user]]],
            );
        } catch (InvalidArgumentException $e) {
            $warnings[] = "{$failurePrefix}: {$e->getMessage()}";

            return null;
        } catch (Throwable $e) {
            Log::warning('ContactBlockService: no se pudo llamar a Meta', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
            $warnings[] = "{$failurePrefix}: no hubo respuesta de WhatsApp.";

            return null;
        }

        if (! empty($response->json("block_users.{$resultKey}"))) {
            return (string) $phoneId;
        }

        $reason = $response->json('block_users.failed_users.0.errors.0.error_data.details')
            ?? $response->json('error.message')
            ?? 'error desconocido';
        Log::warning('ContactBlockService: Meta rechazó el pedido', ['channel_id' => $channel->id, 'status' => $response->status(), 'body' => $response->json()]);
        $warnings[] = "{$failurePrefix}: {$reason}.";

        return null;
    }
}
