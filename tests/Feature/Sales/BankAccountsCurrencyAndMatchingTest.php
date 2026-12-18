<?php

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Address;
use App\Domains\Contacts\Models\Country;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Money\ExchangeRates\CnbDriver;
use App\Domains\Money\Models\Currency;
use App\Domains\Money\Models\ExchangeRateProvider;
use App\Domains\Receivables\Models\BankTransaction;
use App\Domains\Receivables\Models\Payment;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Support\PaymentQrService;
use App\Domains\Taxation\Models\TaxType;
use App\Support\CzechIban;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::find(1);
    $this->company = $this->user->companies()->first();
    $this->companyId = $this->company->id;

    $this->czk = Currency::where('code', 'CZK')->firstOrFail();
    $this->eur = Currency::where('code', 'EUR')->firstOrFail();

    CompanySetting::setSettings([
        'currency' => $this->czk->id,
        'language' => 'cs',
        'tax_per_item' => 'NO',
        'discount_per_item' => 'NO',
    ], $this->companyId);

    Sanctum::actingAs($this->user, ['*']);
});

function configureTwoBankAccounts(object $ctx): array
{
    $response = $ctx->withHeaders(['company' => $ctx->companyId])
        ->putJson('/api/v1/company', [
            'name' => 'Orion Czech s.r.o.',
            'ico' => '12345678',
            'vat_id' => 'CZ12345678',
            'vat_regime' => 'vat_payer',
            'registry_info' => 'Spisová značka C 98765 vedená u Městského soudu v Praze',
            'bank_accounts' => [
                [
                    'label' => 'Fio CZK účet',
                    'currency_id' => $ctx->czk->id,
                    'bank_name' => 'Fio banka, a.s.',
                    'account_holder' => 'Orion Czech s.r.o.',
                    'account_prefix' => '19',
                    'account_number' => '2000145399',
                    'bank_code' => '2010',
                    'bic' => 'FIOBCZPPXXX',
                    'is_default' => true,
                    'fio_api_token' => 'secret-fio-token-czk',
                ],
                [
                    'label' => 'Fio EUR účet',
                    'currency_id' => $ctx->eur->id,
                    'bank_name' => 'Fio banka, a.s.',
                    'account_holder' => 'Orion Czech s.r.o.',
                    'iban' => 'CZ6520100000002901234567',
                    'bic' => 'FIOBCZPPXXX',
                    'is_default' => true,
                ],
            ],
            'address' => [
                'country_id' => 1,
                'city' => 'Praha',
                'zip' => '11000',
                'address_street_1' => 'Václavské náměstí 1',
            ],
        ])
        ->assertOk();

    $accounts = $response->json('data.bank_accounts');
    expect($accounts)->toHaveCount(2);

    return $accounts;
}

