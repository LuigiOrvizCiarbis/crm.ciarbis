<?php

namespace App\Http\Requests\Api;

use App\Services\Dashboard\SellerReport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class DashboardSellersRequest extends DashboardMetricsRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'agrupar' => ['nullable', 'string', Rule::in(SellerReport::GRANULARITIES)],
        ];
    }

    public function granularity(): string
    {
        return (string) ($this->validated('agrupar') ?? SellerReport::GRANULARITY_DAY);
    }
}
