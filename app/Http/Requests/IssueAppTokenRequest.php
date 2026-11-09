<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class IssueAppTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    public function credentialsMatch(): bool
    {
        $expectedUsername = (string) config('services.absensi_api.username');
        $expectedPassword = (string) config('services.absensi_api.password');

        if ($expectedUsername === '' || $expectedPassword === '') {
            return false;
        }

        return hash_equals($expectedUsername, (string) $this->input('username'))
            && $expectedPassword === (string) $this->input('password');
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422));
    }
}