test('two bank accounts persist with derived Czech IBAN, encrypted Fio token, and switchable selection per invoice and currency', function () {
    $accounts = configureTwoBankAccounts($this);
    $czkAccount = collect($accounts)->firstWhere('currency_code', 'CZK');
    $eurAccount = collect($accounts)->firstWhere('currency_code', 'EUR');

    // Czech IBAN is derived automatically when omitted, and raw Fio token is never leaked
    expect($czkAccount['iban'])->toBe(CzechIban::fromCzechAccount('2000145399', '2010', '19'))
        ->and(CzechIban::isValid($czkAccount['iban']))->toBeTrue()
        ->and($czkAccount['has_fio_token'])->toBeTrue()
        ->and($czkAccount)->not->toHaveKey('fio_api_token')
        ->and($eurAccount['iban'])->toBe('CZ6520100000002901234567');

    $eurCustomer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'name' => 'Berlin Tech GmbH',
        'currency_id' => $this->eur->id,
    ]);

    $czkCustomer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'name' => 'Novák Praha s.r.o.',
        'currency_id' => $this->czk->id,
    ]);

    // 1. EUR customer automatically gets the EUR bank account on a new invoice
    $eurInvRes = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/invoices', [
            'invoice_date' => '2026-10-27',
            'due_date' => '2026-11-10',
            'invoice_number' => 'FA-EUR-001',
            'customer_id' => $eurCustomer->id,
            'currency_id' => $this->eur->id,
            'exchange_rate' => 25.25,
            'template_name' => 'invoice1',
            'discount' => 0,
            'discount_type' => 'fixed',
            'discount_val' => 0,
            'sub_total' => 50000,
            'total' => 50000,
            'tax' => 0,
            'items' => [[
                'name' => 'Software Development',
                'quantity' => 1,
                'price' => 50000,
                'discount_type' => 'fixed',
                'discount_val' => 0,
                'discount' => 0,
                'tax' => 0,
                'total' => 50000,
            ]],
            'taxes' => [],
        ])->assertOk();

    expect($eurInvRes->json('data.currency_id'))->toBe($this->eur->id)
        ->and($eurInvRes->json('data.company_bank_account_id'))->toBe($eurAccount['id'])
        ->and($eurInvRes->json('data.bank_account_snapshot.iban'))->toBe('CZ6520100000002901234567');

    // 2. CZK customer invoiced in EUR keeps EUR currency_id and auto-selects EUR bank account
    $overrideRes = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/invoices', [
            'invoice_date' => '2026-10-27',
            'due_date' => '2026-11-10',
            'invoice_number' => 'FA-EUR-002',
            'customer_id' => $czkCustomer->id,
            'currency_id' => $this->eur->id,
            'exchange_rate' => 25.10,
            'template_name' => 'invoice1',
            'discount' => 0,
            'discount_type' => 'fixed',
            'discount_val' => 0,
            'sub_total' => 100000,
            'total' => 100000,
            'tax' => 0,
            'items' => [[
                'name' => 'Licence EUR',
                'quantity' => 1,
                'price' => 100000,
                'discount_type' => 'fixed',
                'discount_val' => 0,
                'discount' => 0,
                'tax' => 0,
                'total' => 100000,
            ]],
            'taxes' => [],
        ])->assertOk();

    expect($overrideRes->json('data.currency_id'))->toBe($this->eur->id)
        ->and($overrideRes->json('data.company_bank_account_id'))->toBe($eurAccount['id']);

    // 3. Explicit manual bank account switch on invoice overrides currency default
    $manualSwitchRes = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/invoices', [
            'invoice_date' => '2026-10-27',
            'due_date' => '2026-11-10',
            'invoice_number' => 'FA-CZK-003',
            'customer_id' => $eurCustomer->id,
            'currency_id' => $this->czk->id,
            'company_bank_account_id' => $czkAccount['id'],
            'template_name' => 'invoice1',
            'discount' => 0,
            'discount_type' => 'fixed',
            'discount_val' => 0,
            'sub_total' => 250000,
            'total' => 250000,
            'tax' => 0,
            'items' => [[
                'name' => 'Konzultace CZK',
                'quantity' => 1,
                'price' => 250000,
                'discount_type' => 'fixed',
                'discount_val' => 0,
                'discount' => 0,
                'tax' => 0,
                'total' => 250000,
            ]],
            'taxes' => [],
        ])->assertOk();

    expect($manualSwitchRes->json('data.currency_id'))->toBe($this->czk->id)
        ->and((float) $manualSwitchRes->json('data.exchange_rate'))->toBe(1.0)
        ->and($manualSwitchRes->json('data.company_bank_account_id'))->toBe($czkAccount['id'])
        ->and($manualSwitchRes->json('data.bank_account_snapshot.iban'))->toBe($czkAccount['iban']);

    // 4. Snapshot immutability: modifying company bank accounts later does not mutate issued invoice PDF or QR
    $eurInvoice = Invoice::findOrFail($eurInvRes->json('data.id'));

    $this->withHeaders(['company' => $this->companyId])
        ->putJson('/api/v1/company', [
            'name' => 'Orion Czech s.r.o.',
            'bank_accounts' => [[
                'id' => $eurAccount['id'],
                'label' => 'Nový EUR účet',
                'currency_id' => $this->eur->id,
                'iban' => 'CZ5508000000001234567899',
                'is_default' => true,
            ]],
            'address' => ['country_id' => 1],
        ])->assertOk();

    $qrPayload = (new PaymentQrService)->generatePayload($eurInvoice->fresh(['company', 'customer', 'currency']));
    expect($qrPayload)->toContain('CZ6520100000002901234567')
        ->not->toContain('CZ5508000000001234567899');
});

