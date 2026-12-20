<?php

namespace App\Http\Requests;

use App\Rules\PlainTextMax;
use Illuminate\Foundation\Http\FormRequest;

class StoreNoteRequest extends FormRequest
{
    public function rules(): array
    {
        return ['body' => PlainTextMax::rules(10000, required: true)];
    }
}
