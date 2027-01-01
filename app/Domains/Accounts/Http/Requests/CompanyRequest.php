<?php

namespace App\Domains\Accounts\Http\Requests;

use App\Domains\Metadata\Http\Requests\Concerns\ValidatesCustomFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

/**
 * The form behind editing the company the request header points at.
 *
 * The name has to stay unique across the whole installation, the company being
 * edited excepted — and it is excepted by the header value, not by a routed
 * model, because this endpoint has no route parameter to work from.
 */
class CompanyRequest extends FormRequest
{
    use ValidatesCustomFields;

    /** Columns lifted off the validated payload onto the company row. */
    private const COMPANY_FIELDS = [
        'name',
        'email',
        'website',
        'ico',
        'vat_id',
        'tax_id',
        'vat_payer',
        'vat_regime',
        'registry_info',
        'bank_name',
        'bank_account_holder',
        'bank_iban',
        'bank_bic',
        'bank_account_prefix',
        'bank_account_number',
        'bank_code',
    ];

    /**
     * Ownership is settled by the gate in the controller, so every caller that
     * got this far is let through.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The two tax identifiers are declared but unchecked; the country of the
     * address block is required whether or not an address was submitted.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                $this->unclaimedName(),
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
            ],
            'website' => [
                'nullable',
                'string',
                'max:255',
            ],
            'ico' => [
                'nullable',
                'string',
                'max:32',
            ],
            'vat_id' => [
                'nullable',
            ],
            'tax_id' => [
                'nullable',
            ],
            'vat_payer' => [
                'nullable',
                'boolean',
            ],
            'vat_regime' => [
                'nullable',
                'string',
                Rule::in(['vat_payer', 'non_vat_payer', 'identified_person']),
            ],
            'registry_info' => [
                'nullable',
                'string',
                'max:500',
            ],
            'bank_name' => ['nullable'],
            'bank_account_holder' => ['nullable'],
            'bank_iban' => ['nullable'],
            'bank_bic' => ['nullable'],
            'bank_account_prefix' => ['nullable'],
            'bank_account_number' => ['nullable'],
            'bank_code' => ['nullable'],
            'bank_accounts' => ['nullable', 'array'],
            'bank_accounts.*.id' => ['nullable', 'integer'],
            'bank_accounts.*.currency_id' => ['nullable', 'integer'],
            'bank_accounts.*.label' => ['nullable', 'string', 'max:100'],
            'bank_accounts.*.bank_name' => ['nullable', 'string', 'max:255'],
            'bank_accounts.*.account_holder' => ['nullable', 'string', 'max:255'],
            'bank_accounts.*.account_prefix' => ['nullable', 'string', 'max:20'],
            'bank_accounts.*.account_number' => ['nullable', 'string', 'max:50'],
            'bank_accounts.*.bank_code' => ['nullable', 'string', 'max:20'],
            'bank_accounts.*.iban' => ['nullable', 'string', 'max:64'],
            'bank_accounts.*.bic' => ['nullable', 'string', 'max:32'],
            'bank_accounts.*.qr_mode' => ['nullable', 'string', Rule::in(['auto', 'spayd', 'epc', 'none'])],
            'bank_accounts.*.is_default' => ['nullable', 'boolean'],
            'bank_accounts.*.is_active' => ['nullable', 'boolean'],
            'bank_accounts.*.fio_api_token' => ['nullable', 'string', 'max:255'],
            'bank_accounts.*.clear_fio_token' => ['nullable', 'boolean'],
            'address.country_id' => [
                'required',
            ],
            ...$this->customFieldRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateCustomFieldAnswers($validator);
    }

    /**
     * The name has to be free across the whole installation, with one company
     * excused: the one named by the request header.
     *
     * The exception is keyed on the header value rather than on a loaded model
     * — nothing here checks that the header names a company that exists, so a
     * header pointing at nothing simply excuses no row at all.
     */
    private function unclaimedName(): Unique
    {
        return Rule::unique('companies')->ignore($this->header('company'), 'id');
    }

    /**
     * The columns to write, with a slug rebuilt from the submitted name.
     *
     * Both tax identifiers are declared as nullable rules here, so unlike the
     * creation form they do survive into the validated payload and are written
     * through. The slug is derived from the raw input rather than the
     * validated set, which is the same string either way.
     */
    public function getCompanyPayload()
    {
        $payload = Arr::only($this->validated(), self::COMPANY_FIELDS);

        if (array_key_exists('ico', $payload) && ! array_key_exists('tax_id', $payload)) {
            $payload['tax_id'] = $payload['ico'];
        } elseif (array_key_exists('tax_id', $payload) && ! array_key_exists('ico', $payload)) {
            $payload['ico'] = $payload['tax_id'];
        }

        if (! empty($payload['vat_regime'])) {
            $payload['vat_payer'] = $payload['vat_regime'] === 'vat_payer';
        } elseif (array_key_exists('vat_payer', $payload)) {
            $payload['vat_regime'] = $payload['vat_payer'] ? 'vat_payer' : 'non_vat_payer';
        }

        return array_merge(
            $payload,
            ['slug' => Str::slug($this->name)]
        );
    }
}
