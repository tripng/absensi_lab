<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class StoreRfidCardBatch extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => 'required|array',
            'data.*.uid' => 'required|string|max:50',
            'data.*.nisn' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null) {
                        return;
                    }

                    $owned = DB::table('siswa')->where('nisn', $value)->exists()
                        || DB::table('guru')->where('nip', $value)->exists();

                    if (! $owned) {
                        $fail('The selected nisn is invalid.');
                    }
                },
            ],
            'data.*.status' => 'nullable|string|in:aktif,hilang,nonaktif',
            'data.*.tanggal_terdaftar' => 'nullable|string',
        ];
    }
}
