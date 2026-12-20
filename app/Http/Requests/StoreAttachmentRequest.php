<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttachmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => 'required|file|mimes:pdf,png,jpg,jpeg|max:20480',
            'attachment_role' => ['required', Rule::in(['main', 'supplementary'])],
        ];
    }
}
