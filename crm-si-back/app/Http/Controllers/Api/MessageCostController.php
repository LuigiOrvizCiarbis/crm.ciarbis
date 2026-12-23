<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MessageRate;
use App\Services\Dashboard\MessageCostReport;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Métricas › Mensajes y costos, y su tabla de tarifas (Ajustes › Tarifas de mensajes).
 */
class MessageCostController extends Controller
{
    public function index(Request $request, MessageCostReport $report): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('analytics.view'), 403);

        $validated = $request->validate([
            'periodo' => ['nullable', 'string', Rule::in(ReportPeriod::PERIODS)],
            'mes' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'desde' => ['nullable', 'required_if:periodo,personalizado', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'required_if:periodo,personalizado', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);

        $periodo = ReportPeriod::normalize($validated['periodo'] ?? null) ?? ReportPeriod::MONTH;
        [$from, $to] = ReportPeriod::resolve($periodo, $user->tenant, $validated['mes'] ?? null, $validated['desde'] ?? null, $validated['hasta'] ?? null);

        return response()->json([
            ...$report->build($user, $from, $to),
            // Vendedor: sólo lo suyo; el front lo aclara.
            'scope' => $user->can('analytics.view_team') ? 'team' : 'own',
            'range' => [
                'start' => $from?->toIso8601String(),
                'end' => $to->toIso8601String(),
                'periodo' => $periodo,
            ],
        ]);
    }

    public function rates(Request $request, MessageCostReport $report): JsonResponse
    {
        abort_unless($request->user()->can('analytics.view'), 403);

        return response()->json(['data' => $this->ratesPayload($request->user()->tenant_id, $report)]);
    }

    /** Reemplaza la tabla entera del workspace. Owner o quien ve las métricas del equipo. */
    public function updateRates(Request $request, MessageCostReport $report): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isTenantOwner() || $user->can('analytics.view_team'), 403);

        $validated = $request->validate([
            'rates' => ['required', 'array', 'max:250'],
            'rates.*.country' => ['required', 'string', 'distinct', 'regex:/^([A-Z]{2}|\*)$/'],
            'rates.*.marketing' => ['required', 'numeric', 'min:0', 'max:10'],
            'rates.*.utility' => ['required', 'numeric', 'min:0', 'max:10'],
            'rates.*.authentication' => ['required', 'numeric', 'min:0', 'max:10'],
        ]);

        $countries = array_column($validated['rates'], 'country');
        if (! in_array(MessageRate::OTHER_COUNTRIES, $countries, true)) {
            return response()->json([
                'message' => 'Falta la fila «Resto de los países».',
                'errors' => ['rates' => ['Falta la fila «Resto de los países».']],
            ], 422);
        }

        $tenantId = $user->tenant_id;
        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($validated['rates'] as $rate) {
            foreach (config('message_rates.categories') as $category) {
                $rows[] = [
                    'tenant_id' => $tenantId,
                    'country' => $rate['country'],
                    'category' => $category,
                    'price_usd' => round((float) $rate[$category], 4),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::transaction(function () use ($tenantId, $rows): void {
            MessageRate::withoutGlobalScopes()->where('tenant_id', $tenantId)->delete();
            MessageRate::withoutGlobalScopes()->insert($rows);
        });

        return response()->json(['data' => $this->ratesPayload($tenantId, $report)]);
    }

    /** @return array{rates: list<array<string, mixed>>, customized: bool} */
    private function ratesPayload(int $tenantId, MessageCostReport $report): array
    {
        $rates = [];
        foreach ($report->rates($tenantId) as $country => $byCategory) {
            $rates[] = [
                'country' => (string) $country,
                'marketing' => (float) ($byCategory['marketing'] ?? 0),
                'utility' => (float) ($byCategory['utility'] ?? 0),
                'authentication' => (float) ($byCategory['authentication'] ?? 0),
            ];
        }
        // "Resto de los países" siempre al final.
        usort($rates, fn ($a, $b) => [$a['country'] === MessageRate::OTHER_COUNTRIES, $a['country']] <=> [$b['country'] === MessageRate::OTHER_COUNTRIES, $b['country']]);

        return [
            'rates' => $rates,
            'customized' => MessageRate::withoutGlobalScopes()->where('tenant_id', $tenantId)->exists(),
        ];
    }
}
