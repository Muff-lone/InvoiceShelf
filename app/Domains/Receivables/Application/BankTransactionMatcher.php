<?php

namespace App\Domains\Receivables\Application;

use App\Domains\Accounts\Models\CompanyBankAccount;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Money\Application\ExchangeRateLookup;
use App\Domains\Money\Models\Currency;
use App\Domains\Receivables\Contracts\PaymentNumberAssigner;
use App\Domains\Receivables\Models\BankTransaction;
use App\Domains\Receivables\Models\Payment;
use App\Domains\Receivables\Models\PaymentMethod;
use App\Domains\Sales\Models\Invoice;
use App\Support\MoneyConversion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Persists parsed bank movements without duplicates and matches incoming credit
 * transactions to open invoices by Variable Symbol, currency, and open balance.
 */
class BankTransactionMatcher
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly PaymentNumberAssigner $paymentNumberAssigner,
        private readonly ExchangeRateLookup $exchangeRateLookup,
    ) {}

    /**
     * Persist parsed rows (deduplicating on company + bank account + external_id)
     * and optionally auto-match incoming credit transactions.
     *
     * @param  list<array<string, mixed>>  $parsedRows
     * @return array{imported: int, skipped: int, matched: int}
     */
    public function ingest(
        int $companyId,
        ?int $bankAccountId,
        array $parsedRows,
        int $userId,
        bool $autoMatch = true,
    ): array {
        $account = $bankAccountId
            ? CompanyBankAccount::query()->where('company_id', $companyId)->find($bankAccountId)
            : null;

        $homeCurrencyId = (int) CompanySetting::getSetting('currency', $companyId);
        $currenciesByCode = Currency::query()->get(['id', 'code'])->keyBy(fn (Currency $c) => strtoupper($c->code));

        $imported = 0;
        $skipped = 0;
        $newTransactions = [];

        foreach ($parsedRows as $row) {
            $extId = (string) ($row['external_id'] ?? '');
            if ($extId === '') {
                continue;
            }

            $exists = BankTransaction::query()
                ->where('company_id', $companyId)
                ->where('company_bank_account_id', $account?->id)
                ->where('external_id', $extId)
                ->exists();

            if ($exists) {
                $skipped++;

                continue;
            }

            $code = strtoupper((string) ($row['currency_code'] ?? ''));
            $currencyId = ($code !== '' && $currenciesByCode->has($code))
                ? (int) $currenciesByCode->get($code)->id
                : ($account?->currency_id ?: $homeCurrencyId);

            $resolvedCode = $currenciesByCode->firstWhere('id', $currencyId)?->code ?? ($code ?: null);

            $tx = BankTransaction::query()->create([
                'company_id' => $companyId,
                'company_bank_account_id' => $account?->id,
                'external_id' => $extId,
                'source' => $row['source'] ?? 'csv',
                'booking_date' => $row['booking_date'] ?? now()->format('Y-m-d'),
                'direction' => $row['direction'] ?? BankTransaction::DIRECTION_CREDIT,
                'amount' => (int) ($row['amount'] ?? 0),
                'currency_id' => $currencyId,
                'currency_code' => $resolvedCode,
                'variable_symbol' => $row['variable_symbol'] ?? null,
                'constant_symbol' => $row['constant_symbol'] ?? null,
                'specific_symbol' => $row['specific_symbol'] ?? null,
                'counter_account' => $row['counter_account'] ?? null,
                'counter_iban' => $row['counter_iban'] ?? null,
                'counter_name' => $row['counter_name'] ?? null,
                'message' => $row['message'] ?? null,
                'match_status' => ($row['direction'] ?? 'credit') === BankTransaction::DIRECTION_CREDIT
                    ? BankTransaction::STATUS_PENDING
                    : BankTransaction::STATUS_IGNORED,
            ]);

            $imported++;
            $newTransactions[] = $tx;
        }

        $matched = 0;
        if ($autoMatch && $newTransactions !== []) {
            foreach ($newTransactions as $tx) {
                if ($this->tryAutoMatchTransaction($tx, $userId)) {
                    $matched++;
                }
            }
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'matched' => $matched,
        ];
    }

    /**
     * Re-run automatic Variable Symbol matching across all pending credit
     * transactions of a company.
     */
    public function autoMatchPending(int $companyId, int $userId): int
    {
        $pending = BankTransaction::query()
            ->where('company_id', $companyId)
            ->where('direction', BankTransaction::DIRECTION_CREDIT)
            ->where('match_status', BankTransaction::STATUS_PENDING)
            ->orderBy('booking_date')
            ->orderBy('id')
            ->get();

        $matched = 0;
        foreach ($pending as $tx) {
            if ($this->tryAutoMatchTransaction($tx, $userId)) {
                $matched++;
            }
        }

        return $matched;
    }

    /**
     * Attempt to automatically pair one pending credit movement by its Variable Symbol.
     */
    public function tryAutoMatchTransaction(BankTransaction $tx, int $userId): bool
    {
        if (
            $tx->direction !== BankTransaction::DIRECTION_CREDIT
            || $tx->match_status !== BankTransaction::STATUS_PENDING
            || (int) $tx->amount < 1
        ) {
            return false;
        }

        $normalizedVs = self::normalizeVs($tx->variable_symbol)
            ?? self::normalizeVs(BankStatementParser::extractVariableSymbolFromText($tx->message));

        if ($normalizedVs === null) {
            return false;
        }

        $openInvoices = $this->openPayableInvoices($tx->company_id, $tx->currency_id);

        $matches = $openInvoices->filter(function (Invoice $invoice) use ($normalizedVs): bool {
            $invVs = self::normalizeVs($invoice->variable_symbol)
                ?? self::normalizeVs($invoice->invoice_number);

            return $invVs !== null && $invVs === $normalizedVs;
        })->values();

        if ($matches->count() !== 1) {
            return false;
        }

        /** @var Invoice $invoice */
        $invoice = $matches->first();

        // Auto-match exact, partial (tx.amount <= due_amount), or slight overpayment?
        // Overpayments (> due_amount) are left as suggested so the user decides whether
        // the excess is customer credit or covers a second invoice.
        if ((int) $tx->amount > (int) $invoice->due_amount) {
            return false;
        }

        $this->pairWithAllocations(
            $tx,
            [['invoice_id' => $invoice->id, 'amount' => (int) $tx->amount]],
            $userId,
        );

        return true;
    }

    /**
     * Manually match a pending bank transaction to one or more open invoices of the
     * same customer and currency. Any unallocated remainder stays as customer credit.
     *
     * @param  array<int, array{invoice_id: int, amount?: int|null}>  $requestedAllocations
     */
    public function manualMatch(
        BankTransaction $tx,
        array $requestedAllocations,
        int $userId,
        ?float $exchangeRate = null,
    ): Payment {
        if ($tx->match_status === BankTransaction::STATUS_MATCHED && $tx->payment_id) {
            throw ValidationException::withMessages([
                'bank_transaction' => ['bank_transaction_already_matched'],
            ]);
        }

        if ($requestedAllocations === []) {
            throw ValidationException::withMessages([
                'allocations' => ['payment_allocation_required'],
            ]);
        }

        $invoiceIds = collect($requestedAllocations)->pluck('invoice_id')->map(fn ($id) => (int) $id)->all();
        $invoices = Invoice::query()
            ->where('company_id', $tx->company_id)
            ->whereIn('id', $invoiceIds)
            ->get()
            ->keyBy('id');

        if ($invoices->count() !== count(array_unique($invoiceIds))) {
            throw ValidationException::withMessages([
                'allocations' => ['payment_allocation_invoice_not_found'],
            ]);
        }

        $remaining = (int) $tx->amount;
        $normalised = [];

        foreach ($requestedAllocations as $row) {
            $inv = $invoices->get((int) $row['invoice_id']);
            $open = max(0, (int) $inv->due_amount);
            $amount = isset($row['amount']) && (int) $row['amount'] > 0
                ? (int) $row['amount']
                : min($remaining, $open);

            if ($amount < 1) {
                continue;
            }

            $normalised[] = [
                'invoice_id' => $inv->id,
                'amount' => $amount,
            ];
            $remaining -= $amount;
        }

        if ($normalised === []) {
            throw ValidationException::withMessages([
                'allocations' => ['payment_allocation_invalid'],
            ]);
        }

        return $this->pairWithAllocations($tx, $normalised, $userId, $exchangeRate);
    }

    /**
     * Rank candidate open invoices for an unmatched bank transaction so the UI
     * can offer 1-click pairing suggestions.
     *
     * @return list<array<string, mixed>>
     */
    public function suggestedInvoices(BankTransaction $tx, ?Collection $preloadedOpenInvoices = null): array
    {
        if (
            $tx->direction !== BankTransaction::DIRECTION_CREDIT
            || $tx->match_status !== BankTransaction::STATUS_PENDING
        ) {
            return [];
        }

        $candidates = ($preloadedOpenInvoices ?? $this->openPayableInvoices($tx->company_id))
            ->where('currency_id', $tx->currency_id);

        $txVs = self::normalizeVs($tx->variable_symbol)
            ?? self::normalizeVs(BankStatementParser::extractVariableSymbolFromText($tx->message));
        $msgLower = mb_strtolower((string) ($tx->message ?? ''));
        $counterLower = mb_strtolower((string) ($tx->counter_name ?? ''));

        $scored = [];

        foreach ($candidates as $invoice) {
            $score = 0;
            $reasons = [];

            $invVs = self::normalizeVs($invoice->variable_symbol)
                ?? self::normalizeVs($invoice->invoice_number);

            if ($txVs !== null && $invVs !== null && $txVs === $invVs) {
                $score += 100;
                $reasons[] = 'vs_match';
            } elseif ($invVs !== null && $msgLower !== '' && str_contains($msgLower, $invVs)) {
                $score += 70;
                $reasons[] = 'vs_in_message';
            } elseif ($msgLower !== '' && str_contains($msgLower, mb_strtolower((string) $invoice->invoice_number))) {
                $score += 70;
                $reasons[] = 'number_in_message';
            }

            if ((int) $invoice->due_amount === (int) $tx->amount) {
                $score += 50;
                $reasons[] = 'amount_match';
            }

            $customerName = mb_strtolower((string) ($invoice->customer?->name ?? ''));
            if ($counterLower !== '' && $customerName !== '' && (str_contains($counterLower, $customerName) || str_contains($customerName, $counterLower))) {
                $score += 30;
                $reasons[] = 'customer_match';
            }

            if ($score > 0) {
                $scored[] = [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'variable_symbol' => $invoice->variable_symbol,
                    'customer_id' => $invoice->customer_id,
                    'customer_name' => $invoice->customer?->name,
                    'due_amount' => (int) $invoice->due_amount,
                    'total' => (int) $invoice->total,
                    'currency_id' => (int) $invoice->currency_id,
                    'formatted_due_date' => $invoice->formattedDueDate,
                    'score' => $score,
                    'reasons' => $reasons,
                ];
            }
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, 5);
    }

    /**
     * @return Collection<int, Invoice>
     */
    public function openPayableInvoices(int $companyId, ?int $currencyId = null): Collection
    {
        return Invoice::query()
            ->with(['customer', 'currency'])
            ->where('company_id', $companyId)
            ->where('type', Invoice::TYPE_INVOICE)
            ->where('status', '!=', Invoice::STATUS_DRAFT)
            ->whereIn('paid_status', [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIALLY_PAID])
            ->where('due_amount', '>', 0)
            ->when($currencyId !== null, fn ($q) => $q->where('currency_id', $currencyId))
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    public static function normalizeVs(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }

        $trimmed = ltrim($digits, '0');

        return $trimmed !== '' ? $trimmed : '0';
    }

    /**
     * @param  array<int, array{invoice_id: int, amount: int}>  $allocations
     */
    private function pairWithAllocations(
        BankTransaction $tx,
        array $allocations,
        int $userId,
        ?float $explicitRate = null,
    ): Payment {
        return DB::transaction(function () use ($tx, $allocations, $userId, $explicitRate): Payment {
            $firstInvoice = Invoice::query()->findOrFail($allocations[0]['invoice_id']);
            $customerId = (int) $firstInvoice->customer_id;
            $companyId = (int) $tx->company_id;
            $currencyId = (int) $tx->currency_id;

            $homeCurrencyId = (int) CompanySetting::getSetting('currency', $companyId);
            $rate = 1.0;

            if ($currencyId !== $homeCurrencyId) {
                if ($explicitRate !== null && $explicitRate > 0) {
                    $rate = $explicitRate;
                } else {
                    $currency = Currency::find($currencyId);
                    $lookedUp = $currency
                        ? $this->exchangeRateLookup->rate($currency, $companyId, $tx->booking_date?->format('Y-m-d'))
                        : null;
                    $rate = ($lookedUp !== null && $lookedUp > 0)
                        ? $lookedUp
                        : ((float) ($firstInvoice->exchange_rate ?: 1.0));
                }
            }

            $methodId = PaymentMethod::query()
                ->where('company_id', $companyId)
                ->where(fn ($q) => $q->where('name', 'LIKE', '%Bank%')->orWhere('name', 'LIKE', '%Převod%'))
                ->value('id');

            $number = $this->paymentNumberAssigner->next(
                new Payment,
                $companyId,
                $customerId,
                generateNumber: true,
            )->number;

            $bookingDate = $tx->booking_date
                ? $tx->booking_date->format('Y-m-d')
                : now()->format('Y-m-d');

            $payment = $this->paymentService->create(
                attributes: [
                    'company_id' => $companyId,
                    'creator_id' => $userId,
                    'customer_id' => $customerId,
                    'currency_id' => $currencyId,
                    'company_bank_account_id' => $tx->company_bank_account_id,
                    'bank_transaction_id' => $tx->id,
                    'payment_method_id' => $methodId,
                    'payment_number' => $number,
                    'payment_date' => $bookingDate,
                    'amount' => (int) $tx->amount,
                    'exchange_rate' => $rate,
                    'base_amount' => MoneyConversion::toBaseMinor((int) $tx->amount, $rate),
                    'variable_symbol' => $tx->variable_symbol ?: $firstInvoice->variable_symbol,
                    'constant_symbol' => $tx->constant_symbol,
                    'specific_symbol' => $tx->specific_symbol,
                    'notes' => $tx->message,
                ],
                allocations: $allocations,
            );

            $tx->update([
                'match_status' => BankTransaction::STATUS_MATCHED,
                'payment_id' => $payment->id,
                'matched_at' => now(),
            ]);

            return $payment;
        });
    }
}
