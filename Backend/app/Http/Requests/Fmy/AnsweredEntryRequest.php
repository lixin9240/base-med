<?php

namespace App\Http\Requests\Fmy;

use Illuminate\Foundation\Http\FormRequest;

class AnsweredEntryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'video_id' => ['nullable', 'integer', 'min:1'],
            'dr_id' => ['nullable', 'string', 'max:32'],
        ];
    }
}
