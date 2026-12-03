<?php

namespace App\Http\Requests;

use App\Http\Controllers\StudentEnrollmentController;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEnrollmentBatch extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => 'required|array',
            'data.*.student_id' => 'required|string|exists:siswa,nisn',
            'data.*.class_id' => 'required|integer|exists:kelas,id',
            'data.*.academic_year_id' => 'required|integer|exists:academic_years,id',
            'data.*.status' => ['nullable', 'string', Rule::in(StudentEnrollmentController::STATUSES)],
        ];
    }
}
