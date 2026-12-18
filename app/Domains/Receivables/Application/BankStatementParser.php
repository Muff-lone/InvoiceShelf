<?php

namespace App\Domains\Receivables\Application;

use Carbon\Carbon;

/**
 * Parses bank statements in CSV (Fio, AirBank, ČS, KB, ČSOB, Revolut, generic),
 * Czech ABO/GPC (.gpc), and ISO 20022 CAMT.053 XML (.xml) formats into a
 * normalised list of transaction arrays.
 */
class BankStatementParser
{
    /**
     * @return list<array{
     *     external_id: string,
     *     source: string,
     *     booking_date: string,
     *     direction: string,
     *     amount: int,
     *     currency_code: string|null,
     *     variable_symbol: string|null,
     *     constant_symbol: string|null,
     *     specific_symbol: string|null,
     *     counter_account: string|null,
     *     counter_iban: string|null,
     *     counter_name: string|null,
     *     message: string|null
     * }>
     */
    public function parse(string $rawContent, ?string $filename = null, ?string $defaultCurrencyCode = null): array
    {
        $content = $this->ensureUtf8($rawContent);
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        $trimmed = ltrim($content);

        if ($ext === 'xml' || str_starts_with($trimmed, '<?xml') || str_starts_with($trimmed, '<Document')) {
            return $this->parseCamt053($content, $defaultCurrencyCode);
        }

        if ($ext === 'gpc' || $ext === 'abo' || $this->looksLikeGpc($trimmed)) {
            return $this->parseGpc($content, $defaultCurrencyCode);
        }

        return $this->parseCsv($content, $defaultCurrencyCode);
    }

