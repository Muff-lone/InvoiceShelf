<?php

namespace App\Domains\Receivables\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportBankStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required_without:content', 'nullable', 'file', 'max:10240'],
            'content' => ['required_without:file', 'nullable', 'string'],
            'filename' => ['nullable', 'string', 'max:255'],
            'company_bank_account_id' => ['nullable', 'integer'],
            'auto_match' => ['nullable', 'boolean'],
        ];
    }
}
