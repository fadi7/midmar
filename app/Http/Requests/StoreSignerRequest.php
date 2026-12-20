<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSignerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:180',
            'title' => 'required|string|max:180',
        ];
    }
}
