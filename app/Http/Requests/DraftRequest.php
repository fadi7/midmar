<?php

namespace App\Http\Requests;

use App\Rules\PlainTextMax;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** An outgoing letter or circular draft; the route's {documentType} decides which fields apply. */
class DraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->isMethod('put') || $this->route('documentType') !== 'outgoing'
            || $this->user()->can('edit-record-content');
    }

    public function rules(): array
    {
        $outgoing = $this->route('documentType') === 'outgoing';

        return [
            'subject' => ($outgoing ? 'required' : 'nullable').'|string|max:512',
            'body' => PlainTextMax::rules(100000),
            'addressee_name' => $outgoing ? 'nullable|string|max:180' : 'exclude',
            'addressee_title' => $outgoing ? 'nullable|string|max:180' : 'exclude',
            'signer_id' => ['required', 'integer', Rule::exists('signers', 'id')->where('active', true)],
            'organization_id' => $outgoing ? 'required|integer|exists:organizations,id' : 'exclude',
            'draft_document_date' => ($outgoing ? 'required' : 'nullable').'|date_format:Y-m-d',
            'original_due_on' => 'nullable|date_format:Y-m-d',
            'requires_reply' => $outgoing ? 'exclude' : 'sometimes|boolean',
            'deadline_description' => 'nullable|string|max:500',
            // Only when creating an outgoing letter: the incoming records it answers. Links are managed separately afterwards.
            'reply_to_ids' => $this->isMethod('post') ? ($outgoing ? 'sometimes|array|max:50' : 'prohibited') : 'exclude',
            'reply_to_ids.*' => $this->isMethod('post') && $outgoing ? 'required|integer|distinct' : 'exclude',
        ];
    }

    public function messages(): array
    {
        return [
            'reply_to_ids.prohibited' => 'التعميم لا يكون ردًا على وارد؛ اربط الواردات بالتعميم كردود عليه.',
            'reply_to_ids.max' => 'يمكن ربط 50 واردًا كحد أقصى.',
            'reply_to_ids.array' => 'قائمة الواردات المرتبطة غير صالحة.',
            'reply_to_ids.*.integer' => 'أحد الواردات المختارة غير صالح.',
            'reply_to_ids.*.distinct' => 'اخترت الوارد نفسه أكثر من مرة.',
        ];
    }
}
