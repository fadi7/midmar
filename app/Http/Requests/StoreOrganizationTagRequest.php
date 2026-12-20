<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrganizationTagRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required|string|max:150|unique:organization_tags,name'];
    }
}
