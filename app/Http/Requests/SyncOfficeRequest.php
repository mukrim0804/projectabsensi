<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncOfficeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'anchor_lat' => ['required', 'numeric', 'between:-90,90'],
            'anchor_lng' => ['required', 'numeric', 'between:-180,180'],
            'preset_key' => ['required', 'string', 'in:in_office,outside_radius,out_of_town'],
        ];
    }
}
