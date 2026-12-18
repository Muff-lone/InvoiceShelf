<?php

namespace App\Domains\Accounts\Application;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanyBankAccount;
use App\Domains\Accounts\Models\CompanySetting;
use App\Support\CzechIban;
use Illuminate\Support\Facades\DB;

/**
 * Manages a company's invoicing bank accounts and keeps the legacy primary
 * columns on the company row synchronised for backward compatibility.
 */
class CompanyBankAccountService
{
    /**
     * Replace / upsert the company's bank accounts from the company settings form.
     *
     * @param  array<int, array<string, mixed>>  $accountsInput
     */
    public function syncAccounts(Company $company, array $accountsInput): void
    {
        DB::transaction(function () use ($company, $accountsInput): void {
            $existing = $company->bankAccounts()->get()->keyBy('id');
            $keptIds = [];
            $defaultClaimedForCurrency = [];

            foreach (array_values($accountsInput) as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $hasContent = ! empty($row['iban'])
                    || ! empty($row['account_number'])
                    || ! empty($row['bank_name'])
                    || ! empty($row['label'])
                    || ! empty($row['fio_api_token']);

                if (! $hasContent) {
                    continue;
                }

                $id = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
                /** @var CompanyBankAccount|null $account */
                $account = ($id && $existing->has($id)) ? $existing->get($id) : null;

                $currencyId = isset($row['currency_id']) && is_numeric($row['currency_id'])
                    ? (int) $row['currency_id']
                    : null;

                $iban = CzechIban::normalize($row['iban'] ?? null)
                    ?? CzechIban::fromCzechAccount(
                        $row['account_number'] ?? null,
                        $row['bank_code'] ?? null,
                        $row['account_prefix'] ?? null,
                    );

                $currencyKey = (string) ($currencyId ?? 'any');
                $wantsDefault = (bool) ($row['is_default'] ?? ($index === 0));
                if ($wantsDefault && ! isset($defaultClaimedForCurrency[$currencyKey])) {
                    $isDefault = true;
                    $defaultClaimedForCurrency[$currencyKey] = true;
                } elseif (! isset($defaultClaimedForCurrency[$currencyKey])) {
                    $isDefault = true;
                    $defaultClaimedForCurrency[$currencyKey] = true;
                } else {
                    $isDefault = false;
                }

                $qrMode = $row['qr_mode'] ?? 'auto';
                $attributes = [
                    'company_id' => $company->id,
                    'currency_id' => $currencyId,
                    'label' => $this->nullIfEmpty($row['label'] ?? null),
                    'bank_name' => $this->nullIfEmpty($row['bank_name'] ?? null),
                    'account_holder' => $this->nullIfEmpty($row['account_holder'] ?? null),
                    'account_prefix' => $this->nullIfEmpty($row['account_prefix'] ?? null),
                    'account_number' => $this->nullIfEmpty($row['account_number'] ?? null),
                    'bank_code' => $this->nullIfEmpty($row['bank_code'] ?? null),
                    'iban' => $iban,
                    'bic' => $this->nullIfEmpty(isset($row['bic']) ? strtoupper(trim((string) $row['bic'])) : null),
                    'qr_mode' => in_array($qrMode, ['auto', 'spayd', 'epc', 'none'], true)
                        ? $qrMode
                        : 'auto',
                    'is_default' => $isDefault,
                    'is_active' => array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
                    'sort_order' => $index,
                ];

                if (! empty($row['clear_fio_token'])) {
                    $attributes['fio_api_token'] = null;
                } elseif (isset($row['fio_api_token']) && trim((string) $row['fio_api_token']) !== '') {
                    $attributes['fio_api_token'] = trim((string) $row['fio_api_token']);
                }

                if ($account) {
                    $account->update($attributes);
                } else {
                    $account = CompanyBankAccount::query()->create($attributes);
                }

                $keptIds[] = $account->id;
            }

            if ($keptIds === []) {
                $company->bankAccounts()->delete();
            } else {
                $company->bankAccounts()->whereNotIn('id', $keptIds)->delete();
            }

            $this->syncPrimaryColumnsToCompany($company);
        });
    }

