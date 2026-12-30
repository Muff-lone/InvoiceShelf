<?php

namespace App\Domains\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MfaVerifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'challenge_token' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:32', 'required_without:credential'],
            'credential' => ['nullable', 'array', 'required_without:code'],
            'credential.id' => ['required_with:credential', 'string'],
            'credential.response' => ['required_with:credential', 'array'],
            'credential.response.clientDataJSON' => ['required_with:credential', 'string'],
            'credential.response.authenticatorData' => ['required_with:credential', 'string'],
            'credential.response.signature' => ['required_with:credential', 'string'],
        ];
    }
}