test('local QR generator produces valid SPAYD 1.0 (CZK/EUR) and SEPA EPC payloads and Base64 PNG offline', function () {
    configureTwoBankAccounts($this);

    $czCountry = Country::firstOrCreate(['code' => 'CZ'], ['name' => 'Czech Republic']);
    $deCountry = Country::firstOrCreate(['code' => 'DE'], ['name' => 'Germany']);

    $czCustomer = Customer::factory()->create(['company_id' => $this->companyId, 'currency_id' => $this->eur->id]);
    Address::create(['customer_id' => $czCustomer->id, 'country_id' => $czCountry->id, 'type' => Address::BILLING_TYPE]);

    $deCustomer = Customer::factory()->create(['company_id' => $this->companyId, 'currency_id' => $this->eur->id]);
    Address::create(['customer_id' => $deCustomer->id, 'country_id' => $deCountry->id, 'type' => Address::BILLING_TYPE]);

    $makeEurInvoice = function (Customer $customer, string $number, string $paymentMethod = 'bank_transfer') {
        $res = test()->withHeaders(['company' => test()->companyId])
            ->postJson('/api/v1/invoices', [
                'invoice_date' => '2026-10-27',
                'due_date' => '2026-11-10',
                'invoice_number' => $number,
                'variable_symbol' => '20260042',
                'payment_method' => $paymentMethod,
                'customer_id' => $customer->id,
                'currency_id' => test()->eur->id,
                'exchange_rate' => 25.15,
                'template_name' => 'invoice1',
                'discount' => 0,
                'discount_type' => 'fixed',
                'discount_val' => 0,
                'sub_total' => 108900,
                'total' => 108900,
                'tax' => 0,
                'items' => [[
                    'name' => 'Service',
                    'quantity' => 1,
                    'price' => 108900,
                    'discount_type' => 'fixed',
                    'discount_val' => 0,
                    'discount' => 0,
                    'tax' => 0,
                    'total' => 108900,
                ]],
                'taxes' => [],
            ])->assertOk();

        return Invoice::findOrFail($res->json('data.id'));
    };

    $qrService = new PaymentQrService;

    // Domestic CZ customer in EUR -> SPAYD 1.0 EUR with *ACC:{IBAN}+{BIC} and *X-VS
    $czEurInv = $makeEurInvoice($czCustomer, 'FA-QR-1');
    $spaydEur = $qrService->generatePayload($czEurInv);
    expect($spaydEur)->toContain('SPD*1.0*AM:1089.00*CC:EUR*ACC:CZ6520100000002901234567+FIOBCZPPXXX')
        ->toContain('*X-VS:20260042')
        ->not->toContain('*IB:');

    $pngDataUri = $qrService->generateQrBase64($spaydEur);
    expect($pngDataUri)->toStartWith('data:image/png;base64,')
        ->and(strlen((string) $pngDataUri))->toBeGreaterThan(200);

    // German customer in EUR -> SEPA EPC QR with VS in unstructured remittance line 11
    $deEurInv = $makeEurInvoice($deCustomer, 'FA-QR-2');
    $epc = $qrService->generatePayload($deEurInv);
    $lines = explode("\n", (string) $epc);
    expect($lines[0])->toBe('BCD')
        ->and($lines[3])->toBe('SCT')
        ->and($lines[4])->toBe('FIOBCZPPXXX')
        ->and($lines[6])->toBe('CZ6520100000002901234567')
        ->and($lines[7])->toBe('EUR1089.00')
        ->and($lines[9])->toBe('')
        ->and($lines[10])->toContain('VS:20260042');

    // Cash invoice -> no QR code
    $cashInv = $makeEurInvoice($czCustomer, 'FA-QR-3', 'cash');
    expect($qrService->generatePayload($cashInv))->toBeNull();
});