    /**
     * Extract a variable symbol from unstructured remittance text (e.g. "VS:20260042 Invoice FA-1").
     */
    public static function extractVariableSymbolFromText(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        if (preg_match('/(?:^|[\s;\/,])VS[:\s\/=\-]*(\d{1,10})(?:\b|$)/iu', $text, $matches)) {
            return $matches[1];
        }

        if (preg_match('/\/VS(\d{1,10})(?:\/|$)/i', $text, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function ensureUtf8(string $raw): string
    {
        // Strip UTF-8 BOM
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $converted = @iconv('WINDOWS-1250', 'UTF-8//IGNORE', $raw);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return $raw;
    }

    private function looksLikeGpc(string $trimmed): bool
    {
        return (bool) preg_match('/^07[45]\d{20,}/', $trimmed);
    }

    /**
     * Parse ISO 20022 CAMT.053 XML statement.
     *
     * @return list<array<string, mixed>>
     */
    private function parseCamt053(string $xmlContent, ?string $defaultCurrencyCode): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlContent);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [];
        }

        $namespaces = $xml->getNamespaces(true);
        $ns = reset($namespaces) ?: null;
        if ($ns) {
            $xml->registerXPathNamespace('c', $ns);
            $entries = $xml->xpath('//c:Ntry') ?: [];
        } else {
            $entries = $xml->xpath('//Ntry') ?: [];
        }

        $rows = [];

        foreach ($entries as $idx => $entry) {
            if ($ns) {
                $entry->registerXPathNamespace('c', $ns);
            }

            $amtNode = $ns ? ($entry->xpath('c:Amt')[0] ?? null) : ($entry->Amt ?? null);
            if (! $amtNode) {
                continue;
            }

            $amountMajor = (float) str_replace(',', '.', (string) $amtNode);
            $amountMinor = (int) round(abs($amountMajor) * 100);
            if ($amountMinor <= 0) {
                continue;
            }

            $ccyAttr = (string) ($amtNode['Ccy'] ?? '');
            $currencyCode = $ccyAttr !== '' ? strtoupper($ccyAttr) : $defaultCurrencyCode;

            $ind = strtoupper(trim((string) ($ns ? ($entry->xpath('c:CdtDbtInd')[0] ?? '') : ($entry->CdtDbtInd ?? ''))));
            $direction = $ind === 'DBIT' ? 'debit' : 'credit';

            $dateStr = (string) ($ns
                ? ($entry->xpath('c:BookgDt/c:Dt')[0] ?? $entry->xpath('c:ValDt/c:Dt')[0] ?? '')
                : ($entry->BookgDt->Dt ?? $entry->ValDt->Dt ?? ''));
            $bookingDate = $this->normalizeDate($dateStr);

            $ref = trim((string) ($ns
                ? ($entry->xpath('c:AcctSvcrRef')[0] ?? $entry->xpath('c:NtryRef')[0] ?? '')
                : ($entry->AcctSvcrRef ?? $entry->NtryRef ?? '')));

            $ustrdNodes = $ns ? ($entry->xpath('.//c:RmtInf/c:Ustrd') ?: []) : [];
            $ustrdParts = [];
            foreach ($ustrdNodes as $u) {
                $ustrdParts[] = trim((string) $u);
            }
            if ($ustrdParts === [] && isset($entry->NtryDtls->TxDtls->RmtInf->Ustrd)) {
                $ustrdParts[] = trim((string) $entry->NtryDtls->TxDtls->RmtInf->Ustrd);
            }
            $message = $ustrdParts !== [] ? implode(' ', array_filter($ustrdParts)) : null;

            $strdRef = trim((string) ($ns
                ? ($entry->xpath('.//c:RmtInf/c:Strd/c:CdtrRefInf/c:Ref')[0] ?? $entry->xpath('.//c:Refs/c:EndToEndId')[0] ?? '')
                : ''));

            $vs = null;
            if ($strdRef !== '' && preg_match('/^(?:VS[:\s]*)?(\d{1,10})$/i', $strdRef, $m)) {
                $vs = $m[1];
            }
            $vs ??= self::extractVariableSymbolFromText($strdRef) ?? self::extractVariableSymbolFromText($message);

            $counterName = trim((string) ($ns
                ? ($entry->xpath('.//c:RltPties/c:Dbtr/c:Nm')[0] ?? $entry->xpath('.//c:RltPties/c:Dbtr/c:Pty/c:Nm')[0] ?? '')
                : ''));
            $counterIban = trim((string) ($ns
                ? ($entry->xpath('.//c:RltPties/c:DbtrAcct/c:Id/c:IBAN')[0] ?? '')
                : ''));

            $externalId = $ref !== ''
                ? $ref
                : substr(hash('sha256', implode('|', [$bookingDate, $direction, $amountMinor, $currencyCode, $vs, $message, $idx])), 0, 40);

            $rows[] = [
                'external_id' => $externalId,
                'source' => 'camt053',
                'booking_date' => $bookingDate,
                'direction' => $direction,
                'amount' => $amountMinor,
                'currency_code' => $currencyCode,
                'variable_symbol' => $this->cleanDigits($vs, 10),
                'constant_symbol' => null,
                'specific_symbol' => null,
                'counter_account' => $counterIban !== '' ? $counterIban : null,
                'counter_iban' => $counterIban !== '' ? $counterIban : null,
                'counter_name' => $counterName !== '' ? $counterName : null,
                'message' => $message,
            ];
        }

        return $rows;
    }

    /**
     * Parse Czech ABO / GPC fixed-width bank statement (.gpc).
     *
     * Standard 075 transaction line layout (1-based positions):
     * 1-3: "075"
     * 4-19: own account (16 chars)
     * 20-35: counter account (16 chars: 6 prefix + 10 account)
     * 36-48: transaction identifier (13 digits)
     * 49-60: amount in minor units / haléře (12 digits)
     * 61: accounting code (1=debit, 2=credit, 4=storno debit, 5=storno credit)
     * 62-71: variable symbol (10 digits)
     * 72-81: constant symbol (10 chars, last 4 digits = KS, preceding 4 digits = bank code)
     * 82-91: specific symbol (10 digits)
     * 92-97: value date DDMMYY
     * 98-117: abbreviated counterparty name / note (20 chars)
     * 123-128: booking date DDMMYY
     *
     * @return list<array<string, mixed>>
     */
    private function parseGpc(string $content, ?string $defaultCurrencyCode): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $rows = [];
        $lastIndex = -1;

