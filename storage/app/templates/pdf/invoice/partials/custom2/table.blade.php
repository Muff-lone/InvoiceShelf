@php
    $currency = $invoice->currency ?: ($invoice->customer?->currency ?: null);
    $vatRegime = method_exists($invoice, 'resolvedVatRegime')
        ? $invoice->resolvedVatRegime()
        : (($invoice->company?->isVatPayer() ?? true) ? 'standard_vat' : 'non_vat_payer');
    $vatClause = method_exists($invoice, 'resolvedVatClause') ? $invoice->resolvedVatClause() : null;
    $isNonVatDocument = in_array($vatRegime, ['non_vat_payer', 'identified_person_domestic'], true) && (int) ($invoice->tax ?? 0) === 0;
    $homeCurrencyId = class_exists('\App\Domains\Accounts\Models\CompanySetting')
        ? \App\Domains\Accounts\Models\CompanySetting::getSetting('currency', $invoice->company_id)
        : null;
    $homeCurrency = ($homeCurrencyId && class_exists('\App\Domains\Money\Models\Currency'))
        ? \App\Domains\Money\Models\Currency::find($homeCurrencyId)
        : null;
    $isForeignCurrency = $currency && $homeCurrency && (int) $currency->id !== (int) $homeCurrency->id && (float) ($invoice->exchange_rate ?? 0) > 0;
