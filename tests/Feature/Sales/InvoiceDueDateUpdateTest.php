<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Sales\Models\Invoice;
use App\Platform\Operations\Models\Setting;
use App\Platform\Storage\Models\FileDisk;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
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

    CompanySetting::setSettings([
        'carbon_date_format' => 'd.m.Y',
        'language' => 'cs',
    ], $this->companyId);

    Sanctum::actingAs($this->user);
    $this->withHeader('company', (string) $this->companyId);
});

function dueDateInvoicePayload(int $customerId, array $overrides = []): array
{
    return array_merge([
        'invoice_date' => '2026-12-31',
        'due_date' => '2027-01-14',
        'invoice_number' => 'INV-DUE-001',
        'customer_id' => $customerId,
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
    ], $overrides);
}

test('updating due_date persists to DB, detail API response, and custom2 PDF preview', function () {
    $payload = dueDateInvoicePayload($this->customer->id);

    $created = $this->postJson('/api/v1/invoices', $payload)
        ->assertOk()
        ->json('data');

    expect($created['due_date'])->toBe('2027-01-14')
        ->and($created['formatted_due_date'])->toBe('14.01.2027');

    $updated = $this->putJson("/api/v1/invoices/{$created['id']}", array_merge($payload, [
        'due_date' => '2027-02-28',
    ]))
        ->assertOk()
        ->json('data');

    expect($updated['due_date'])->toBe('2027-02-28')
        ->and($updated['formatted_due_date'])->toBe('28.02.2027');

    $fetched = $this->getJson("/api/v1/invoices/{$created['id']}")
        ->assertOk()
        ->json('data');

    expect($fetched['due_date'])->toBe('2027-02-28')
        ->and($fetched['formatted_due_date'])->toBe('28.02.2027');

    $invoice = Invoice::findOrFail($created['id']);
    expect($invoice->due_date)->toBe('2027-02-28');

    $html = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=1")
        ->assertOk()
        ->getContent();

    expect($html)->toContain('28.02.2027')
        ->and($html)->not->toContain('14.01.2027');

    $itemPos = strpos($html, '>Položka</th>');
    $qtyPos = strpos($html, '>Množství</th>');
    $pricePos = strpos($html, '>CENA ZA MJ</th>');

    expect($itemPos)->not->toBeFalse()
        ->and($qtyPos)->not->toBeFalse()
        ->and($pricePos)->not->toBeFalse()
        ->and($itemPos)->toBeLessThan($qtyPos)
        ->and($qtyPos)->toBeLessThan($pricePos);
});

test('clearing due_date returns null formatted_due_date instead of today', function () {
    $payload = dueDateInvoicePayload($this->customer->id, [
        'invoice_number' => 'INV-DUE-NULL',
    ]);

    $created = $this->postJson('/api/v1/invoices', $payload)
        ->assertOk()
        ->json('data');

    $updated = $this->putJson("/api/v1/invoices/{$created['id']}", array_merge($payload, [
        'due_date' => null,
    ]))
        ->assertOk()
        ->json('data');

    expect($updated['due_date'])->toBeNull()
        ->and($updated['formatted_due_date'])->toBeNull();

    $invoice = Invoice::findOrFail($created['id']);
    expect($invoice->due_date)->toBeNull()
        ->and($invoice->formattedDueDate)->toBeNull();
});

test('extending due_date into the future clears overdue flag', function () {
    $pastDate = Carbon::today()->subDays(10)->toDateString();
    $futureDate = Carbon::today()->addDays(14)->toDateString();

    $payload = dueDateInvoicePayload($this->customer->id, [
        'invoice_number' => 'INV-DUE-OVERDUE',
        'invoice_date' => Carbon::today()->subDays(20)->toDateString(),
        'due_date' => $pastDate,
    ]);

    $created = $this->postJson('/api/v1/invoices', $payload)
        ->assertOk()
        ->json('data');

    $invoice = Invoice::findOrFail($created['id']);
    $invoice->overdue = true;
    $invoice->save();

    $updated = $this->putJson("/api/v1/invoices/{$invoice->id}", array_merge($payload, [
        'due_date' => $futureDate,
    ]))
        ->assertOk()
        ->json('data');

    expect($updated['due_date'])->toBe($futureDate)
        ->and($updated['overdue'])->toBeFalsy()
        ->and($invoice->fresh()->overdue)->toBeFalsy();
});

test('updating due_date replaces archived PDF when save_pdf_to_disk is enabled and sends no-store header', function () {
    $tempDiskRoot = storage_path('framework/testing/pdf-archive-'.uniqid());
    File::ensureDirectoryExists($tempDiskRoot);

    try {
        FileDisk::query()->update(['set_as_default' => false]);
        $disk = FileDisk::create([
            'name' => 'Test Local Archive',
            'driver' => 'local',
            'type' => FileDisk::DISK_TYPE_SYSTEM,
            'set_as_default' => true,
            'credentials' => ['root' => $tempDiskRoot],
        ]);

        Setting::setSetting('save_pdf_to_disk', 'YES');

        $payload = dueDateInvoicePayload($this->customer->id, [
            'invoice_number' => 'INV-DUE-ARCHIVE',
            'due_date' => '2027-01-14',
        ]);

        $created = $this->postJson('/api/v1/invoices', $payload)
            ->assertOk()
            ->json('data');

        $invoice = Invoice::findOrFail($created['id']);
        $firstMedia = $invoice->fresh()->getMedia('invoice');
        expect($firstMedia)->toHaveCount(1);
        $firstMediaId = $firstMedia->first()->id;

        $this->putJson("/api/v1/invoices/{$invoice->id}", array_merge($payload, [
            'due_date' => '2027-03-20',
        ]))->assertOk();

        $updatedMedia = $invoice->fresh()->getMedia('invoice');
        expect($updatedMedia)->toHaveCount(1)
            ->and($updatedMedia->first()->id)->not->toBe($firstMediaId);

        $pdfResponse = $this->get("/invoices/pdf/{$invoice->unique_hash}")
            ->assertOk();

        $cacheControl = (string) $pdfResponse->headers->get('Cache-Control');
        expect($cacheControl)->toContain('no-store')
            ->and($cacheControl)->toContain('no-cache');

        expect($pdfResponse->getContent())->not->toBe('');
        expect($disk->exists)->toBeTrue();
    } finally {
        File::deleteDirectory($tempDiskRoot);
    }
});
