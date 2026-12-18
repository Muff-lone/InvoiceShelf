<?php

namespace App\Domains\Accounts\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyBankAccountResource extends JsonResource
{
    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $account = $this->resource;

        return [
            'id' => $account->id,
            'company_id' => $account->company_id,
            'currency_id' => $account->currency_id,
            'currency_code' => $account->currency?->code,
            'label' => $account->label,
            'bank_name' => $account->bank_name,
            'account_holder' => $account->account_holder,
            'account_prefix' => $account->account_prefix,
            'account_number' => $account->account_number,
            'bank_code' => $account->bank_code,
            'formatted_national_account' => $account->formattedNationalAccount(),
            'iban' => $account->resolvedIban(),
            'bic' => $account->bic,
            'qr_mode' => $account->qr_mode ?: 'auto',
            'is_default' => (bool) $account->is_default,
            'is_active' => (bool) ($account->is_active ?? true),
            'sort_order' => (int) ($account->sort_order ?? 0),
            'has_fio_token' => ! empty($account->fio_api_token),
            'fio_last_sync_at' => $account->fio_last_sync_at?->toIso8601String(),
        ];
    }
}