@endphp
<div class="items-table-inset">
    <table width="100%" class="items-table" cellspacing="0" cellpadding="0" border="0">
        <thead>
            <tr class="item-table-heading-row">
                <th class="item-table-heading text-left">Položka</th>
                @if(!empty($customFields))
                    @foreach($customFields as $field)
                        <th class="item-table-heading text-right">{{ $field->label }}</th>
                    @endforeach
                @endif
                @unless($isNonVatDocument)
                    <th width="12%" class="item-table-heading text-right">DPH</th>
                @endunless
                <th width="14%" class="item-table-heading text-right">Množství</th>
                <th width="18%" class="item-table-heading text-right">CENA ZA MJ</th>
                @if($invoice->discount_per_item === 'YES')
                    <th width="12%" class="item-table-heading text-right">@lang('pdf_discount_label')</th>
                @endif
                <th width="22%" class="item-table-heading text-right col-total-heading">
                    {{ $isNonVatDocument ? 'CELKEM' : ($invoice->tax_included ? 'CELKEM S DPH' : 'CELKEM BEZ DPH') }}
                </th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->items as $item)
                @php
                    $taxPercent = null;
                    if ($item->taxes && $item->taxes->isNotEmpty()) {
                        $taxPercent = $item->taxes->first()->percent;
                    } elseif ($invoice->taxes && $invoice->taxes->isNotEmpty()) {
                        $taxPercent = $invoice->taxes->first()->percent;
                    }
                    $lineNet = $invoice->tax_included
                        ? (int) $item->total
                        : (int) round($item->price * $item->quantity) - (int) ($item->discount_val ?? 0);
                @endphp
                <tr class="item-row">
                    <td class="item-cell text-left" style="vertical-align: top;">
                        <span class="item-name">{{ $item->name }}</span>
                        @if ($item->description)
                            <span class="item-description">{!! nl2br(htmlspecialchars($item->description)) !!}</span>
                        @endif
                    </td>
                    @if(!empty($customFields))
                        @foreach($customFields as $field)
                            <td class="item-cell text-right" style="vertical-align: top;">
                                {{ method_exists($item, 'getFormattedCustomFieldValueBySlug') ? $item->getFormattedCustomFieldValueBySlug($field->slug) : '' }}
                            </td>
                        @endforeach
                    @endif
                    @unless($isNonVatDocument)
                        <td class="item-cell text-right" style="vertical-align: top;">
                            {{ $taxPercent !== null ? $taxPercent . ' %' : '0 %' }}
                        </td>
                    @endunless
                    <td class="item-cell text-right" style="vertical-align: top;">
                        {{ $item->quantity }} @if($item->unit_name){{ $item->unit_name }}@endif
                    </td>
                    <td class="item-cell text-right" style="vertical-align: top;">
                        {!! format_money_pdf($item->price, $currency) !!}
                    </td>
                    @if($invoice->discount_per_item === 'YES')
                        <td class="item-cell text-right" style="vertical-align: top;">
                            @if($item->discount_type === 'fixed')
                                {!! format_money_pdf($item->discount_val, $currency) !!}
                            @endif
                            @if($item->discount_type === 'percentage')
                                {{$item->discount}}%
                            @endif
                        </td>
                    @endif
                    <td class="item-cell text-right item-cell-total" style="vertical-align: top;">
                        {!! format_money_pdf($lineNet, $currency) !!}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@php
    $qrImage = null;
    if (class_exists('\App\Domains\Sales\Support\PaymentQrService')) {
        try {
            $qrService = new \App\Domains\Sales\Support\PaymentQrService();
            $qrPayload = $qrService->generatePayload($invoice);
            $qrImage = $qrPayload ? $qrService->generateQrBase64($qrPayload) : null;
        } catch (\Throwable $e) {}
    }

    $taxRows = [];
    if (!$isNonVatDocument) {
        $docDiscountVal = ($invoice->discount_per_item ?? 'NO') === 'NO' ? (int) ($invoice->discount_val ?? 0) : 0;
        $rawItemsNetSum = 0;
        foreach ($invoice->items as $it) {
            $rawItemsNetSum += (int) round($it->price * $it->quantity) - (int) ($it->discount_val ?? 0);
        }

        if (($invoice->tax_per_item ?? '') === 'YES' && !empty($invoice->items)) {
            foreach ($invoice->items as $item) {
                $itemTax = ($item->taxes && $item->taxes->isNotEmpty()) ? $item->taxes->first() : null;
                $rateKey = $itemTax ? (string) $itemTax->percent : '0';
                $rateLabel = $itemTax ? $itemTax->percent . ' %' : '0 %';
                if (!isset($taxRows[$rateKey])) {
                    $taxRows[$rateKey] = [
                        'rate' => $rateLabel,
                        'base' => 0,
                        'tax' => 0,
                    ];
                }
                $lineGrossOrNet = (int) round($item->price * $item->quantity) - (int) ($item->discount_val ?? 0);
                if ($docDiscountVal > 0 && $rawItemsNetSum > 0) {
                    $share = (int) round($docDiscountVal * ($lineGrossOrNet / $rawItemsNetSum));
                    $lineGrossOrNet -= $share;
                }
                $lineTaxAmt = $itemTax ? (int) $itemTax->amount : 0;
                $taxRows[$rateKey]['base'] += $invoice->tax_included ? ($lineGrossOrNet - $lineTaxAmt) : $lineGrossOrNet;
                $taxRows[$rateKey]['tax'] += $lineTaxAmt;
            }
        } elseif (!empty($invoice->taxes) && $invoice->taxes->isNotEmpty()) {
            $netSubtotal = (int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0);
            if ($invoice->tax_included) {
                $netSubtotal -= (int) $invoice->tax;
            }
            foreach ($invoice->taxes as $tax) {
                $rateKey = (string) $tax->percent;
                $taxRows[$rateKey] = [
                    'rate' => $tax->percent . ' %',
                    'base' => $netSubtotal,
                    'tax' => (int) $tax->amount,
                ];
            }
        } else {
            $taxRows['0'] = [
                'rate' => '0 %',
                'base' => (int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0),
                'tax' => 0,
            ];
        }
    }

    $creditedTotal = (method_exists($invoice, 'relationLoaded') && $invoice->relationLoaded('creditNotes')) ? -(int) $invoice->creditNotes->sum('total') : 0;
    $amountPaid = (int) ($invoice->total ?? 0) - (int) ($invoice->due_amount ?? 0) - $creditedTotal;
    $showSpecialVatClause = !empty($vatClause) && !in_array($vatRegime, ['non_vat_payer', 'identified_person_domestic'], true);
@endphp

@if ($showSpecialVatClause)
    <div style="padding: 12px 35px 0 35px; font-size: 12px; font-weight: bold; color: #111111;">
        {{ $vatClause }}
    </div>
@endif

