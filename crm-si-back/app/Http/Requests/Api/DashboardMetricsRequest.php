<?php

namespace App\Http\Requests\Api;

use App\Models\Pipeline;
use App\Support\DashboardScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DashboardMetricsRequest extends FormRequest
{
    private const ALL = ['todos', 'all'];

    private ?Pipeline $resolvedPipeline = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $pipeline = $this->input('pipeline');
        $sucursal = $this->input('sucursal');
        $tenantId = $this->user()->tenant_id;

        return [
            'periodo' => ['nullable', 'string', Rule::in(['hoy', 'esta-semana', 'esta-quincena', 'este-mes', 'este-trimestre', 'este-ano', 'personalizado'])],
            'desde' => ['nullable', 'required_if:periodo,personalizado', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'required_if:periodo,personalizado', 'date_format:Y-m-d', 'after_or_equal:desde', function (string $attribute, mixed $value, \Closure $fail) {
                $desde = $this->input('desde');

                try {
                    $tooLong = is_string($desde) && is_string($value)
                        && CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($value)) > 365;
                } catch (\Throwable) {
                    return; // Formato inválido: ya lo informa date_format.
                }

                if ($tooLong) {
                    $fail('El rango no puede superar 366 días.');
                }
            }],
            'etiqueta' => ['nullable', 'integer', Rule::exists('tags', 'id')->where('tenant_id', $tenantId)],
            'difusion' => ['nullable', 'integer', Rule::exists('broadcast_campaigns', 'id')->where('tenant_id', $tenantId)],
            // Sólo canales que ve: si no, el filtro revelaría métricas de otros.
            'canal' => ['nullable', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_numeric($value) && ! $this->user()->seesChannel((int) $value)) {
                    $fail('No tenés acceso a ese canal.');
                }
            }],
            'owner' => ['nullable'],
            'pipeline' => is_numeric($pipeline)
                ? ['integer', Rule::exists('pipelines', 'id')->where('tenant_id', $tenantId)]
                : ['nullable', 'string', Rule::in(['default', ...self::ALL])],
            'sucursal' => is_numeric($sucursal)
                ? ['integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)]
                : ['nullable', 'string', Rule::in(self::ALL)],
        ];
    }

    /**
     * Filtros listos para consultar. Sin `analytics.view_team` cada uno ve lo suyo,
     * pida el vendedor que pida. Quien está atado a una sucursal ya queda acotado
     * por el BranchScope: pedir otra devuelve vacío, no datos ajenos.
     */
    public function dashboardScope(): DashboardScope
    {
        $user = $this->user();
        $sucursal = $this->validated('sucursal');

        return new DashboardScope(
            canalId: $this->canalId(),
            ownerId: $user->can('analytics.view_team') ? $this->ownerId() : $user->id,
            pipelineId: $this->pipelineSelection(),
            branchId: is_numeric($sucursal) ? (int) $sucursal : null,
            tagId: $this->validated('etiqueta') !== null ? (int) $this->validated('etiqueta') : null,
            broadcastId: $this->validated('difusion') !== null ? (int) $this->validated('difusion') : null,
        );
    }

    public function periodo(): string
    {
        return (string) ($this->validated('periodo') ?? 'este-mes');
    }

    /**
     * Rango del período elegido; la única fuente de rangos del Panel.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function range(): array
    {
        $now = CarbonImmutable::now();

        return match ($this->periodo()) {
            'hoy' => [$now->startOfDay(), $now->endOfDay()],
            'esta-semana' => [$now->startOfWeek(), $now->endOfWeek()],
            'esta-quincena' => $now->day <= 15
                ? [$now->startOfMonth(), $now->setDay(15)->endOfDay()]
                : [$now->setDay(16)->startOfDay(), $now->endOfMonth()],
            'este-trimestre' => [$now->firstOfQuarter()->startOfDay(), $now->lastOfQuarter()->endOfDay()],
            'este-ano' => [$now->startOfYear(), $now->endOfYear()],
            'personalizado' => [
                CarbonImmutable::parse($this->validated('desde'))->startOfDay(),
                CarbonImmutable::parse($this->validated('hasta'))->endOfDay(),
            ],
            default => [$now->startOfMonth(), $now->endOfMonth()],
        };
    }

    public function canalId(): ?int
    {
        $canal = $this->validated('canal');

        if ($canal === null || $canal === '' || $canal === 'todos' || $canal === 'all') {
            return null;
        }

        return is_numeric($canal) ? (int) $canal : null;
    }

    public function ownerId(): ?int
    {
        $owner = $this->validated('owner');

        if ($owner === null || $owner === '' || $owner === 'todos' || $owner === 'all' || $owner === 'dueno') {
            return null;
        }

        return is_numeric($owner) ? (int) $owner : null;
    }

    /**
     * Pipeline elegido, ya resuelto (`default` → predeterminado del tenant).
     * Null significa todos los pipelines.
     */
    public function selectedPipeline(): ?Pipeline
    {
        $pipeline = $this->validated('pipeline');

        if (in_array($pipeline, self::ALL, true)) {
            return null;
        }

        $tenantId = $this->user()->tenant_id;

        return $this->resolvedPipeline ??= is_numeric($pipeline)
            ? Pipeline::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail((int) $pipeline)
            : Pipeline::defaultFor($tenantId);
    }

    public function pipelineSelection(): ?int
    {
        return $this->selectedPipeline()?->id;
    }
}
