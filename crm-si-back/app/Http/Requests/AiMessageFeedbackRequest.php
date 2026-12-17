<?php

namespace App\Http\Requests;

use App\Enums\AiInterventionReason;
use App\Models\AiMessageFeedback;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AiMessageFeedbackRequest extends FormRequest
{
    // La autorización sobre el mensaje la hace el controller con MessagePolicy.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', Rule::in([AiMessageFeedback::UP, AiMessageFeedback::DOWN])],
            // Qué salió mal: sólo acompaña a un 👎, y el comentario sólo a un motivo.
            'reason' => ['nullable', 'prohibited_unless:rating,'.AiMessageFeedback::DOWN, Rule::enum(AiInterventionReason::class)],
            'comment' => ['nullable', 'string', 'max:500', Rule::prohibitedIf(fn () => blank($this->input('reason')))],
        ];
    }
}