test('EUR VAT invoice renders CZK VAT conversion summary and Identified Person toggles DIČ between domestic CZ and EU B2B Reverse Charge', function () {
    configureTwoBankAccounts($this);

    $vat21 = TaxType::factory()->create([
        'company_id' => $this->companyId,
        'name' => 'DPH',
        'percent' => 21,
        'calculation_type' => 'percentage',
    ]);

    $customer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'currency_id' => $this->eur->id,
        'ico' => '87654321',
        'tax_id' => 'CZ87654321',
    ]);

    // 1000 EUR - 10% document discount = 900 EUR net + 21% VAT (189 EUR) = 1089 EUR at ČNB rate 25.150
    $res = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/invoices', [
            'invoice_date' => '2026-10-15',
            'due_date' => '2026-10-29',
            'taxable_supply_date' => '2026-10-15',
            'invoice_number' => 'FA-DPH-EUR-1',
            'customer_id' => $customer->id,
            'currency_id' => $this->eur->id,
            'exchange_rate' => 25.15,
            'template_name' => 'invoice1',
            'discount' => 10,
            'discount_type' => 'percentage',
            'discount_val' => 10000,
            'sub_total' => 100000,
            'tax' => 18900,
            'total' => 108900,
            'items' => [[
                'name' => 'Konzultace 10h',
                'quantity' => 10,
                'price' => 10000,
                'discount_type' => 'fixed',
                'discount_val' => 0,
                'discount' => 0,
                'tax' => 0,
                'total' => 100000,
            ]],
            'taxes' => [[
                'tax_type_id' => $vat21->id,
                'name' => 'DPH',
                'percent' => 21,
                'calculation_type' => 'percentage',
                'amount' => 18900,
            ]],
        ])->assertOk();

    $invoice = Invoice::with(['company', 'customer', 'currency', 'items.taxes', 'taxes'])->findOrFail($res->json('data.id'));

    $html = view('app.pdf.invoice.invoice1', [
        'invoice' => $invoice,
        'logo' => null,
        'company_address' => $invoice->getCompanyAddress(),
        'billing_address' => $invoice->getCustomerBillingAddress(),
        'shipping_address' => $invoice->getCustomerShippingAddress(),
        'notes' => $invoice->getNotes(),
        'documentFields' => collect(),
        'customerFields' => collect(),
        'customFields' => collect(),
        'taxes' => collect(),
    ])->render();

    // Verify EUR symbol + CZK base tax (189.00 * 25.15 = 4 753,35 Kč) and CZK base net (900.00 * 25.15 = 22 635,00 Kč)
    expect($html)->toContain('25,15')
        ->and($html)->toContain('22 635,00')
        ->and($html)->toContain('4 753,35');

    // Switch company to Identified Person (Identifikovaná osoba)
    $this->company->update([
        'vat_regime' => 'identified_person',
        'vat_payer' => false,
        'vat_id' => 'CZ99887766',
    ]);

    $domesticInv = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->czk->id,
        'tax' => 0,
    ]);
    expect($domesticInv->resolvedVatRegime())->toBe('identified_person_domestic')
        ->and($domesticInv->shouldDisplaySupplierVatId())->toBeFalse();

    $deCountry = Country::firstOrCreate(['code' => 'DE'], ['name' => 'Germany']);
    $deCustomer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'currency_id' => $this->eur->id,
        'tax_id' => 'DE123456789',
    ]);
    Address::create(['customer_id' => $deCustomer->id, 'country_id' => $deCountry->id, 'type' => Address::BILLING_TYPE]);

    $euInv = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $deCustomer->id,
        'currency_id' => $this->eur->id,
        'tax' => 0,
    ]);
    expect($euInv->resolvedVatRegime())->toBe('eu_b2b_reverse_charge')
        ->and($euInv->shouldDisplaySupplierVatId())->toBeTrue();
});

