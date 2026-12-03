<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSiswaBatch extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => 'required|array',
            'data.*.nama' => 'required|string',
            'data.*.nisn' => 'required|string',
            'data.*.tahun_masuk' => 'required|integer',
            'data.*.kelas' => 'nullable|string',
            'data.*.foto_path' => 'nullable|string',
            'data.*.status_aktif' => 'nullable|string|in:aktif,nonaktif',
        ];
    }
}
