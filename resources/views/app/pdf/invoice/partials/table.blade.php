{{-- Inset lives on this div, not on the table: the table sets
     border-collapse: collapse, and padding does not apply to a table in
     that mode. dompdf applies it anyway, Chromium follows the spec. The hr
     and the totals block below carry their own insets already. --}}
@php
    $documentCurrency = $invoice->currency ?: $invoice->customer?->currency;
    $homeCurrencyId = \App\Domains\Accounts\Models\CompanySetting::getSetting('currency', $invoice->company_id);
    $homeCurrency = $homeCurrencyId ? \App\Domains\Money\Models\Currency::find($homeCurrencyId) : null;
    $isForeignCurrency = $documentCurrency && $homeCurrency && (int) $documentCurrency->id !== (int) $homeCurrency->id && (float) ($invoice->exchange_rate ?? 0) > 0;
@endphp
<div class="items-table-inset">
<table width="100%" class="items-table" cellspacing="0" border="0">
    <tr class="item-table-heading-row">
        <th width="2%" class="pr-20 text-right item-table-heading">#</th>
        <th width="40%" class="pl-0 text-left item-table-heading">@lang('pdf_items_label')</th>
        @foreach($customFields as $field)
            <th class="text-right item-table-heading">{{ $field->label }}</th>
        @endforeach
        <th class="pr-20 text-right item-table-heading">@lang('pdf_quantity_label')</th>
        <th class="pr-20 text-right item-table-heading">@lang('pdf_price_label')</th>
        @if($invoice->discount_per_item === 'YES')
        <th class="pl-10 text-right item-table-heading">@lang('pdf_discount_label')</th>
        @endif
        @if($invoice->tax_per_item === 'YES')
        <th class="pl-10 text-right item-table-heading">@lang('pdf_tax_label')</th>
        @endif
        <th class="text-right item-table-heading">@lang('pdf_amount_label')</th>
    </tr>
    @php
        $index = 1
    @endphp
    @foreach ($invoice->items as $item)
        <tr class="item-row">
            <td
                class="pr-20 text-right item-cell"
                style="vertical-align: top;"
            >
                {{$index}}
            </td>
            <td
                class="pl-0 text-left item-cell"
                style="vertical-align: top;"
            >
                <span>{{ $item->name }}</span><br>
                <span class="item-description">{!! nl2br(htmlspecialchars($item->description)) !!}</span>
            </td>
            @foreach($customFields as $field)
                <td class="text-right item-cell" style="vertical-align: top;">
                    {{ $item->getFormattedCustomFieldValueBySlug($field->slug) }}
                </td>
            @endforeach
            <td
                class="pr-20 text-right item-cell"
                style="vertical-align: top;"
            >
                {{$item->quantity}} @if($item->unit_name) {{$item->unit_name}} @endif
            </td>
            <td
                class="pr-20 text-right item-cell"
                style="vertical-align: top;"
            >
                {!! format_money_pdf($item->price, $documentCurrency) !!}
            </td>

            @if($invoice->discount_per_item === 'YES')
                <td
                    class="pl-10 text-right item-cell"
                    style="vertical-align: top;"
                >
                    @if($item->discount_type === 'fixed')
                            {!! format_money_pdf($item->discount_val, $documentCurrency) !!}
                        @endif
                        @if($item->discount_type === 'percentage')
                            {{$item->discount}}%
                        @endif
                </td>
            @endif

            @if($invoice->tax_per_item === 'YES')
                <td
                    class="pl-10 text-right item-cell"
                    style="vertical-align: top;"
                >
                    {!! format_money_pdf($item->tax, $documentCurrency) !!}
                </td>
            @endif

            <td
                class="text-right item-cell"
                style="vertical-align: top;"
            >
                {!! format_money_pdf($item->total, $documentCurrency) !!}
            </td>
        </tr>
        @php
            $index += 1
        @endphp
    @endforeach
</table>
</div>

<hr class="item-cell-table-hr">

