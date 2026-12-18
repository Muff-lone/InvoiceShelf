<?php

namespace App\Domains\Receivables\Models;

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanyBankAccount;
use App\Domains\Money\Models\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An incoming or outgoing movement imported from a bank statement (CSV, ABO/GPC,
 * CAMT.053 XML) or synced via Fio API, awaiting or holding a payment match.
 */
class BankTransaction extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_IGNORED = 'ignored';

    public const DIRECTION_CREDIT = 'credit';

    public const DIRECTION_DEBIT = 'debit';

    protected $table = 'bank_transactions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'company_bank_account_id' => 'integer',
            'amount' => 'integer',
            'currency_id' => 'integer',
            'payment_id' => 'integer',
            'booking_date' => 'date:Y-m-d',
            'matched_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function scopeWhereCompany(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('company_id'), request()->header('company'));
    }

    public function scopeForCompany(Builder $query, int|string $companyId): Builder
    {
        return $query->where($this->qualifyColumn('company_id'), $companyId);
    }
}