        foreach ($lines as $idx => $line) {
            if (strlen($line) < 97) {
                if (str_starts_with($line, '078') || str_starts_with($line, '079')) {
                    if ($lastIndex >= 0) {
                        $extra = trim(substr($line, 3));
                        if ($extra !== '') {
                            $rows[$lastIndex]['message'] = trim(($rows[$lastIndex]['message'] ?? '').' '.$extra);
                        }
                    }
                }

                continue;
            }

            $recordType = substr($line, 0, 3);

            if ($recordType === '078' || $recordType === '079') {
                if ($lastIndex >= 0) {
                    $extra = trim(substr($line, 3));
                    if ($extra !== '') {
                        $rows[$lastIndex]['message'] = trim(($rows[$lastIndex]['message'] ?? '').' '.$extra);
                    }
                }

                continue;
            }

            if ($recordType !== '075') {
                continue;
            }

            $counterRaw = substr($line, 19, 16);
            $counterPrefix = ltrim(substr($counterRaw, 0, 6), '0');
            $counterNum = ltrim(substr($counterRaw, 6, 10), '0');

            $txId = trim(substr($line, 35, 13));
            $amountMinor = (int) substr($line, 48, 12);
            if ($amountMinor <= 0) {
                continue;
            }

            $code = substr($line, 60, 1);
            $direction = in_array($code, ['2', '4'], true) ? 'credit' : 'debit';

            $vsRaw = ltrim(trim(substr($line, 61, 10)), '0');
            $ksBlock = substr($line, 71, 10);
            $bankCode = trim(substr($ksBlock, 2, 4));
            $ksRaw = ltrim(trim(substr($ksBlock, 6, 4)), '0');
            $ssRaw = ltrim(trim(substr($line, 81, 10)), '0');

            $valDateRaw = substr($line, 91, 6);
            $bookDateRaw = strlen($line) >= 128 ? substr($line, 122, 6) : $valDateRaw;
            $bookingDate = $this->parseGpcDate(trim($bookDateRaw) !== '' ? $bookDateRaw : $valDateRaw);

            $shortName = trim(substr($line, 97, 20));
            $counterAccount = null;
            if ($counterNum !== '') {
                $counterAccount = ($counterPrefix !== '' ? $counterPrefix.'-' : '').$counterNum;
                if ($bankCode !== '' && $bankCode !== '0000') {
                    $counterAccount .= '/'.$bankCode;
                }
            }

            $externalId = $txId !== '' && ltrim($txId, '0') !== ''
                ? 'gpc-'.$txId
                : 'gpc-'.substr(hash('sha256', $line.'|'.$idx), 0, 36);

            $rows[] = [
                'external_id' => $externalId,
                'source' => 'abo_gpc',
                'booking_date' => $bookingDate,
                'direction' => $direction,
                'amount' => $amountMinor,
                'currency_code' => $defaultCurrencyCode ?: 'CZK',
                'variable_symbol' => $vsRaw !== '' ? $vsRaw : null,
                'constant_symbol' => $ksRaw !== '' ? str_pad($ksRaw, 4, '0', STR_PAD_LEFT) : null,
                'specific_symbol' => $ssRaw !== '' ? $ssRaw : null,
                'counter_account' => $counterAccount,
                'counter_iban' => null,
                'counter_name' => $shortName !== '' ? $shortName : null,
                'message' => $shortName !== '' ? $shortName : null,
            ];
            $lastIndex = count($rows) - 1;
        }

