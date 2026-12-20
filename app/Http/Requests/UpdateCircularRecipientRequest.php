<?php

namespace App\Http\Requests;

use App\Support\DeadlineAlerts;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCircularRecipientRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'replied' => 'sometimes|boolean',
            'manual_reply_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.DeadlineAlerts::today()],
            'reply_method' => 'nullable|string|max:80',
            'reply_reference' => 'nullable|string|max:255',
            'reply_note' => 'nullable|string|max:5000',
            'exempt' => 'sometimes|boolean',
            'exemption_reason' => 'nullable|string|max:1000',
            'new_due_on' => 'sometimes|required|date_format:Y-m-d',
            'extension_reason' => 'required_with:new_due_on|string|max:1000',
        ];
    }
}
