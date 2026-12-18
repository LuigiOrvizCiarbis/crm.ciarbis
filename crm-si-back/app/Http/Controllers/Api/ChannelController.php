<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Services\Channels\ChannelDisconnector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Channel::class);

        $user = $request->user();

        $channels = Channel::query()
            ->with([
                'whatsappConfig', 'instagramConfig', 'facebookConfig', 'mailConfig', 'user',
                // Sin TenantScope: el responsable puede estar trabajando en otro workspace.
                'responsible' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name'),
            ])
            ->withCount(['conversations as conversations_count' => fn (Builder $query) => $query->visibleTo($user)])
            ->visibleTo($user)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $channels, 'meta' => ['ai_status' => $this->aiStatus($user->tenant_id)]]);
    }

    /**
     * Estado de la IA del tenant para los switches de IA de los canales:
     * `unconfigured` (sin config o sin API key propia, se ocultan), `paused`
     * (apagada en Configuración, se deshabilitan) o `active`. Viaja con los
     * canales porque /api/ai-config exige permisos de IA que un empleado no tiene.
     */
    private function aiStatus(int $tenantId): string
    {
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();
        if (! $config?->getDecryptedApiKey()) {
            return 'unconfigured';
        }

        return $config->enabled ? 'active' : 'paused';
    }

    public function update(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('update', $channel);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'handoff_whatsapp_alert_enabled' => ['sometimes', 'boolean'],
            'ai_enabled' => ['sometimes', 'boolean'],
        ]);

        $channel->update($validated);

        return response()->json(['data' => $channel->refresh()]);
    }

    public function assignBranch(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('update', $channel);

        $tenantId = $request->user()->tenant_id;

        if (! $request->user()->can('branches.manage')) {
            abort(403, 'No tienes permiso para asignar sucursales.');
        }

        $validated = $request->validate([
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
        ]);

        $channel->update(['branch_id' => $validated['branch_id'] ?? null]);

        return response()->json(['data' => $channel->refresh()]);
    }

    /**
     * Desconexión "blanda": revoca la suscripción de webhooks en Meta
     * (best-effort) y purga las credenciales, pero conserva conversaciones,
     * mensajes y difusiones. El canal se puede reconectar por el wizard.
     */
    public function disconnect(Request $request, ChannelDisconnector $disconnector, $id)
    {
        $channel = Channel::query()
            ->with(['whatsappConfig', 'instagramConfig', 'facebookConfig', 'mailConfig'])
            ->findOrFail($id);

        $this->authorize('disconnect', $channel);

        if ($channel->isDisconnected()) {
            return response()->json([
                'message' => 'El canal ya estaba desconectado.',
                'data' => $channel,
                'warnings' => [],
            ]);
        }

        $result = $disconnector->disconnect($channel, $request->user());

        return response()->json([
            'message' => 'Canal desconectado.',
            'data' => $channel->refresh(),
            'warnings' => $result->warnings,
        ]);
    }
}
