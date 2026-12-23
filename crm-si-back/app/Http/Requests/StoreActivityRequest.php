<?php

namespace App\Http\Requests;

use App\Models\Activity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return $this->canViewRelation($user, Contact::class, 'contact_id')
            && $this->canViewRelation($user, Conversation::class, 'conversation_id')
            && $this->canViewRelation($user, Opportunity::class, 'opportunity_id');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;
        $type = (string) $this->input('type');

        return [
            'type' => ['required', 'string', Rule::in(Activity::TYPES)],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1440'],
            'outcome' => ['sometimes', 'nullable', 'string', Rule::in(Activity::OUTCOMES[$type] ?? [])],
            'comment' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'contact_id' => [
                'nullable',
                'required_without_all:conversation_id,opportunity_id',
                'integer',
                Rule::exists('contacts', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'conversation_id' => [
                'nullable',
                'integer',
                Rule::exists('conversations', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'opportunity_id' => [
                'nullable',
                'integer',
                Rule::exists('opportunities', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function canViewRelation(User $user, string $modelClass, string $input): bool
    {
        if (! $this->filled($input) || filter_var($this->input($input), FILTER_VALIDATE_INT) === false) {
            return true;
        }

        $model = $modelClass::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->find($this->integer($input));

        return $model === null || $user->can('view', $model);
    }
}