test('ČNB exchange rate driver parses daily rates and answers date-specific quotes', function () {
    $sampleCnb = implode("\n", [
        '15.10.2026 #200',
        'země|měna|množství|kód|kurz',
        'EMU|euro|1|EUR|25,150',
        'Japonsko|jen|100|JPY|15,400',
        'USA|dolar|1|USD|23,200',
    ]);

    $parsed = CnbDriver::parseDailyText($sampleCnb);
    expect($parsed['EUR'])->toBe(25.15)
        ->and($parsed['JPY'])->toBe(0.154)
        ->and($parsed['USD'])->toBe(23.2);

    ExchangeRateProvider::query()->create([
        'company_id' => $this->companyId,
        'driver' => 'cnb',
        'key' => 'cnb',
        'currencies' => ['EUR', 'USD'],
        'driver_config' => [],
        'active' => true,
    ]);

    Http::fake(['*cnb.cz*' => Http::response($sampleCnb, 200)]);

    $this->withHeaders(['company' => $this->companyId])
        ->getJson("/api/v1/currencies/{$this->eur->id}/exchange-rate?date=2026-10-15")
        ->assertOk()
        ->assertExactJson(['exchangeRate' => [25.15]]);

    Http::assertSent(fn ($req) => str_contains($req->url(), 'date=15.10.2026'));
});

