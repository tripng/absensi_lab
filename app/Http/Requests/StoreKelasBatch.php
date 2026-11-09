<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreKelasBatch extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => 'required|array',
            'data.*.nama_kelas' => 'required|string',
            'data.*.tingkat' => 'nullable|string',
            'data.*.tahun_ajaran' => 'nullable|string',
        ];
    }
}