        return $rows;
    }

    /**
     * Parse CSV bank statements (Fio, AirBank, ČS, KB, ČSOB, Revolut, or generic).
     *
     * @return list<array<string, mixed>>
     */
    private function parseCsv(string $content, ?string $defaultCurrencyCode): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        if ($lines === []) {
            return [];
        }

        $headerLineIndex = null;
        $delimiter = ';';
        $headerMap = [];

        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }

            $candidateDelimiter = substr_count($line, ';') >= substr_count($line, ',') ? ';' : ',';
            $cols = str_getcsv($line, $candidateDelimiter, '"', '');
            $mapped = $this->mapCsvHeaders($cols);

            if (isset($mapped['amount']) && isset($mapped['date'])) {
                $headerLineIndex = $idx;
                $delimiter = $candidateDelimiter;
                $headerMap = $mapped;
                break;
            }
        }

        if ($headerLineIndex === null) {
            return [];
        }

        $rows = [];

        foreach (array_slice($lines, $headerLineIndex + 1) as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }

            $cols = str_getcsv($line, $delimiter, '"', '');
            if (count($cols) < 2) {
                continue;
            }

            $rawAmount = trim((string) ($cols[$headerMap['amount']] ?? ''));
            if ($rawAmount === '') {
                continue;
            }

            $parsedAmount = $this->parseDecimalAmount($rawAmount);
            if ($parsedAmount === null || abs($parsedAmount) < 0.005) {
                continue;
            }

            $direction = $parsedAmount < 0 ? 'debit' : 'credit';
            if (isset($headerMap['direction'])) {
                $dirVal = mb_strtolower(trim((string) ($cols[$headerMap['direction']] ?? '')));
                if (in_array($dirVal, ['debet', 'debit', 'odchozí', 'výdaj', 'out', 'd'], true)) {
                    $direction = 'debit';
                } elseif (in_array($dirVal, ['kredit', 'credit', 'příchozí', 'příjem', 'in', 'c'], true)) {
                    $direction = 'credit';
                }
            }

            $amountMinor = (int) round(abs($parsedAmount) * 100);
            $bookingDate = $this->normalizeDate(trim((string) ($cols[$headerMap['date']] ?? '')));

            $currencyCode = isset($headerMap['currency'])
                ? strtoupper(trim((string) ($cols[$headerMap['currency']] ?? '')))
                : '';
            $currencyCode = $currencyCode !== '' ? $currencyCode : $defaultCurrencyCode;

            $message = isset($headerMap['message']) ? trim((string) ($cols[$headerMap['message']] ?? '')) : '';
            if (isset($headerMap['note'])) {
                $note = trim((string) ($cols[$headerMap['note']] ?? ''));
                if ($note !== '' && $note !== $message) {
                    $message = trim($message.' '.$note);
                }
            }

            $vs = isset($headerMap['vs']) ? $this->cleanDigits($cols[$headerMap['vs']] ?? null, 10) : null;
            $vs ??= self::extractVariableSymbolFromText($message);

            $ks = isset($headerMap['ks']) ? $this->cleanDigits($cols[$headerMap['ks']] ?? null, 4) : null;
            $ss = isset($headerMap['ss']) ? $this->cleanDigits($cols[$headerMap['ss']] ?? null, 10) : null;

            $counterAccount = isset($headerMap['counter_account'])
                ? trim((string) ($cols[$headerMap['counter_account']] ?? ''))
                : '';
            $bankCode = isset($headerMap['bank_code'])
                ? trim((string) ($cols[$headerMap['bank_code']] ?? ''))
                : '';
            if ($counterAccount !== '' && $bankCode !== '' && ! str_contains($counterAccount, '/')) {
                $counterAccount .= '/'.$bankCode;
            }

            $counterName = isset($headerMap['counter_name'])
                ? trim((string) ($cols[$headerMap['counter_name']] ?? ''))
                : '';

            $extId = isset($headerMap['id']) ? trim((string) ($cols[$headerMap['id']] ?? '')) : '';
            if ($extId === '') {
                $extId = 'csv-'.substr(hash('sha256', implode('|', [
                    $bookingDate,
                    $direction,
                    $amountMinor,
                    $currencyCode,
                    $vs,
                    $counterAccount,
                    $message,
                    $idx,
                ])), 0, 36);
            }

            $rows[] = [
                'external_id' => $extId,
                'source' => 'csv',
                'booking_date' => $bookingDate,
                'direction' => $direction,
                'amount' => $amountMinor,
                'currency_code' => $currencyCode ?: null,
                'variable_symbol' => $vs,
                'constant_symbol' => $ks,
                'specific_symbol' => $ss,
                'counter_account' => $counterAccount !== '' ? $counterAccount : null,
                'counter_iban' => str_starts_with(strtoupper($counterAccount), 'CZ') || preg_match('/^[A-Z]{2}\d{2}/i', $counterAccount)
                    ? strtoupper(str_replace(' ', '', $counterAccount))
                    : null,
                'counter_name' => $counterName !== '' ? $counterName : null,
                'message' => $message !== '' ? $message : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, string|null>  $headers
     * @return array<string, int>
     */
    private function mapCsvHeaders(array $headers): array
    {
        $map = [];

        $aliases = [
            'id' => ['id pohybu', 'id transakce', 'id operace', 'transaction id', 'id', 'reference id'],
            'date' => ['datum', 'datum provedení', 'datum zaúčtování', 'datum odepsání', 'date', 'completed date', 'started date', 'booking date', 'valuta'],
            'amount' => ['objem', 'částka', 'castka', 'částka v měně účtu', 'amount', 'zaúčtovaná částka'],
            'currency' => ['měna', 'mena', 'měna účtu', 'currency'],
            'vs' => ['vs', 'variabilní symbol', 'variabilni symbol', 'variable symbol'],
            'ks' => ['ks', 'konstantní symbol', 'konstantni symbol', 'constant symbol'],
            'ss' => ['ss', 'specifický symbol', 'specificky symbol', 'specific symbol'],
            'counter_account' => ['protiúčet', 'protiucet', 'číslo protiúčtu', 'counter account', 'iban'],
            'bank_code' => ['kód banky', 'kod banky', 'kód banky protiúčtu', 'bank code'],
            'counter_name' => ['název protiúčtu', 'nazev protiuctu', 'název účtu příjemce', 'counterparty', 'name', 'beneficiary'],
            'message' => ['zpráva pro příjemce', 'zprava pro prijemce', 'zpráva', 'popis', 'reference', 'description', 'message'],
            'note' => ['poznámka', 'poznamka', 'uživatelská identifikace', 'komentář', 'note'],
            'direction' => ['směr', 'smer', 'typ směru', 'direction', 'credit/debit'],
        ];

        foreach ($headers as $index => $rawHeader) {
            $normalized = mb_strtolower(trim((string) preg_replace('/^[\xEF\xBB\xBF"\']+/', '', (string) $rawHeader)));
            foreach ($aliases as $key => $names) {
                if (! isset($map[$key]) && in_array($normalized, $names, true)) {
                    $map[$key] = $index;
                }
            }
        }

        return $map;
    }

    private function parseDecimalAmount(string $raw): ?float
    {
        // Remove spaces and non-breaking spaces (e.g. "1 250,50" or "+1\u00A0000.00")
        $cleaned = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $raw) ?? '';
        // Strip trailing currency symbols if embedded
        $cleaned = preg_replace('/[^\d,\.\-\+]/', '', $cleaned) ?? '';

        if ($cleaned === '' || $cleaned === '-' || $cleaned === '+') {
            return null;
        }

        // Handle both "1.234,56" and "1,234.56" and "1234,56"
        $lastComma = strrpos($cleaned, ',');
        $lastDot = strrpos($cleaned, '.');

        if ($lastComma !== false && $lastDot !== false) {
            if ($lastComma > $lastDot) {
                $cleaned = str_replace('.', '', $cleaned);
                $cleaned = str_replace(',', '.', $cleaned);
            } else {
                $cleaned = str_replace(',', '', $cleaned);
            }
        } elseif ($lastComma !== false) {
            $cleaned = str_replace(',', '.', $cleaned);
        }

        return is_numeric($cleaned) ? (float) $cleaned : null;
    }

    private function normalizeDate(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return now()->format('Y-m-d');
        }

        // Czech DD.MM.YYYY or D.M.YYYY
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})/', $trimmed, $m)) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        }

        try {
            return Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable) {
            return now()->format('Y-m-d');
        }
    }

    private function parseGpcDate(string $ddmmyy): string
    {
        if (preg_match('/^(\d{2})(\d{2})(\d{2})$/', trim($ddmmyy), $m)) {
            $year = 2000 + (int) $m[3];

            return sprintf('%04d-%02d-%02d', $year, (int) $m[2], (int) $m[1]);
        }

        return now()->format('Y-m-d');
    }

    private function cleanDigits(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $value) ?? '';
        if ($digits === '') {
            return null;
        }

        return substr($digits, 0, $maxLength);
    }
}
