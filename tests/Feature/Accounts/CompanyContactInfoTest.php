<?php

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Country;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::where('role', 'super admin')->first();
    $this->company = $this->user->companies()->first();
    $this->companyId = $this->company->id;
    $this->countryId = Country::query()->value('id') ?? 1;
    $this->customer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'currency_id' => (int) CompanySetting::getSetting('currency', $this->companyId),
    ]);

    CompanySetting::setSettings([
        'language' => 'cs',
    ], $this->companyId);

    Sanctum::actingAs($this->user);
    $this->withHeader('company', (string) $this->companyId);
});

test('company email, website, and phone persist via PUT /api/v1/company and reject invalid email', function () {
    $this->putJson('/api/v1/company', [
        'name' => 'Acme Test s.r.o.',
        'email' => 'not-an-email',
        'address' => [
            'country_id' => $this->countryId,
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    $response = $this->putJson('/api/v1/company', [
        'name' => 'Acme Test s.r.o.',
        'email' => 'fakturace@acme.cz',
        'website' => 'www.acme.cz',
        'address' => [
            'country_id' => $this->countryId,
            'address_street_1' => 'Václavské náměstí 1',
            'city' => 'Praha',
            'zip' => '110 00',
            'phone' => '+420 777 123 456',
        ],
    ])->assertOk()->json('data');

    expect($response['email'])->toBe('fakturace@acme.cz')
        ->and($response['website'])->toBe('www.acme.cz')
        ->and($response['address']['phone'])->toBe('+420 777 123 456');

    $fresh = Company::findOrFail($this->companyId);
    expect($fresh->email)->toBe('fakturace@acme.cz')
        ->and($fresh->website)->toBe('www.acme.cz')
        ->and($fresh->address->phone)->toBe('+420 777 123 456');
});

test('custom2 and invoice1 PDF previews display company phone, email, and website and omit them when empty', function () {
    $this->putJson('/api/v1/company', [
        'name' => 'Acme Test s.r.o.',
        'email' => 'info@acme.cz',
        'website' => 'www.acme.cz',
        'address' => [
            'country_id' => $this->countryId,
            'phone' => '+420 600 111 222',
        ],
    ])->assertOk();

    $payload = [
        'invoice_date' => '2027-01-01',
        'due_date' => '2027-01-15',
        'invoice_number' => 'INV-CONTACT-001',
        'customer_id' => $this->customer->id,
        'template_name' => 'custom2',
        'discount' => 0,
        'discount_type' => 'fixed',
        'discount_val' => 0,
        'sub_total' => 10000,
        'total' => 10000,
        'tax' => 0,
        'items' => [
            [
                'name' => 'Konzultace',
                'quantity' => 1,
                'price' => 10000,
                'discount' => 0,
                'discount_val' => 0,
                'discount_type' => 'fixed',
                'tax' => 0,
                'total' => 10000,
            ],
        ],
    ];

    $created = $this->postJson('/api/v1/invoices', $payload)
        ->assertOk()
        ->json('data');

    $invoice = Invoice::findOrFail($created['id']);

    $custom2Html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($custom2Html)
        ->toContain('+420 600 111 222')
        ->toContain('info@acme.cz')
        ->toContain('www.acme.cz');

    $invoice->template_name = 'invoice1';
    $invoice->save();

    $invoice1Html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($invoice1Html)
        ->toContain('+420 600 111 222')
        ->toContain('info@acme.cz')
        ->toContain('www.acme.cz');

    // Clearing contact fields hides them from rendered invoices
    $this->putJson('/api/v1/company', [
        'name' => 'Acme Test s.r.o.',
        'email' => null,
        'website' => null,
        'address' => [
            'country_id' => $this->countryId,
            'phone' => null,
        ],
    ])->assertOk();

    $invoice->template_name = 'custom2';
    $invoice->save();

    $clearedCustom2 = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($clearedCustom2)
        ->not->toContain('+420 600 111 222')
        ->not->toContain('info@acme.cz')
        ->not->toContain('www.acme.cz');
});
