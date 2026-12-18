<?php

namespace App\Domains\Sales\Application\Composition;

use App\Domains\Accounts\Application\CompanyBankAccountService;
use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Sales\Models\Invoice;
use App\Support\CzechIban;
use App\Support\DocumentTotals;
use App\Support\MoneyConversion;
use Illuminate\Support\Arr;

/**
 * The stored attributes of an invoice, built from what the invoice form
 * submits. The write request and the server-side composer both come through
 * here, so an invoice is stored the same way whoever wrote it.
 */
final class InvoiceAttributes
{
    /**
     * Totals are recomputed from the submitted lines (GHSA-8c69): whatever
     * sub_total / total / tax the client sent is discarded. The document
     * honors an explicitly submitted currency and falls back to the
     * customer's currency when omitted. Bank account resolution and its
     * immutable snapshot are always derived server-side so the client cannot
     * forge them, and an invoice is never allowed to declare itself a credit
     * note: those are minted by the credit-note service alone.
     *
     * @param  array<string, mixed>  $input  the form's submission; items, taxes and custom fields are stored apart
     * @return array<string, mixed>
     */
    public static function fromInput(array $input, int|string|null $companyId, ?int $creatorId): array
    {
        $customer = Customer::find($input['customer_id'] ?? null);
        $currencyId = ! empty($input['currency_id'])
            ? (int) $input['currency_id']
            : $customer?->currency_id;

        $rate = (string) CompanySetting::getSetting('currency', $companyId) !== (string) $currencyId
            ? ($input['exchange_rate'] ?? null)
            : 1;

        $perItemTax = CompanySetting::getSetting('tax_per_item', $companyId) ?? 'NO';
        $perItemDiscount = CompanySetting::getSetting('discount_per_item', $companyId) ?? 'NO';
        $discountVal = $input['discount_val'] ?? null;

        $sums = DocumentTotals::compute(
            $input['items'] ?? [],
            $input['taxes'] ?? [],
            $discountVal,
            $perItemTax,
            (bool) ($input['tax_included'] ?? false),
            $perItemDiscount
        );

        [$resolvedBankAccountId, $bankSnapshot] = self::resolveBankSnapshot(
            $companyId,
            isset($input['company_bank_account_id']) && is_numeric($input['company_bank_account_id'])
                ? (int) $input['company_bank_account_id']
                : null,
            $currencyId ? (int) $currencyId : null,
        );

        return array_merge(Arr::except($input, ['items', 'taxes', 'customFields']), [
            'creator_id' => $creatorId,
            'type' => Invoice::TYPE_INVOICE,
            'related_invoice_id' => null,
            'credit_reason' => null,
            'status' => array_key_exists('invoiceSend', $input) ? Invoice::STATUS_SENT : Invoice::STATUS_DRAFT,
            'paid_status' => Invoice::STATUS_UNPAID,
            'company_id' => $companyId,
            'company_bank_account_id' => $resolvedBankAccountId,
            'bank_account_snapshot' => $bankSnapshot,
            'tax_per_item' => $perItemTax,
            'discount_per_item' => $perItemDiscount,
            'sub_total' => $sums['sub_total'],
            'total' => $sums['total'],
            'tax' => $sums['tax'],
            'due_amount' => $sums['total'],
            'sent' => (bool) ($input['sent'] ?? false),
            'viewed' => (bool) ($input['viewed'] ?? false),
            'exchange_rate' => $rate,
            'base_total' => MoneyConversion::toBaseMinor($sums['total'], $rate),
            'base_discount_val' => MoneyConversion::toBaseMinor($discountVal, $rate),
            'base_sub_total' => MoneyConversion::toBaseMinor($sums['sub_total'], $rate),
            'base_tax' => MoneyConversion::toBaseMinor($sums['tax'], $rate),
            'base_due_amount' => MoneyConversion::toBaseMinor($sums['total'], $rate),
            'currency_id' => $currencyId,
        ]);
    }

    /**
     * @return array{0: int|null, 1: array<string, mixed>|null}
     */
    private static function resolveBankSnapshot(
        int|string|null $companyId,
        ?int $requestedBankAccountId,
        ?int $currencyId,
    ): array {
        if (! $companyId) {
            return [null, null];
        }

        $account = app(CompanyBankAccountService::class)->resolveForInvoice(
            $companyId,
            $requestedBankAccountId,
            $currencyId,
        );

        if ($account) {
            return [$account->id, $account->toSnapshot()];
        }

        $company = Company::find($companyId);
        if (! $company) {
            return [null, null];
        }

        $hasLegacyBank = ! empty($company->bank_iban)
            || ! empty($company->bank_account_number)
            || ! empty($company->bank_name);

        if (! $hasLegacyBank) {
            return [null, null];
        }

        return [
            null,
            [
                'id' => null,
                'label' => $company->bank_name,
                'currency_id' => null,
                'currency_code' => null,
                'bank_name' => $company->bank_name,
                'account_holder' => $company->bank_account_holder,
                'account_prefix' => $company->bank_account_prefix,
                'account_number' => $company->bank_account_number,
                'bank_code' => $company->bank_code,
                'iban' => CzechIban::normalize($company->bank_iban)
                    ?? CzechIban::fromCzechAccount(
                        $company->bank_account_number,
                        $company->bank_code,
                        $company->bank_account_prefix,
                    ),
                'bic' => $company->bank_bic ? strtoupper(trim($company->bank_bic)) : null,
                'qr_mode' => 'auto',
            ],
        ];
    }
}
