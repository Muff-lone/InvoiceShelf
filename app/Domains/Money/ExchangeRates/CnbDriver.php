<?php

namespace App\Domains\Money\ExchangeRates;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Official Czech National Bank (Česká národní banka — ČNB) daily exchange rate
 * driver. Requires no API key and supports historical lookups by DUZP date as
 * required by § 4 odst. 8 of the Czech VAT Act (č. 235/2004 Sb.).
 */
class CnbDriver extends ExchangeRateDriver
{
    private const ENDPOINT = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt';

    public function getExchangeRate(string $baseCurrency, string $targetCurrency): array
    {
        $base = strtoupper(trim($baseCurrency));
        $target = strtoupper(trim($targetCurrency));

        if ($base === $target) {
            return [1.0];
        }

        $rates = $this->fetchCzkRates($this->config['date'] ?? null);
        $rates['CZK'] = 1.0;

        if (! isset($rates[$base]) || ! isset($rates[$target]) || $rates[$target] <= 0) {
            throw new ExchangeRateException('cnb_currency_not_supported', "Currency pair {$base}/{$target} is not listed by ČNB.");
        }

        // $rates[$code] = value of 1 unit of $code in CZK.
        // Therefore 1 unit of $base in $target = $rates[$base] / $rates[$target].
        $rate = round($rates[$base] / $rates[$target], 6);

        return [$rate];
    }

    public function getSupportedCurrencies(): array
    {
        $rates = $this->fetchCzkRates();
        $codes = array_keys($rates);
        if (! in_array('CZK', $codes, true)) {
            array_unshift($codes, 'CZK');
        }

        return $codes;
    }

    public function validateConnection(): array
    {
        return $this->getExchangeRate('EUR', 'CZK');
    }

    /**
     * @return array<string, float> Map of ISO currency code => CZK per 1 unit
     */
    private function fetchCzkRates(?string $date = null): array
    {
        $query = [];

        if (! empty($date)) {
            try {
                $query['date'] = Carbon::parse($date)->format('d.m.Y');
            } catch (\Throwable) {
                // Ignore unparseable date and use latest published ČNB list
            }
        }

        try {
            $response = Http::timeout(4)->get(self::ENDPOINT, $query);
        } catch (\Throwable $e) {
            throw new ExchangeRateException('cnb_unreachable', $e->getMessage());
        }

        if (! $response->successful()) {
            throw new ExchangeRateException('cnb_http_error', 'ČNB exchange rate endpoint returned HTTP '.$response->status());
        }

        return self::parseDailyText($response->body());
    }

    /**
     * Parse ČNB `denni_kurz.txt` format:
     * Line 1: "27.10.2026 #208"
     * Line 2: "země|měna|množství|kód|kurz"
     * Line 3+: "EMU|euro|1|EUR|25,150"
     *
     * @return array<string, float>
     */
    public static function parseDailyText(string $body): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($body)) ?: [];
        $rates = [];

        foreach (array_slice($lines, 2) as $line) {
            $parts = explode('|', trim($line));
            if (count($parts) < 5) {
                continue;
            }

            $amount = (float) str_replace(',', '.', $parts[2]);
            $code = strtoupper(trim($parts[3]));
            $rate = (float) str_replace(',', '.', $parts[4]);

            if ($code !== '' && $amount > 0 && $rate > 0) {
                $rates[$code] = $rate / $amount;
            }
        }

        if ($rates === []) {
            throw new ExchangeRateException('cnb_invalid_response', 'Unable to parse ČNB daily exchange rates.');
        }

        return $rates;
    }
}