    /**
     * When a caller submits legacy single-account fields on `PUT /api/v1/company`
     * without `bank_accounts`, keep the primary bank account row in step.
     */
    public function syncFromLegacyCompanyColumns(Company $company): void
    {
        $hasLegacy = ! empty($company->bank_iban)
            || ! empty($company->bank_account_number)
            || ! empty($company->bank_name);

        if (! $hasLegacy) {
            return;
        }

        $homeCurrencyId = CompanySetting::getSetting('currency', $company->id);
        $currencyId = is_numeric($homeCurrencyId) ? (int) $homeCurrencyId : null;

        $iban = CzechIban::normalize($company->bank_iban)
            ?? CzechIban::fromCzechAccount(
                $company->bank_account_number,
                $company->bank_code,
                $company->bank_account_prefix,
            );

        $primary = $company->bankAccounts()->first();

        $attributes = [
            'company_id' => $company->id,
            'currency_id' => $primary?->currency_id ?? $currencyId,
            'label' => $primary?->label ?: ($company->bank_name ?: 'Hlavní účet'),
            'bank_name' => $company->bank_name,
            'account_holder' => $company->bank_account_holder,
            'account_prefix' => $company->bank_account_prefix,
            'account_number' => $company->bank_account_number,
            'bank_code' => $company->bank_code,
            'iban' => $iban,
            'bic' => $company->bank_bic,
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 0,
        ];

        if ($primary) {
            $primary->update($attributes);
        } else {
            CompanyBankAccount::query()->create($attributes);
        }
    }

    /**
     * Resolve the best active bank account for an invoice currency (and optional explicit id).
     */
    public function resolveForInvoice(int|string $companyId, ?int $bankAccountId, ?int $currencyId): ?CompanyBankAccount
    {
        $accounts = CompanyBankAccount::query()
            ->with('currency')
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        if ($bankAccountId !== null) {
            $explicit = $accounts->firstWhere('id', $bankAccountId);
            if ($explicit) {
                return $explicit;
            }
        }

        if ($currencyId !== null) {
            $forCurrencyDefault = $accounts->first(
                fn (CompanyBankAccount $acc) => (int) $acc->currency_id === $currencyId && $acc->is_default
            );
            if ($forCurrencyDefault) {
                return $forCurrencyDefault;
            }

            $forCurrencyAny = $accounts->first(
                fn (CompanyBankAccount $acc) => (int) $acc->currency_id === $currencyId
            );
            if ($forCurrencyAny) {
                return $forCurrencyAny;
            }
        }

        return $accounts->firstWhere('is_default', true) ?? $accounts->first();
    }

    private function syncPrimaryColumnsToCompany(Company $company): void
    {
        $homeCurrencyId = CompanySetting::getSetting('currency', $company->id);
        $accounts = $company->bankAccounts()->get();

        $primary = null;
        if (is_numeric($homeCurrencyId)) {
            $primary = $accounts->first(
                fn (CompanyBankAccount $acc) => (int) $acc->currency_id === (int) $homeCurrencyId && $acc->is_default
            ) ?? $accounts->first(
                fn (CompanyBankAccount $acc) => (int) $acc->currency_id === (int) $homeCurrencyId
            );
        }

        $primary ??= $accounts->firstWhere('is_default', true) ?? $accounts->first();

        $company->update([
            'bank_name' => $primary?->bank_name,
            'bank_account_holder' => $primary?->account_holder,
            'bank_iban' => $primary?->resolvedIban(),
            'bank_bic' => $primary?->bic,
            'bank_account_prefix' => $primary?->account_prefix,
            'bank_account_number' => $primary?->account_number,
            'bank_code' => $primary?->bank_code,
        ]);
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
