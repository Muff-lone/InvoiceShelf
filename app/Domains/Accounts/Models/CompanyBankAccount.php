<?php

namespace App\Domains\Accounts\Models;

use App\Domains\Money\Models\Currency;
use App\Support\CzechIban;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bank account belonging to a company, switchable per invoice and tied to a
 * billing currency (such as CZK or EUR).
 */
class CompanyBankAccount extends Model
{
    protected $table = 'company_bank_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'currency_id' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'fio_api_token' => 'encrypted',
            'fio_last_sync_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function scopeForCompany(Builder $query, int|string $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Resolved IBAN: explicit IBAN if stored, otherwise deterministically
     * derived from Czech national account components.
     */
    public function resolvedIban(): ?string
    {
        return CzechIban::normalize($this->iban)
            ?? CzechIban::fromCzechAccount($this->account_number, $this->bank_code, $this->account_prefix);
    }

    /**
     * Formatted national account number ("prefix-number/code"), if available.
     */
    public function formattedNationalAccount(): ?string
    {
        return CzechIban::formatNational($this->account_number, $this->bank_code, $this->account_prefix);
    }

    /**
     * Immutable snapshot stored on invoices at save time so historical PDFs
     * never mutate when company settings change later.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'currency_id' => $this->currency_id,
            'currency_code' => $this->currency?->code,
            'bank_name' => $this->bank_name,
            'account_holder' => $this->account_holder,
            'account_prefix' => $this->account_prefix,
            'account_number' => $this->account_number,
            'bank_code' => $this->bank_code,
            'iban' => $this->resolvedIban(),
            'bic' => $this->bic ? strtoupper(trim($this->bic)) : null,
            'qr_mode' => $this->qr_mode ?: 'auto',
        ];
    }
}
