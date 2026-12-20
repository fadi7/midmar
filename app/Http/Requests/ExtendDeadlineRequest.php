<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ExtendDeadlineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'new_due_on' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|max:5000',
            'reference_text' => 'nullable|string|max:255',
        ];
    }
}
