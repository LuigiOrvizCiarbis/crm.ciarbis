<?php

namespace App\Http\Requests;

use App\Enums\AiInterventionReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AiInterventionReasonRequest extends FormRequest
{
    // La autorización sobre el mensaje la hace el controller con MessagePolicy.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', Rule::enum(AiInterventionReason::class)],
            'comment' => ['nullable', 'string', 'max:500'],
        ];
    }
}
