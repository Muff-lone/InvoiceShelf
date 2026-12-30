<?php

namespace App\Domains\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MfaPasskeyLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'passkey_login_token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'remember' => ['nullable', 'boolean'],
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string'],
            'credential.response' => ['required', 'array'],
            'credential.response.clientDataJSON' => ['required', 'string'],
            'credential.response.authenticatorData' => ['required', 'string'],
            'credential.response.signature' => ['required', 'string'],
        ];
    }
}
