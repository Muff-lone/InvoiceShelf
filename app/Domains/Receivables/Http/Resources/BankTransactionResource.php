<?php

namespace App\Domains\Receivables\Http\Resources;

use App\Domains\Accounts\Http\Resources\CompanyBankAccountResource;
use App\Domains\Money\Http\Resources\CurrencyResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BankTransactionResource extends JsonResource
{
    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $tx = $this->resource;

        return [
            'id' => $tx->id,
            'company_id' => $tx->company_id,
            'company_bank_account_id' => $tx->company_bank_account_id,
            'external_id' => $tx->external_id,
            'source' => $tx->source,
            'booking_date' => $tx->booking_date?->format('Y-m-d'),
            'direction' => $tx->direction,
            'amount' => (int) $tx->amount,
            'currency_id' => $tx->currency_id,
            'currency_code' => $tx->currency_code ?? $tx->currency?->code,
            'variable_symbol' => $tx->variable_symbol,
            'constant_symbol' => $tx->constant_symbol,
            'specific_symbol' => $tx->specific_symbol,
            'counter_account' => $tx->counter_account,
            'counter_iban' => $tx->counter_iban,
            'counter_name' => $tx->counter_name,
            'message' => $tx->message,
            'match_status' => $tx->match_status,
            'payment_id' => $tx->payment_id,
            'matched_at' => $tx->matched_at?->toIso8601String(),
            'currency' => $this->when(
                $tx->relationLoaded('currency') && $tx->currency !== null,
                fn () => new CurrencyResource($tx->currency)
            ),
            'bank_account' => $this->when(
                $tx->relationLoaded('bankAccount') && $tx->bankAccount !== null,
                fn () => new CompanyBankAccountResource($tx->bankAccount)
            ),
            'payment' => $this->when(
                $tx->relationLoaded('payment') && $tx->payment !== null,
                fn () => [
                    'id' => $tx->payment->id,
                    'payment_number' => $tx->payment->payment_number,
                    'allocations' => $tx->payment->relationLoaded('allocations')
                        ? $tx->payment->allocations->map(fn ($a) => [
                            'invoice_id' => $a->invoice_id,
                            'invoice_number' => $a->invoice?->invoice_number,
                            'amount' => (int) $a->amount,
                        ])->values()
                        : [],
                ]
            ),
            'suggested_invoices' => $tx->getAttribute('suggested_invoices') ?? [],
        ];
    }
}
