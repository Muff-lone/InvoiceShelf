@php
    $qrService = new \App\Domains\Sales\Support\PaymentQrService();
    $qrPayload = $qrService->generatePayload($invoice);
    $qrImage = $qrPayload ? $qrService->generateQrBase64($qrPayload) : null;
    $bank = method_exists($invoice, 'resolvedBankAccount') ? $invoice->resolvedBankAccount() : [];
    $variableSymbol = !empty($invoice->variable_symbol)
        ? $invoice->variable_symbol
        : preg_replace('/[^0-9]/', '', (string) $invoice->invoice_number);
    $nationalAccount = $bank['formatted_national'] ?? null;
    $vatClause = method_exists($invoice, 'resolvedVatClause') ? $invoice->resolvedVatClause() : null;
    $vatRegime = method_exists($invoice, 'resolvedVatRegime') ? $invoice->resolvedVatRegime() : 'standard_vat';
    $showSpecialVatClause = !empty($vatClause) && !in_array($vatRegime, ['non_vat_payer', 'identified_person_domestic'], true);
    $hasPaymentInfo = !empty($bank['bank_name'])
        || !empty($bank['iban'])
        || !empty($nationalAccount)
        || !empty($invoice->payment_method)
        || !empty($invoice->variable_symbol)
        || !empty($invoice->constant_symbol)
        || !empty($invoice->specific_symbol);
@endphp

@if ($showSpecialVatClause)
<div style="margin-top: 14px; padding-left: 30px; padding-right: 30px; font-size: 11px; font-weight: bold; color: #040405;">
    {{ $vatClause }}
</div>
@endif

@if ($hasPaymentInfo)
<div style="margin-top: 20px; page-break-inside: avoid; clear: both; overflow: hidden; padding-left: 30px; padding-right: 30px;">
    <div style="float: left; width: 60%; font-size: 12px; color: #595959;">
        <div style="font-size: 15px; font-weight: bold; color: #040405; margin-bottom: 8px;">
            @lang('pdf_payment_details')
        </div>

        <div><strong>@lang('pdf_payment_method'):</strong> {{ $invoice->formattedPaymentMethod }}</div>

        @if (!empty($bank['bank_name']))
            <div><strong>@lang('pdf_bank_name'):</strong> {{ $bank['bank_name'] }}</div>
        @endif

        @if (!empty($bank['account_holder']))
            <div><strong>@lang('pdf_account_holder'):</strong> {{ $bank['account_holder'] }}</div>
        @endif

        @if (!empty($nationalAccount))
            <div>
                <strong>@lang('pdf_bank_account_number'):</strong>
                {{ $nationalAccount }}
            </div>
        @endif

        @if (!empty($bank['iban']))
            <div><strong>IBAN:</strong> {{ $bank['iban'] }}</div>
        @endif

        @if (!empty($bank['bic']))
            <div><strong>BIC / SWIFT:</strong> {{ $bank['bic'] }}</div>
        @endif

        @if (!empty($variableSymbol))
            <div><strong>@lang('pdf_variable_symbol'):</strong> {{ $variableSymbol }}</div>
        @endif

        @if (!empty($invoice->constant_symbol))
            <div><strong>@lang('pdf_constant_symbol'):</strong> {{ $invoice->constant_symbol }}</div>
        @endif

        @if (!empty($invoice->specific_symbol))
            <div><strong>@lang('pdf_specific_symbol'):</strong> {{ $invoice->specific_symbol }}</div>
        @endif
    </div>

    @if ($qrImage)
    <div style="float: right; width: 35%; text-align: right;">
        <img src="{{ $qrImage }}" style="width: 110px; height: 110px; margin-top: 5px;" alt="@lang('pdf_qr_payment')">
        <div style="font-size: 9px; color: #888; margin-top: 3px;">@lang('pdf_qr_payment')</div>
    </div>
    @endif

    <div style="clear: both;"></div>
</div>
@endif
