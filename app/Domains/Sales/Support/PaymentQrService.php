<?php

namespace App\Domains\Sales\Support;

use App\Domains\Sales\Models\Invoice;
use App\Support\CzechIban;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class PaymentQrService
{
    /**
     * Determines the optimal QR code payload (Czech SPAYD 1.0 or SEPA EPC) for
     * the invoice from its immutable bank account snapshot.
     */
    public function generatePayload(Invoice $invoice): ?string
    {
        if (
            $invoice->status === Invoice::STATUS_COMPLETED
            || $invoice->status === 'PAID'
            || $invoice->paid_status === Invoice::STATUS_PAID
            || $invoice->due_amount <= 0
            || (method_exists($invoice, 'isCreditNote') && $invoice->isCreditNote())
            || (! empty($invoice->payment_method) && $invoice->payment_method !== 'bank_transfer')
        ) {
            return null;
        }

        $bank = $invoice->resolvedBankAccount();
        $qrMode = $bank['qr_mode'] ?? 'auto';

        if ($qrMode === 'none') {
            return null;
        }

        $iban = CzechIban::normalize($bank['iban'] ?? null)
            ?? CzechIban::fromCzechAccount(
                $bank['account_number'] ?? null,
                $bank['bank_code'] ?? null,
                $bank['account_prefix'] ?? null,
            );

        if (empty($iban)) {
            return null;
        }

        $bank['iban'] = $iban;
        $currencyCode = strtoupper((string) ($invoice->currency?->code ?? $invoice->customer?->currency?->code ?? ''));

        if ($currencyCode === 'CZK') {
            return $this->generateSpdPayload($invoice, $bank, 'CZK');
        }

        if ($currencyCode === 'EUR') {
            if ($qrMode === 'spayd') {
                return $this->generateSpdPayload($invoice, $bank, 'EUR');
            }

            if ($qrMode === 'epc') {
                return $this->generateEpcPayload($invoice, $bank);
            }

            $customerCountry = strtoupper((string) ($invoice->customer?->billingAddress?->country?->code ?? ''));
            if (in_array($customerCountry, ['CZ', 'SK'], true)) {
                return $this->generateSpdPayload($invoice, $bank, 'EUR');
            }

            if ($customerCountry !== '') {
                return $this->generateEpcPayload($invoice, $bank);
            }

            // Default when customer has no billing country on file: Czech/Slovak IBAN -> SPAYD EUR, foreign IBAN -> SEPA EPC
            if (str_starts_with($iban, 'CZ') || str_starts_with($iban, 'SK')) {
                return $this->generateSpdPayload($invoice, $bank, 'EUR');
            }

            return $this->generateEpcPayload($invoice, $bank);
        }

        return null;
    }

    /**
     * Generate a local Base64 PNG data URI for the QR code payload (100% offline,
     * compatible with both dompdf and Gotenberg).
     */
    public function generateQrBase64(string $payload): ?string
    {
        if (trim($payload) === '') {
            return null;
        }

        try {
            $options = new QROptions([
                'outputType' => QROutputInterface::GDIMAGE_PNG,
                'eccLevel' => EccLevel::M,
                'scale' => 5,
                'quietzoneSize' => 2,
                'outputBase64' => true,
            ]);

            $result = (new QRCode($options))->render($payload);

            if (is_string($result) && str_starts_with($result, 'data:image/')) {
                return $result;
            }

            if (is_string($result) && $result !== '') {
                return 'data:image/png;base64,'.base64_encode($result);
            }
        } catch (\Throwable) {
            // Gracefully degrade if GD fails
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $bank
     */
    private function generateSpdPayload(Invoice $invoice, array $bank, string $currencyCode): string
    {
        $amount = number_format($invoice->due_amount / 100, 2, '.', '');
        $iban = (string) $bank['iban'];
        $bic = strtoupper(str_replace(' ', '', (string) ($bank['bic'] ?? '')));

        $acc = $bic !== '' ? "{$iban}+{$bic}" : $iban;
        $payload = "SPD*1.0*AM:{$amount}*CC:{$currencyCode}*ACC:{$acc}";

        $vs = $this->extractDigits(! empty($invoice->variable_symbol) ? $invoice->variable_symbol : $invoice->invoice_number, 10);
        if ($vs !== '') {
            $payload .= '*X-VS:'.$vs;
        }

        $ks = $this->extractDigits($invoice->constant_symbol, 4);
        if ($ks !== '') {
            $payload .= '*X-KS:'.$ks;
        }

        $ss = $this->extractDigits($invoice->specific_symbol, 10);
        if ($ss !== '') {
            $payload .= '*X-SS:'.$ss;
        }

        $cleanMsg = preg_replace('/[\*\r\n]+/', ' ', 'Faktura '.$invoice->invoice_number) ?? '';
        $payload .= '*MSG:'.mb_substr(trim($cleanMsg), 0, 60);

        return $payload;
    }

    /**
     * SEPA Credit Transfer QR (EPC069-12 v002).
     *
     * @param  array<string, mixed>  $bank
     */
    private function generateEpcPayload(Invoice $invoice, array $bank): string
    {
        $company = $invoice->company;
        $amount = number_format($invoice->due_amount / 100, 2, '.', '');

        $beneficiary = (string) ($bank['account_holder'] ?: ($company?->name ?: 'Beneficiary'));
        $beneficiary = mb_substr(trim((string) preg_replace('/[\r\n]+/', ' ', $beneficiary)), 0, 70);

        $iban = (string) $bank['iban'];
        $bic = strtoupper(str_replace(' ', '', (string) ($bank['bic'] ?? '')));

        $vs = $this->extractDigits(! empty($invoice->variable_symbol) ? $invoice->variable_symbol : $invoice->invoice_number, 10);
        $remittance = $vs !== ''
            ? "VS:{$vs} Invoice {$invoice->invoice_number}"
            : "Invoice {$invoice->invoice_number}";
        $remittance = mb_substr($remittance, 0, 140);

        return implode("\n", [
            'BCD',
            '002',
            '1',
            'SCT',
            $bic,
            $beneficiary,
            $iban,
            'EUR'.$amount,
            '',
            '',
            $remittance,
            '',
        ]);
    }

    private function extractDigits(?string $value, int $maxLength): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $digits = preg_replace('/[^0-9]/', '', $value) ?? '';

        return $digits !== '' ? substr($digits, 0, $maxLength) : '';
    }
}
