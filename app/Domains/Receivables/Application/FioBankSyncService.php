<?php

namespace App\Domains\Receivables\Application;

use App\Domains\Accounts\Models\CompanyBankAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Fetches incoming movements from Fio banka REST API for a configured company
 * bank account and hands them to {@see BankTransactionMatcher}.
 */
class FioBankSyncService
{
    private const BASE_URL = 'https://fioapi.fio.cz/v1/rest';

    public function __construct(
        private readonly BankTransactionMatcher $matcher,
    ) {}

    /**
     * @return array{imported: int, skipped: int, matched: int}
     */
    public function sync(
        CompanyBankAccount $account,
        int $userId,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $token = trim((string) ($account->fio_api_token ?? ''));

        if ($token === '') {
            throw ValidationException::withMessages([
                'company_bank_account_id' => ['fio_token_missing'],
            ]);
        }

        if ($account->fio_last_sync_at && $account->fio_last_sync_at->diffInSeconds(now()) < 30) {
            throw ValidationException::withMessages([
                'company_bank_account_id' => ['fio_rate_limit_wait_30s'],
            ]);
        }

        $from = $fromDate ? Carbon::parse($fromDate)->format('Y-m-d') : now()->subDays(30)->format('Y-m-d');
        $to = $toDate ? Carbon::parse($toDate)->format('Y-m-d') : now()->format('Y-m-d');
        $url = sprintf('%s/periods/%s/%s/%s/transactions.json', self::BASE_URL, urlencode($token), $from, $to);

        try {
            $response = Http::timeout(15)->get($url);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'company_bank_account_id' => ['fio_api_unreachable'],
            ]);
        }

        if ($response->status() === 409) {
            throw ValidationException::withMessages([
                'company_bank_account_id' => ['fio_rate_limit_wait_30s'],
            ]);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'company_bank_account_id' => ['fio_api_error'],
            ]);
        }

        $account->update(['fio_last_sync_at' => now()]);

        $json = $response->json();
        $transactions = $json['accountStatement']['transactionList']['transaction'] ?? [];
        $rows = [];

        foreach ($transactions as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $rawAmount = (float) ($item['column1']['value'] ?? 0);
            $amountMinor = (int) round(abs($rawAmount) * 100);
            if ($amountMinor <= 0) {
                continue;
            }

            $direction = $rawAmount < 0 ? 'debit' : 'credit';
            $rawDate = (string) ($item['column0']['value'] ?? '');
            // Fio returns dates like "2026-10-27+0100"
            $bookingDate = substr($rawDate, 0, 10);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) {
                $bookingDate = now()->format('Y-m-d');
            }

            $idPohyb = (string) ($item['column22']['value'] ?? '');
            $currencyCode = strtoupper(trim((string) ($item['column14']['value'] ?? ($account->currency?->code ?? 'CZK'))));
            $counterAcc = trim((string) ($item['column2']['value'] ?? ''));
            $bankCode = trim((string) ($item['column3']['value'] ?? ''));
            if ($counterAcc !== '' && $bankCode !== '' && ! str_contains($counterAcc, '/')) {
                $counterAcc .= '/'.$bankCode;
            }

            $counterName = trim((string) ($item['column10']['value'] ?? ''));
            $vs = trim((string) ($item['column5']['value'] ?? ''));
            $ks = trim((string) ($item['column4']['value'] ?? ''));
            $ss = trim((string) ($item['column6']['value'] ?? ''));
            $msg = trim((string) ($item['column16']['value'] ?? ($item['column7']['value'] ?? '')));

            if ($vs === '') {
                $vs = (string) (BankStatementParser::extractVariableSymbolFromText($msg) ?? '');
            }

            $rows[] = [
                'external_id' => $idPohyb !== '' ? 'fio-'.$idPohyb : 'fio-'.substr(hash('sha256', json_encode($item).'|'.$idx), 0, 36),
                'source' => 'fio_api',
                'booking_date' => $bookingDate,
                'direction' => $direction,
                'amount' => $amountMinor,
                'currency_code' => $currencyCode,
                'variable_symbol' => $vs !== '' ? substr(preg_replace('/[^0-9]/', '', $vs) ?? '', 0, 10) : null,
                'constant_symbol' => $ks !== '' ? substr(preg_replace('/[^0-9]/', '', $ks) ?? '', 0, 4) : null,
                'specific_symbol' => $ss !== '' ? substr(preg_replace('/[^0-9]/', '', $ss) ?? '', 0, 10) : null,
                'counter_account' => $counterAcc !== '' ? $counterAcc : null,
                'counter_iban' => preg_match('/^[A-Z]{2}\d{2}/i', $counterAcc) ? strtoupper(str_replace(' ', '', $counterAcc)) : null,
                'counter_name' => $counterName !== '' ? $counterName : null,
                'message' => $msg !== '' ? $msg : null,
            ];
        }

        return $this->matcher->ingest(
            companyId: (int) $account->company_id,
            bankAccountId: $account->id,
            parsedRows: $rows,
            userId: $userId,
            autoMatch: true,
        );
    }
}
