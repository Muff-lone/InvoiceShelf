<?php

namespace App\Domains\Sales\Support;

use App\Domains\Sales\Models\Invoice;
use App\Support\CzechIban;
use Carbon\Carbon;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Str;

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
                'eccLevel' => strlen($payload) <= 250 ? EccLevel::M : EccLevel::L,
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

    public function qrLabel(?string $payload): string
    {
        if ($payload && str_contains($payload, '*X-INV:')) {
            return 'QR Platba+F';
        }

        if ($payload && str_starts_with($payload, "BCD\n")) {
            return 'SEPA QR';
        }

        return __('pdf_qr_payment');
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

        if (! empty($invoice->due_date)) {
            $payload .= '*DT:'.Carbon::parse($invoice->due_date)->format('Ymd');
        }

        $rawRecipient = (string) ($bank['account_holder'] ?: ($invoice->company?->name ?: ''));
        $recipient = trim((string) preg_replace('/[\*\r\n]+/', ' ', Str::ascii($rawRecipient)));
        if ($recipient !== '') {
            $payload .= '*RN:'.mb_substr($recipient, 0, 35);
        }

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

        $invExtension = $this->buildQrInvoiceExtension($invoice, $currencyCode, $acc, $vs);
        if ($invExtension !== '') {
            $payload .= '*X-INV:'.$invExtension;
        }

        return $payload;
    }

    /**
     * Build the Czech QR Faktura (ČBA SID*1.0) extension embedded inside SPAYD X-INV.
     */
    private function buildQrInvoiceExtension(Invoice $invoice, string $currencyCode, string $acc, string $vs): string
    {
        $sanitize = static function (?string $value, int $maxLength): string {
            if ($value === null || $value === '') {
                return '';
            }

            $clean = trim((string) preg_replace('/[\*\r\n]+/', ' ', $value));

            return $clean !== '' ? mb_substr($clean, 0, $maxLength) : '';
        };

        $invoiceNumber = $sanitize($invoice->invoice_number, 40);
        if ($invoiceNumber === '' || empty($invoice->invoice_date)) {
            return '';
        }

        $requiresDuZp = method_exists($invoice, 'requiresTaxableSupplyDate')
            ? $invoice->requiresTaxableSupplyDate()
            : ($invoice->company?->isVatPayer() ?? true);

        $docType = $invoice->isCreditNote() ? '2' : ($requiresDuZp ? '9' : '0');
        $total = number_format($invoice->total / 100, 2, '.', '');

        $parts = [
            'SID',
            '1.0',
            'ID:'.$invoiceNumber,
            'DD:'.Carbon::parse($invoice->invoice_date)->format('Ymd'),
            'AM:'.$total,
            'CC:'.$currencyCode,
            'TD:'.$docType,
            'SA:0',
        ];

        $orderRef = $sanitize($invoice->reference_number, 20);
        if ($orderRef !== '') {
            $parts[] = 'ON:'.$orderRef;
        }

        if ($vs !== '') {
            $parts[] = 'VS:'.$vs;
        }

        if (method_exists($invoice, 'shouldDisplaySupplierVatId') && $invoice->shouldDisplaySupplierVatId()) {
            $supplierVat = $sanitize($invoice->company?->vat_id, 14);
            if ($supplierVat !== '') {
                $parts[] = 'VII:'.$supplierVat;
            }
        }

        $supplierIco = $this->extractDigits($invoice->company?->ico ?: $invoice->company?->tax_id, 8);
        if ($supplierIco !== '') {
            $parts[] = 'INI:'.$supplierIco;
        }

        $customerVat = $sanitize($invoice->customer?->tax_id, 14);
        if ($customerVat !== '') {
            $parts[] = 'VIR:'.$customerVat;
        }

        $customerIco = $this->extractDigits($invoice->customer?->ico, 8);
        if ($customerIco !== '') {
            $parts[] = 'INR:'.$customerIco;
        }

        if ($requiresDuZp) {
            $duzpSource = $invoice->taxable_supply_date ?: $invoice->invoice_date;
            if (! empty($duzpSource)) {
                $duzp = Carbon::parse($duzpSource)->format('Ymd');
                $parts[] = 'DUZP:'.$duzp;
                $parts[] = 'DPPD:'.$duzp;
            }
        }

        if (! empty($invoice->due_date)) {
            $parts[] = 'DT:'.Carbon::parse($invoice->due_date)->format('Ymd');
        }

        if (! $requiresDuZp || (int) $invoice->tax === 0) {
            $parts[] = 'NTB:'.$total;
        } else {
            $netMinor = $invoice->tax_included
                ? ((int) $invoice->total - (int) $invoice->tax)
                : ((int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0));
            $parts[] = 'TB0:'.number_format($netMinor / 100, 2, '.', '');
            $parts[] = 'T0:'.number_format(((int) $invoice->tax) / 100, 2, '.', '');
        }

        $rate = (float) ($invoice->exchange_rate ?? 1);
        if ($rate > 0 && abs($rate - 1.0) > 0.000001) {
            $parts[] = 'FX:'.rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
            $parts[] = 'FXA:1';
        }

        $parts[] = 'ACC:'.$acc;
        $parts[] = 'X-SW:InvoiceShelf';

        $sid = implode('*', $parts);
        $sid = str_replace(['\r', '\n'], '', $sid);

        return str_replace(['%', '*', ' '], ['%25', '%2A', '%20'], $sid);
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
