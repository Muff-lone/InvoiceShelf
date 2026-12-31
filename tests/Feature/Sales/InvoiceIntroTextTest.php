<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Sales\Application\InvoiceService;
use App\Domains\Sales\Models\Invoice;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::where('role', 'super admin')->first();
    $this->companyId = $this->user->companies()->first()->id;
    $this->customer = Customer::factory()->create([
        'company_id' => $this->companyId,
        'currency_id' => (int) CompanySetting::getSetting('currency', $this->companyId),
    ]);

    Sanctum::actingAs($this->user);
    $this->withHeader('company', (string) $this->companyId);
});

test('intro_text persists, clones, renders in custom2 HTML preview and hides when blank', function () {
    $payload = [
        'invoice_date' => '2026-12-31',
        'due_date' => '2027-01-14',
        'invoice_number' => 'INV-INTRO-001',
        'customer_id' => $this->customer->id,
        'template_name' => 'custom2',
        'intro_text' => 'Fakturujeme Vám za prosincové konzultace',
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

    expect($created['intro_text'])->toBe('Fakturujeme Vám za prosincové konzultace');

    $invoice = Invoice::findOrFail($created['id']);
    $html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($html)->toContain('Fakturujeme Vám za prosincové konzultace')
        ->and($html)->toContain('class="intro-heading"');

    // Cloning preserves intro_text
    $cloned = app(InvoiceService::class)->clone($invoice);
    expect($cloned->intro_text)->toBe('Fakturujeme Vám za prosincové konzultace');

    // Clearing intro_text omits the intro block completely from custom2 PDF
    $this->putJson("/api/v1/invoices/{$invoice->id}", array_merge($payload, [
        'intro_text' => '',
    ]))->assertOk();

    $clearedHtml = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($clearedHtml)->not->toContain('Fakturujeme Vám za prosincové konzultace')
        ->and($clearedHtml)->not->toContain('<div class="intro-heading">');
});
