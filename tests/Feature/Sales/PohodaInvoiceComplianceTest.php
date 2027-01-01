<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Address;
use App\Domains\Contacts\Models\Country;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Money\Models\Currency;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Support\PaymentQrService;
use App\Domains\Taxation\Models\TaxType;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::where('role', 'super admin')->first();
    $this->company = $this->user->companies()->first();
    $this->companyId = $this->company->id;
    $this->countryId = Country::query()->value('id') ?? 1;

    $this->czk = Currency::firstOrCreate(
        ['code' => 'CZK'],
        [
            'name' => 'Czech Koruna',
            'symbol' => 'Kč',
            'precision' => 2,
            'thousand_separator' => ' ',
            'decimal_separator' => ',',
            'swap_currency_symbol' => true,
        ],
    );

    $this->eur = Currency::firstOrCreate(
        ['code' => 'EUR'],
        [
            'name' => 'Euro',
            'symbol' => '€',
            'precision' => 2,
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'swap_currency_symbol' => true,
        ],
    );

    CompanySetting::setSettings([
        'currency' => $this->czk->id,
        'language' => 'cs',
        'carbon_date_format' => 'd.m.Y',
        'tax_per_item' => 'NO',
        'discount_per_item' => 'NO',
    ], $this->companyId);

    $this->company->update([
        'name' => 'Jiří Němec',
        'ico' => '87317877',
        'tax_id' => '87317877',
        'vat_id' => 'CZ87317877',
        'vat_payer' => false,
        'vat_regime' => 'non_vat_payer',
        'bank_iban' => 'CZ6520100000002101071798',
        'bank_account_number' => '2101071798',
        'bank_code' => '2010',
    ]);

    $this->customer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'currency_id' => $this->czk->id,
        'ico' => '12345678',
    ]);

    Address::create([
        'customer_id' => $this->customer->id,
        'type' => Address::BILLING_TYPE,
        'name' => 'Odběratel s.r.o.',
        'address_street_1' => 'Absolonova 22',
        'city' => 'Brno',
        'zip' => '624 00',
        'country_id' => $this->countryId,
    ]);

    Sanctum::actingAs($this->user);
    $this->withHeader('company', (string) $this->companyId);
});

function pohodaPayload(int $customerId, int $currencyId, array $overrides = []): array
{
    return array_merge([
        'invoice_date' => '2026-12-03',
        'due_date' => '2026-12-10',
        'invoice_number' => '2322103',
        'reference_number' => 'OBJ-2026-77',
        'customer_id' => $customerId,
        'currency_id' => $currencyId,
        'template_name' => 'custom2',
        'vat_regime' => 'non_vat_payer',
        'discount' => 0,
        'discount_type' => 'fixed',
        'discount_val' => 0,
        'sub_total' => 200000,
        'total' => 200000,
        'tax' => 0,
        'items' => [
            [
                'name' => 'Fotografické služby - rodinné focení',
                'quantity' => 1,
                'price' => 200000,
                'discount' => 0,
                'discount_val' => 0,
                'discount_type' => 'fixed',
                'tax' => 0,
                'total' => 200000,
            ],
        ],
        'taxes' => [],
    ], $overrides);
}

test('non-VAT payer omits DUZP, renders CELKEM K ÚHRADĚ, order number, Czech formatting, and distinct shipping address', function () {
    $created = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->czk->id))
        ->assertOk()
        ->json('data');

    expect($created['taxable_supply_date'])->toBeNull();

    $invoice = Invoice::findOrFail($created['id']);
    // Even if an older invoice had taxable_supply_date persisted, non-VAT custom2 omits DUZP.
    $invoice->taxable_supply_date = '2026-12-03';
    $invoice->save();

    $html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($html)
        ->not->toContain('Datum zdan. plnění')
        ->not->toContain('KONEČNÝ PŘÍJEMCE')
        ->toContain('CELKEM K ÚHRADĚ')
        ->toContain('Objednávka č.')
        ->toContain('OBJ-2026-77')
        ->toContain('2&nbsp;000,00&nbsp;Kč')
        ->toContain('QR Platba+F');

    // Add distinct shipping address -> KONEČNÝ PŘÍJEMCE appears
    Address::create([
        'customer_id' => $this->customer->id,
        'type' => Address::SHIPPING_TYPE,
        'name' => 'Pobočka Ostrava',
        'address_street_1' => 'Nádražní 15',
        'city' => 'Ostrava',
        'zip' => '702 00',
        'country_id' => $this->countryId,
    ]);

    $htmlWithShipping = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($htmlWithShipping)
        ->toContain('KONEČNÝ PŘÍJEMCE')
        ->toContain('Pobočka Ostrava')
        ->toContain('Nádražní 15');

    // EUR invoice also uses non-breaking spaces for thousands and before symbol
    $eurCreated = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->eur->id, [
        'invoice_number' => '2322104',
        'exchange_rate' => 25.0,
        'sub_total' => 153125,
        'total' => 153125,
        'items' => [
            [
                'name' => 'Konzultační činnost',
                'quantity' => 35,
                'price' => 4375,
                'discount' => 0,
                'discount_val' => 0,
                'discount_type' => 'fixed',
                'tax' => 0,
                'total' => 153125,
            ],
        ],
    ]))->assertOk()->json('data');

    $eurInvoice = Invoice::findOrFail($eurCreated['id']);
    $eurHtml = $this->get("/invoices/pdf/{$eurInvoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($eurHtml)->toContain('1&nbsp;531,25&nbsp;€');
});

