<?php

namespace App\Http\Requests;

use App\Rules\PlainTextMax;
use Illuminate\Foundation\Http\FormRequest;

class StoreIncomingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'subject' => 'required|string|max:512',
            'organization_id' => 'nullable|integer|exists:organizations,id',
            'received_on' => 'required|date_format:Y-m-d',
            'received_via' => 'required|string|max:80',
            'source_document_number' => 'nullable|string|max:120',
            'source_document_date' => 'nullable|date_format:Y-m-d',
            'body' => PlainTextMax::rules(100000),
            'reply_to_ids' => 'sometimes|array|max:50',
            'reply_to_ids.*' => 'required|integer|distinct',
        ];
    }
}