<div class="total-display-container">
    <table width="100%" cellspacing="0px" border="0" class="total-display-table @if(count($invoice->items) > 12) page-break @endif">
        <tr>
            <td class="border-0 total-table-attribute-label">@lang('pdf_subtotal')</td>
            <td class="py-2 border-0 item-cell total-table-attribute-value">
                {!! format_money_pdf($invoice->sub_total, $documentCurrency) !!}
            </td>
        </tr>

        @if($invoice->discount > 0)
            @if ($invoice->discount_per_item === 'NO')
                <tr>
                    <td class="border-0 total-table-attribute-label">
                        @if($invoice->discount_type === 'fixed')
                            @lang('pdf_discount_label')
                        @endif
                        @if($invoice->discount_type === 'percentage')
                            @lang('pdf_discount_label') ({{$invoice->discount}}%)
                        @endif
                    </td>
                    <td class="py-2 border-0 item-cell total-table-attribute-value" >
                        {!! format_money_pdf($invoice->discount_val, $documentCurrency) !!}
                    </td>
                </tr>
            @endif
        @endif

        @if ($invoice->tax_included)
        <tr>
            <td class="border-0 total-table-attribute-label">
                @lang('pdf_net_total')
            </td>
            <td class="py-2 border-0 item-cell total-table-attribute-value">
                {!! format_money_pdf($invoice->sub_total - ($invoice->discount_val ?? 0) - $invoice->tax, $documentCurrency) !!}
            </td>
        </tr>
        @endif

        @if ($invoice->tax_per_item === 'YES')
            @foreach ($taxes as $tax)
                <tr>
                    <td class="border-0 total-table-attribute-label">
                        @if($tax->calculation_type === 'fixed')
                            {{$tax->name }} ({!! format_money_pdf($tax->fixed_amount, $documentCurrency) !!})
                        @else
                            {{$tax->name.' ('.$tax->percent.'%)'}}
                        @endif
                    </td>
                    <td class="py-2 border-0 item-cell total-table-attribute-value">
                        {!! format_money_pdf($tax->amount, $documentCurrency) !!}
                    </td>
                </tr>
            @endforeach
        @else
            @foreach ($invoice->taxes as $tax)
                <tr>
                    <td class="border-0 total-table-attribute-label">
                        @if($tax->calculation_type === 'fixed')
                            {{$tax->name }} ({!! format_money_pdf($tax->fixed_amount, $documentCurrency) !!})
                        @else
                            {{$tax->name.' ('.$tax->percent.'%)'}}
                        @endif
                    </td>
                    <td class="py-2 border-0 item-cell total-table-attribute-value">
                        {!! format_money_pdf($tax->amount, $documentCurrency) !!}
                    </td>
                </tr>
            @endforeach
        @endif

        <tr>
            <td class="py-3"></td>
            <td class="py-3"></td>
        </tr>
        <tr>
            <td class="border-0 total-border-left total-table-attribute-label">
                @lang('pdf_total')
            </td>
            <td
                class="py-8 border-0 total-border-right item-cell total-table-attribute-value"
                style="color: #5851D8"
            >
                {!! format_money_pdf($invoice->total, $documentCurrency)!!}
            </td>
        </tr>

        @php
            $creditedTotal = $invoice->relationLoaded('creditNotes') ? -(int) $invoice->creditNotes->sum('total') : 0;
            $amountPaid = (int) $invoice->total - (int) $invoice->due_amount - $creditedTotal;
        @endphp

        @if($creditedTotal > 0)
            <tr>
                <td class="border-0 total-border-left total-table-attribute-label">
                    @lang('pdf_amount_credited')
                </td>
                <td class="py-8 border-0 total-border-right item-cell total-table-attribute-value">
                    {!! format_money_pdf($creditedTotal, $documentCurrency)!!}
                </td>
            </tr>
        @endif

        @if($amountPaid > 0)
            <tr>
                <td class="border-0 total-border-left total-table-attribute-label">
                    @lang('pdf_amount_paid')
                </td>
                <td class="py-8 border-0 total-border-right item-cell total-table-attribute-value">
                    {!! format_money_pdf($amountPaid, $documentCurrency)!!}
                </td>
            </tr>
        @endif

        @if($creditedTotal > 0 || $amountPaid > 0)
            <tr>
                <td class="border-0 total-border-left total-table-attribute-label">
                    @lang('pdf_amount_due')
                </td>
                <td class="py-8 border-0 total-border-right item-cell total-table-attribute-value" style="color: #5851D8">
                    {!! format_money_pdf($invoice->due_amount, $documentCurrency)!!}
                </td>
            </tr>
        @endif

        @if ($isForeignCurrency && abs((int) $invoice->tax) > 0)
            @php
                $netBaseMinor = $invoice->tax_included
                    ? ((int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0) - (int) $invoice->tax)
                    : ((int) $invoice->sub_total - (int) ($invoice->discount_val ?? 0));
                $baseNetMinor = \App\Support\MoneyConversion::toBaseMinor($netBaseMinor, (float) $invoice->exchange_rate);
                $baseTaxMinor = (int) ($invoice->base_tax ?: \App\Support\MoneyConversion::toBaseMinor((int) $invoice->tax, (float) $invoice->exchange_rate));
            @endphp
            <tr>
                <td colspan="2" style="padding-top: 8px; font-size: 10px; color: #595959; text-align: right;">
                    <div>
                        @lang('pdf_exchange_rate_label'): 1 {{ $documentCurrency->code }} = {{ rtrim(rtrim(number_format((float) $invoice->exchange_rate, 4, ',', ' '), '0'), ',') }} {{ $homeCurrency->code }}
                    </div>
                    <div>
                        @lang('pdf_tax_base_in_home_currency', ['currency' => $homeCurrency->code]): {!! format_money_pdf($baseNetMinor, $homeCurrency) !!}
                        &nbsp;|&nbsp;
                        @lang('pdf_tax_in_home_currency', ['currency' => $homeCurrency->code]): {!! format_money_pdf($baseTaxMinor, $homeCurrency) !!}
                    </div>
                </td>
            </tr>
        @endif

    </table>
</div>