test('bank statement import (CSV, GPC, CAMT.053) and Fio sync auto-match CZK and EUR invoices by VS, handle partial payments, and compute FX differences', function () {
    $accounts = configureTwoBankAccounts($this);
    $czkAccount = collect($accounts)->firstWhere('currency_code', 'CZK');
    $eurAccount = collect($accounts)->firstWhere('currency_code', 'EUR');

    // Customer has CZK as primary currency, but receives BOTH a CZK invoice and an EUR invoice!
    $customer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'name' => 'Alfa Klient s.r.o.',
        'currency_id' => $this->czk->id,
    ]);

    $czkInvoice = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->czk->id,
        'invoice_number' => 'FA-2026-0101',
        'variable_symbol' => '20260101',
        'status' => Invoice::STATUS_SENT,
        'sent' => true,
        'paid_status' => Invoice::STATUS_UNPAID,
        'sub_total' => 150000,
        'total' => 150000,
        'due_amount' => 150000,
        'base_total' => 150000,
        'base_due_amount' => 150000,
        'exchange_rate' => 1,
    ]);

    $eurInvoice = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->eur->id,
        'invoice_number' => 'FA-2026-0202',
        'variable_symbol' => '20260202',
        'status' => Invoice::STATUS_SENT,
        'sent' => true,
        'paid_status' => Invoice::STATUS_UNPAID,
        'sub_total' => 100000, // 1 000.00 EUR
        'total' => 100000,
        'due_amount' => 100000,
        'exchange_rate' => 25.00,
        'base_total' => 2500000, // 25 000.00 CZK
        'base_due_amount' => 2500000,
    ]);

    // 1. Import Fio CSV on CZK account (with metadata header rows + partial payment + full payment + unmatched movement)
    $fioCsv = implode("\n", [
        '"ID účtu";"2000145399/2010"',
        '"Měna";"CZK"',
        '',
        '"ID pohybu";"Datum";"Objem";"Měna";"Protiúčet";"Název protiúčtu";"Kód banky";"KS";"VS";"SS";"Zpráva pro příjemce"',
        '"90001";"28.10.2026";"1500,00";"CZK";"123456789";"Alfa Klient s.r.o.";"0800";"0308";"20260101";"";"Úhrada FA-2026-0101"',
        '"90002";"28.10.2026";"999,00";"CZK";"987654321";"Neznámý plátce";"0100";"";"";"";"Platba bez VS"',
    ]);

    $csvRes = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/bank-transactions/import', [
            'company_bank_account_id' => $czkAccount['id'],
            'filename' => 'fio_vypis.csv',
            'content' => $fioCsv,
        ])
        ->assertOk()
        ->assertJson([
            'imported' => 2,
            'matched' => 1,
            'skipped' => 0,
        ]);

    expect($czkInvoice->fresh()->paid_status)->toBe(Invoice::STATUS_PAID)
        ->and((int) $czkInvoice->fresh()->due_amount)->toBe(0);

    // Re-importing the exact same CSV is idempotent (0 imported, 2 skipped)
    $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/bank-transactions/import', [
            'company_bank_account_id' => $czkAccount['id'],
            'filename' => 'fio_vypis.csv',
            'content' => $fioCsv,
        ])
        ->assertOk()
        ->assertJson([
            'imported' => 0,
            'skipped' => 2,
            'matched' => 0,
        ]);

    // 2. Import CAMT.053 XML on EUR account: partial payment 400.00 EUR with VS in unstructured SEPA remittance
    $camtXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <Stmt>
      <Ntry>
        <Amt Ccy="EUR">400.00</Amt>
        <CdtDbtInd>CRDT</CdtDbtInd>
        <BookgDt><Dt>2026-10-29</Dt></BookgDt>
        <AcctSvcrRef>SEPA-REF-001</AcctSvcrRef>
        <NtryDtls>
          <TxDtls>
            <RltPties><Dbtr><Nm>Alfa Klient s.r.o.</Nm></Dbtr></RltPties>
            <RmtInf><Ustrd>VS:20260202 Invoice FA-2026-0202</Ustrd></RmtInf>
          </TxDtls>
        </NtryDtls>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;

    $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/bank-transactions/import', [
            'company_bank_account_id' => $eurAccount['id'],
            'filename' => 'sepa.xml',
            'content' => $camtXml,
        ])
        ->assertOk()
        ->assertJson(['imported' => 1, 'matched' => 1]);

    expect($eurInvoice->fresh()->paid_status)->toBe(Invoice::STATUS_PARTIALLY_PAID)
        ->and((int) $eurInvoice->fresh()->due_amount)->toBe(60000);

    // 3. Remaining 600.00 EUR paid manually at new ČNB rate 25.30 (vs invoice rate 25.00 -> +180.00 CZK FX gain = +18000 minor)
    $payRes = $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/payments', [
            'payment_date' => '2026-10-30',
            'payment_number' => 'PAY-EUR-002',
            'customer_id' => $customer->id,
            'currency_id' => $this->eur->id,
            'exchange_rate' => 25.30,
            'amount' => 60000,
            'variable_symbol' => '20260202',
            'allocations' => [
                ['invoice_id' => $eurInvoice->id, 'amount' => 60000],
            ],
        ])
        ->assertSuccessful();

    expect($eurInvoice->fresh()->paid_status)->toBe(Invoice::STATUS_PAID)
        ->and((int) $eurInvoice->fresh()->due_amount)->toBe(0)
        ->and($payRes->json('data.exchange_difference_minor'))->toBe(18000);

    // 4. Unmatched movement (90002) can be manually paired or ignored via API
    $unmatched = BankTransaction::query()->where('external_id', '90002')->firstOrFail();
    $secondCzkInv = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->czk->id,
        'invoice_number' => 'FA-2026-0303',
        'variable_symbol' => '20260303',
        'status' => Invoice::STATUS_SENT,
        'sent' => true,
        'paid_status' => Invoice::STATUS_UNPAID,
        'sub_total' => 99900,
        'total' => 99900,
        'due_amount' => 99900,
        'base_total' => 99900,
        'base_due_amount' => 99900,
        'exchange_rate' => 1,
    ]);

    // Suggested invoices rank FA-2026-0303 because amount_match == 999.00 CZK
    $listRes = $this->withHeaders(['company' => $this->companyId])
        ->getJson('/api/v1/bank-transactions?match_status=pending')
        ->assertOk();
    expect($listRes->json('data.0.suggested_invoices.0.id'))->toBe($secondCzkInv->id);

    $this->withHeaders(['company' => $this->companyId])
        ->postJson("/api/v1/bank-transactions/{$unmatched->id}/match", [
            'allocations' => [['invoice_id' => $secondCzkInv->id, 'amount' => 99900]],
        ])
        ->assertSuccessful();

    expect($secondCzkInv->fresh()->paid_status)->toBe(Invoice::STATUS_PAID)
        ->and($unmatched->fresh()->match_status)->toBe(BankTransaction::STATUS_MATCHED);

    // 5. ABO / GPC (.gpc) fixed-width statement import + Fio API sync
    $gpcInvoice = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->czk->id,
        'invoice_number' => 'FA-2026-0404',
        'variable_symbol' => '20260404',
        'status' => Invoice::STATUS_SENT,
        'sent' => true,
        'paid_status' => Invoice::STATUS_UNPAID,
        'sub_total' => 250000, // 2 500.00 CZK
        'total' => 250000,
        'due_amount' => 250000,
        'base_total' => 250000,
        'base_due_amount' => 250000,
        'exchange_rate' => 1,
    ]);

    // 128-char 075 line: 3("075") + 16(own) + 16(counter) + 13(txId) + 12(amount 000000250000) + 1(code 2=credit) + 10(VS 0020260404) + 10(KS 0008000308) + 10(SS) + 6(valDate 301026) + 20(name) + 5(filler) + 6(bookDate 301026)
    $gpcLine = '075'
        .'0000192000145399'
        .'0000000123456789'
        .'0000000990001'
        .'000000250000'
        .'2'
        .'0020260404'
        .'0008000308'
        .'0000000000'
        .'301026'
        .str_pad('Alfa Klient sro', 20, ' ')
        .'0203 '
        .'301026';

    $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/bank-transactions/import', [
            'company_bank_account_id' => $czkAccount['id'],
            'filename' => 'vypis.gpc',
            'content' => $gpcLine,
        ])
        ->assertOk()
        ->assertJson(['imported' => 1, 'matched' => 1]);

    expect($gpcInvoice->fresh()->paid_status)->toBe(Invoice::STATUS_PAID);

    // 6. Fio API sync via encrypted account token
    $fioInvoice = Invoice::factory()->create([
        'company_id' => $this->companyId,
        'customer_id' => $customer->id,
        'currency_id' => $this->czk->id,
        'invoice_number' => 'FA-2026-0505',
        'variable_symbol' => '20260505',
        'status' => Invoice::STATUS_SENT,
        'sent' => true,
        'paid_status' => Invoice::STATUS_UNPAID,
        'sub_total' => 75000,
        'total' => 75000,
        'due_amount' => 75000,
        'base_total' => 75000,
        'base_due_amount' => 75000,
        'exchange_rate' => 1,
    ]);

    Http::fake([
        '*fioapi.fio.cz*' => Http::response([
            'accountStatement' => [
                'transactionList' => [
                    'transaction' => [[
                        'column22' => ['value' => 888777666],
                        'column0' => ['value' => '2026-10-31+0100'],
                        'column1' => ['value' => 750.00],
                        'column14' => ['value' => 'CZK'],
                        'column2' => ['value' => '123456789'],
                        'column3' => ['value' => '0800'],
                        'column4' => ['value' => '0308'],
                        'column5' => ['value' => '20260505'],
                        'column10' => ['value' => 'Alfa Klient s.r.o.'],
                        'column16' => ['value' => 'Úhrada FA-2026-0505'],
                    ]],
                ],
            ],
        ], 200),
    ]);

    $this->withHeaders(['company' => $this->companyId])
        ->postJson('/api/v1/bank-transactions/sync-fio', [
            'company_bank_account_id' => $czkAccount['id'],
        ])
        ->assertOk()
        ->assertJson(['imported' => 1, 'matched' => 1]);

    expect($fioInvoice->fresh()->paid_status)->toBe(Invoice::STATUS_PAID);
});