test('VAT payer auto-fills DUZP and displays it in custom2 PDF', function () {
    $this->company->update([
        'vat_payer' => true,
        'vat_regime' => 'vat_payer',
    ]);

    $created = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->czk->id, [
        'invoice_number' => '2322201',
        'vat_regime' => 'standard_vat',
    ]))->assertOk()->json('data');

    expect($created['taxable_supply_date'])->toBe('2026-12-03');

    $invoice = Invoice::findOrFail($created['id']);
    $html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($html)->toContain('Datum zdan. plnění')
        ->and($html)->toContain('03.12.2026');
});

test('PaymentQrService builds QR Platba+F SPAYD payload with DT, RN, and X-INV extension', function () {
    $qrService = new PaymentQrService;

    // Non-VAT payer
    $nonVatData = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->czk->id, [
        'invoice_number' => '2322301',
    ]))->assertOk()->json('data');

    $nonVatInvoice = Invoice::findOrFail($nonVatData['id']);
    $nonVatPayload = $qrService->generatePayload($nonVatInvoice);

    expect($nonVatPayload)
        ->toContain('*DT:20261210')
        ->toContain('*RN:Jiri Nemec')
        ->toContain('*X-VS:2322301')
        ->toContain('*X-INV:SID%2A1.0%2A')
        ->and($qrService->qrLabel($nonVatPayload))->toBe('QR Platba+F');

    $decodedNonVat = rawurldecode(substr($nonVatPayload, strpos($nonVatPayload, '*X-INV:') + 7));
    expect($decodedNonVat)
        ->toContain('ID:2322301')
        ->toContain('DD:20261203')
        ->toContain('AM:2000.00')
        ->toContain('CC:CZK')
        ->toContain('TD:0')
        ->toContain('ON:OBJ-2026-77')
        ->toContain('INI:87317877')
        ->toContain('DT:20261210')
        ->toContain('NTB:2000.00')
        ->not->toContain('DUZP:')
        ->not->toContain('VII:');

    // VAT payer with tax
    $this->company->update([
        'vat_payer' => true,
        'vat_regime' => 'vat_payer',
    ]);

    $taxType = TaxType::create([
        'name' => 'DPH 21%',
        'percent' => 21,
        'compound_tax' => false,
        'company_id' => $this->companyId,
    ]);

    $vatData = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->czk->id, [
        'invoice_number' => '2322302',
        'vat_regime' => 'standard_vat',
        'tax' => 21000,
        'sub_total' => 100000,
        'total' => 121000,
        'items' => [
            [
                'name' => 'Služba s DPH',
                'quantity' => 1,
                'price' => 100000,
                'discount' => 0,
                'discount_val' => 0,
                'discount_type' => 'fixed',
                'tax' => 21000,
                'total' => 100000,
            ],
        ],
        'taxes' => [
            [
                'tax_type_id' => $taxType->id,
                'name' => 'DPH 21%',
                'percent' => 21,
                'amount' => 21000,
                'compound_tax' => false,
                'calculation_type' => 'percentage',
            ],
        ],
    ]))->assertOk()->json('data');

    $vatInvoice = Invoice::findOrFail($vatData['id']);
    $vatPayload = $qrService->generatePayload($vatInvoice);
    $decodedVat = rawurldecode(substr($vatPayload, strpos($vatPayload, '*X-INV:') + 7));

    expect($decodedVat)
        ->toContain('TD:9')
        ->toContain('VII:CZ87317877')
        ->toContain('DUZP:20261203')
        ->toContain('DPPD:20261203')
        ->toContain('TB0:1000.00')
        ->toContain('T0:210.00');
});

test('exported custom2 PDF uses font subsetting and stays well under 150 KB', function () {
    $created = $this->postJson('/api/v1/invoices', pohodaPayload($this->customer->id, $this->czk->id, [
        'invoice_number' => '2322401',
        'items' => [
            [
                'name' => 'Fotografické služby – příprava, úprava, předání',
                'description' => 'Příliš žluťoučký kůň úpěl ďábelské ódy (Kč / €).',
                'quantity' => 1,
                'price' => 200000,
                'discount' => 0,
                'discount_val' => 0,
                'discount_type' => 'fixed',
                'tax' => 0,
                'total' => 200000,
            ],
        ],
    ]))->assertOk()->json('data');

    $invoice = Invoice::findOrFail($created['id']);
    $pdf = $this->get("/invoices/pdf/{$invoice->unique_hash}")
        ->assertOk()
        ->getContent();

    expect($pdf)->toStartWith('%PDF-')
        ->and(strlen($pdf))->toBeLessThan(150_000);
});