<div class="bottom-section">
    <table width="100%" cellspacing="0" cellpadding="0" style="margin-top: 30px;">
        <tr>
            <td width="45%" valign="top" style="padding-left: 35px; padding-right: 20px;">
                @if ($qrImage)
                    <div class="qr-code-box">
                        <img src="{{ $qrImage }}" style="width: 120px; height: 120px; display: block; margin: 0 auto;" alt="@lang('pdf_qr_payment')">
                        <div class="qr-code-label">@lang('pdf_qr_payment')</div>
                    </div>
                @endif

                @if (!empty($notes))
                    <div class="notes-container">
                        <div class="notes-label">@lang('pdf_notes')</div>
                        <div class="notes-body">{!! $notes !!}</div>
                    </div>
                @endif
            </td>

            <td width="55%" valign="top" style="padding-right: 35px; padding-left: 10px;">
                @if (($invoice->discount_per_item ?? 'NO') === 'NO' && (int) ($invoice->discount_val ?? 0) > 0)
                    <div style="text-align: right; font-size: 12px; color: #5E5E5E; padding-right: 10px; margin-bottom: 6px;">
                        @lang('pdf_discount_label')
                        @if($invoice->discount_type === 'percentage') ({{ $invoice->discount }}%) @endif:
                        -{!! format_money_pdf($invoice->discount_val, $currency) !!}
                    </div>
                @endif

                @if (!$isNonVatDocument && !empty($taxRows))
                    <table width="100%" cellspacing="0" cellpadding="0" class="tax-summary-table">
                        <thead>
                            <tr class="tax-head-row">
                                <th class="tax-head text-left">SAZBA</th>
                                <th class="tax-head text-right">ZÁKLAD</th>
                                <th class="tax-head text-right">DPH</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($taxRows as $row)
                                <tr class="tax-data-row">
                                    <td class="tax-cell text-left">{{ $row['rate'] }}</td>
                                    <td class="tax-cell text-right">{!! format_money_pdf($row['base'], $currency) !!}</td>
                                    <td class="tax-cell text-right">{!! format_money_pdf($row['tax'], $currency) !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                <div class="tax-accent-line"></div>

                <div class="grand-total-amount">
                    {!! format_money_pdf($invoice->total, $currency) !!}
                </div>

                @if ($isForeignCurrency && abs((int) ($invoice->tax ?? 0)) > 0 && class_exists('\App\Support\MoneyConversion'))
                    @php
                        $netBaseMinor = $invoice->tax_included
                            ? ((int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0) - (int) $invoice->tax)
                            : ((int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0));
                        $baseNetMinor = \App\Support\MoneyConversion::toBaseMinor($netBaseMinor, (float) $invoice->exchange_rate);
                        $baseTaxMinor = (int) ($invoice->base_tax ?: \App\Support\MoneyConversion::toBaseMinor((int) $invoice->tax, (float) $invoice->exchange_rate));
                    @endphp
                    <div style="text-align: right; font-size: 11px; color: #5E5E5E; margin-top: 6px; padding-right: 10px;">
                        <div>@lang('pdf_exchange_rate_label'): 1 {{ $currency->code }} = {{ rtrim(rtrim(number_format((float) $invoice->exchange_rate, 4, ',', ' '), '0'), ',') }} {{ $homeCurrency->code }}</div>
                        <div>
                            @lang('pdf_tax_base_in_home_currency', ['currency' => $homeCurrency->code]): {!! format_money_pdf($baseNetMinor, $homeCurrency) !!}
                            &nbsp;|&nbsp;
                            @lang('pdf_tax_in_home_currency', ['currency' => $homeCurrency->code]): {!! format_money_pdf($baseTaxMinor, $homeCurrency) !!}
                        </div>
                    </div>
                @endif

                @if($creditedTotal > 0 || $amountPaid > 0)
                    <div class="payment-summary-block">
                        @if($amountPaid > 0)
                            <div>@lang('pdf_amount_paid'): {!! format_money_pdf($amountPaid, $currency) !!}</div>
                        @endif
                        @if($creditedTotal > 0)
                            <div>@lang('pdf_amount_credited'): {!! format_money_pdf($creditedTotal, $currency) !!}</div>
                        @endif
                        <div class="amount-due-line">
                            @lang('pdf_amount_due'): {!! format_money_pdf($invoice->due_amount, $currency) !!}
                        </div>
                    </div>
                @endif

                <div class="signature-block">
                    <div class="signature-line">
                        Razítko a podpis
                    </div>
                </div>
            </td>
        </tr>
    </table>
</div>
