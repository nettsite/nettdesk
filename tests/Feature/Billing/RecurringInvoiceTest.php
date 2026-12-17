<?php

use App\Mail\SalesInvoiceMail;
use App\Modules\Billing\Enums\RecurringFrequency;
use App\Modules\Billing\Enums\RecurringInvoiceStatus;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Models\RecurringInvoice;
use App\Modules\Billing\Services\RecurringInvoiceService;
use App\Modules\Core\Enums\PaymentTermRule;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\PaymentTerm;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\PartyService;
use App\Modules\Core\Settings\CurrencySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Enums\ActivityEvent;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    BillingEmailTemplate::firstOrCreate(
        ['type' => 'invoice', 'name' => 'Default Invoice'],
        ['subject' => 'Invoice {{invoice_number}}', 'body' => '<p>Please find your invoice attached.</p>', 'enabled' => true],
    );
});

// Tests in this file use absolute 2026 dates; freeze the clock so "due"
// comparisons against now() never rot as the real calendar advances.
beforeEach(function (): void {
    Carbon::setTestNow('2026-05-15 09:00:00');
});

function riUserWith(array $permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

function recurringClient(): Party
{
    return app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Recurring Client Ltd',
        'status' => 'active',
    ], ['client']);
}

function baseTemplateData(Party $client, string $startDate = '2026-05-01'): array
{
    return [
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly->value,
        'billing_period_day' => 1,
        'start_date' => $startDate,
        'lines' => [
            [
                'description' => 'Monthly service fee',
                'account_id' => '',
                'quantity' => '1',
                'unit_price' => '1000',
                'discount_percent' => '0',
                'tax_rate' => '15',
            ],
        ],
    ];
}

// --- Page access ---

it('redirects unauthenticated users to login', function (): void {
    $this->get('/recurring-invoices')->assertRedirect('/login');
});

it('renders the recurring invoices page', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    Livewire::test('pages.recurring-invoices.index')
        ->assertOk()
        ->assertSee('Recurring Invoices');
});

// --- createTemplate ---

it('creates template on billing day without pro rata', function (): void {
    Mail::fake();

    $client = recurringClient();

    $template = app(RecurringInvoiceService::class)->createTemplate(
        baseTemplateData($client, '2026-06-01')
    );

    expect($template->next_invoice_date->toDateString())->toBe('2026-06-01')
        ->and(Document::where('metadata->recurring_invoice_id', $template->id)->count())->toBe(0);
});

it('creates pro rata invoice when starting mid-period', function (): void {
    Mail::fake();

    $client = recurringClient();

    $template = app(RecurringInvoiceService::class)->createTemplate(
        baseTemplateData($client, '2026-05-15')
    );

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-06-01');

    $doc = Document::where('metadata->recurring_invoice_id', $template->id)->first();
    expect($doc)->not->toBeNull()
        ->and($doc->issue_date->toDateString())->toBe('2026-05-15')
        ->and($doc->lines->first()?->description)->toContain('pro rata');
});

it('stores an explicitly requested template currency', function (): void {
    Mail::fake();

    $client = recurringClient();

    $template = app(RecurringInvoiceService::class)->createTemplate(
        array_merge(baseTemplateData($client, '2026-06-01'), ['currency' => 'usd'])
    );

    expect($template->currency)->toBe('USD');
});

it('defaults template currency to the configured base currency', function (): void {
    Mail::fake();

    $currencySettings = app(CurrencySettings::class);
    $currencySettings->base_currency = 'EUR';
    $currencySettings->save();

    $client = recurringClient();

    $template = app(RecurringInvoiceService::class)->createTemplate(
        baseTemplateData($client, '2026-06-01')
    );

    expect($template->currency)->toBe('EUR');
});

it('stores lines on template create', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = app(RecurringInvoiceService::class)->createTemplate(baseTemplateData($client));

    expect($template->lines)->toHaveCount(1)
        ->and($template->lines->first()->description)->toBe('Monthly service fee');
});

// --- generateFromTemplate ---

it('generates a sales invoice from a template', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc)->toBeInstanceOf(Document::class)
        ->and($doc->document_type)->toBe('sales_invoice')
        ->and($doc->metadata['recurring_invoice_id'])->toBe($template->id);
});

it('copies terms and footer to the invoice and drops the Ninja import marker from notes', function (): void {
    Mail::fake();

    $template = RecurringInvoice::create([
        'client_id' => recurringClient()->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'notes' => "VAT nr 4830290708\n[ninja_id:341]",
        'terms' => 'All invoices are payable by due date.',
        'footer' => 'Our Bank Details: FNB 250655',
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->notes)->toBe('VAT nr 4830290708')
        ->and($doc->terms)->toBe('All invoices are payable by due date.')
        ->and($doc->footer)->toBe('Our Bank Details: FNB 250655');
});

it('leaves notes empty when the template only holds the Ninja import marker', function (): void {
    Mail::fake();

    $template = RecurringInvoice::create([
        'client_id' => recurringClient()->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'notes' => '[ninja_id:150]',
    ]);

    expect(app(RecurringInvoiceService::class)->generateFromTemplate($template)->notes)->toBeNull();
});

it('pro rata generation adjusts the quantity below 1', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-15',
        'next_invoice_date' => '2026-06-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 1000,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template, true);

    $line = $doc->lines->first();
    expect((float) $line->quantity)->toBeLessThan(1.0)
        ->and($line->description)->toContain('pro rata');
});

it('advances next_invoice_date in the same transaction as generation', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-06-01');
});

it('returns the existing invoice instead of generating a duplicate for the same period', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    $existing = Document::create([
        'document_type' => 'sales_invoice',
        'direction' => 'outbound',
        'status' => 'draft',
        'party_id' => $client->id,
        'issue_date' => '2026-05-01',
        'currency' => 'ZAR',
        'exchange_rate' => 1.0,
        'source' => 'manual',
        'metadata' => ['recurring_invoice_id' => $template->id],
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->id)->toBe($existing->id)
        ->and(Document::salesInvoices()->count())->toBe(1)
        // Self-heal: the period is covered, so the schedule advances anyway.
        ->and($template->fresh()->next_invoice_date->toDateString())->toBe('2026-06-01');
});

it('clamps next_invoice_date to the month length for billing day 31', function (): void {
    Mail::fake();

    $client = recurringClient();

    $template = app(RecurringInvoiceService::class)->createTemplate(
        array_merge(baseTemplateData($client, '2026-02-10'), ['billing_period_day' => 31])
    );

    // Feb 28 is a Saturday → working-day adjusted to Feb 27 (Friday)
    expect($template->next_invoice_date->toDateString())->toBe('2026-02-27');
});

// --- advanceNextDate ---

it('advances monthly next_invoice_date by one month', function (): void {
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-06-01');
});

it('advances quarterly next_invoice_date by three months', function (): void {
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Quarterly,
        'billing_period_day' => 1,
        'start_date' => '2026-01-01',
        'next_invoice_date' => '2026-01-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-04-01');
});

it('advances annually next_invoice_date by one year', function (): void {
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Annually,
        'billing_period_day' => 1,
        'start_date' => '2026-01-01',
        'next_invoice_date' => '2026-01-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    // 2027-01-01 is New Year's Day → working-day adjusted to Dec 31 2026
    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-12-31');
});

// --- Phase B: working-day-adjusted schedule ---

it('monthly template anchored on sunday fires on preceding friday', function (): void {
    $client = recurringClient();
    // 2026-01-25 is a Sunday; latestWorkingDayOnOrBefore → 2026-01-23 (Friday)
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 25,
        'start_date' => '2026-01-25',
        'next_invoice_date' => '2026-01-23',
        'next_period_anchor' => '2026-01-25',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    $fresh = $template->fresh();
    // Anchor advances to Feb 25 (Wednesday) — no drift
    expect($fresh->next_period_anchor->toDateString())->toBe('2026-02-25')
        // Run date is Feb 25 itself (working day)
        ->and($fresh->next_invoice_date->toDateString())->toBe('2026-02-25');
});

it('monthly anchor does not drift when run date differs from anchor', function (): void {
    // Two advances from a Sunday anchor must keep landing on the 25th, not walk backward.
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 25,
        'start_date' => '2026-01-25',
        'next_invoice_date' => '2026-01-23',
        'next_period_anchor' => '2026-01-25',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    $service = app(RecurringInvoiceService::class);
    $service->advanceNextDate($template);
    $service->advanceNextDate($template->fresh());

    // Two months from Jan 25 = Mar 25 (Wednesday)
    expect($template->fresh()->next_period_anchor->toDateString())->toBe('2026-03-25');
});

it('quarterly anchor on public holiday rolls back run date but next quarter is unaffected', function (): void {
    $client = recurringClient();
    // 2026-09-24 is Heritage Day (Thursday) → run date rolls back to Sep 23 (Wednesday)
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Quarterly,
        'billing_period_day' => 24,
        'start_date' => '2026-09-24',
        'next_invoice_date' => '2026-09-23',
        'next_period_anchor' => '2026-09-24',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    $fresh = $template->fresh();
    // Next anchor = Dec 24 (Thursday, not a holiday) → run date = Dec 24
    expect($fresh->next_period_anchor->toDateString())->toBe('2026-12-24')
        ->and($fresh->next_invoice_date->toDateString())->toBe('2026-12-24');
});

it('weekly template advances by one week and skips public holiday', function (): void {
    $client = recurringClient();
    // Anchor 2026-04-27 = Freedom Day (Monday) → run date = 2026-04-24 (Friday)
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Weekly,
        'billing_period_day' => null,
        'start_date' => '2026-04-27',
        'next_invoice_date' => '2026-04-24',
        'next_period_anchor' => '2026-04-27',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    $fresh = $template->fresh();
    // Anchor advances to May 4 (Monday, not a holiday) → run date = May 4
    expect($fresh->next_period_anchor->toDateString())->toBe('2026-05-04')
        ->and($fresh->next_invoice_date->toDateString())->toBe('2026-05-04');
});

it('fortnightly template advances by two weeks', function (): void {
    $client = recurringClient();
    // Anchor 2026-04-27 = Freedom Day (Monday) → run date = 2026-04-24 (Friday)
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Fortnightly,
        'billing_period_day' => null,
        'start_date' => '2026-04-27',
        'next_invoice_date' => '2026-04-24',
        'next_period_anchor' => '2026-04-27',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->advanceNextDate($template);

    $fresh = $template->fresh();
    // Anchor advances to May 11 (Monday, not a holiday) → run date = May 11
    expect($fresh->next_period_anchor->toDateString())->toBe('2026-05-11')
        ->and($fresh->next_invoice_date->toDateString())->toBe('2026-05-11');
});

it('createTemplate sets next_period_anchor alongside next_invoice_date', function (): void {
    Mail::fake();

    $client = recurringClient();
    // billing_period_day=25, start_date on the 25th itself (full period, no pro-rata)
    $template = app(RecurringInvoiceService::class)->createTemplate(
        array_merge(baseTemplateData($client, '2026-01-25'), ['billing_period_day' => 25])
    );

    // 2026-01-25 is a Sunday → run date Jan 23, anchor Jan 25
    expect($template->next_period_anchor->toDateString())->toBe('2026-01-25')
        ->and($template->next_invoice_date->toDateString())->toBe('2026-01-23');
});

it('weekly template created via createTemplate skips pro-rata', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = app(RecurringInvoiceService::class)->createTemplate([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Weekly->value,
        'start_date' => '2026-05-15',
        'lines' => [
            ['description' => 'Weekly service', 'account_id' => '', 'quantity' => '1', 'unit_price' => '200', 'discount_percent' => '0', 'tax_rate' => '15'],
        ],
    ]);

    // No pro-rata invoice generated for weekly templates
    expect(Document::where('metadata->recurring_invoice_id', $template->id)->count())->toBe(0);
});

// --- completeIfExpired ---

it('marks completed when next_invoice_date passes end_date', function (): void {
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2025-01-01',
        'end_date' => '2025-12-31',
        'next_invoice_date' => '2026-01-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->completeIfExpired($template);

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Completed);
});

it('does nothing if there is no end_date', function (): void {
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-01-01',
        'next_invoice_date' => '2026-01-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    app(RecurringInvoiceService::class)->completeIfExpired($template);

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Active);
});

// --- auto_send ---

it('keeps the generated invoice as a draft when auto_send is disabled', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'auto_send' => false,
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->status)->toBe('draft');
    Mail::assertNothingOutgoing();
});

it('emails the generated invoice when auto_send is enabled and a recipient exists', function (): void {
    Mail::fake();

    $client = recurringClient();

    $personParty = app(PartyService::class)->createPerson([
        'first_name' => 'Invoice',
        'last_name' => 'Recipient',
        'email' => 'recurring@example.com',
        'status' => 'active',
    ]);
    $client->assignContact($personParty->person, [
        'role' => 'billing',
        'receives_invoices' => true,
        'is_active' => true,
    ]);

    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'auto_send' => true,
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->status)->toBe('sent');
    Mail::assertSent(SalesInvoiceMail::class, fn ($m) => $m->hasTo('recurring@example.com'));
});

// --- Pause / activate ---

it('pauses an active template and reactivates it', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']));

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-06-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    Livewire::test('pages.recurring-invoices.index')
        ->call('pause', $template->id)
        ->assertOk();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Paused);

    Livewire::test('pages.recurring-invoices.index')
        ->call('activate', $template->id)
        ->assertOk();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Active);
});

it('forbids pause and activate without update permission', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-06-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    Livewire::test('pages.recurring-invoices.index')
        ->call('pause', $template->id)
        ->assertForbidden();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Active);

    $template->update(['status' => RecurringInvoiceStatus::Paused]);

    Livewire::test('pages.recurring-invoices.index')
        ->call('activate', $template->id)
        ->assertForbidden();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Paused);
});

// --- Artisan command ---

it('dry-run does not generate invoices', function (): void {
    Mail::fake();

    $client = recurringClient();
    RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-04-01',
        'next_invoice_date' => '2026-04-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    $this->artisan('billing:generate-recurring --dry-run')->assertExitCode(0);

    expect(Document::salesInvoices()->count())->toBe(0);
});

it('command generates due invoices and advances next_invoice_date', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-04-01',
        'next_invoice_date' => '2026-04-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $this->artisan('billing:generate-recurring')->assertExitCode(0);

    // 2026-05-01 is Workers' Day → working-day adjusted to Apr 30 (Thursday)
    expect(Document::salesInvoices()->count())->toBe(1)
        ->and($template->fresh()->next_invoice_date->toDateString())->toBe('2026-04-30');
});

it('command run twice on the same day generates only one invoice', function (): void {
    Mail::fake();

    // Due exactly on the frozen "today" (2026-05-15): the first run generates
    // and advances to 2026-06-15; the second run must find nothing due.
    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 15,
        'start_date' => '2026-04-15',
        'next_invoice_date' => '2026-05-15',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Service',
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $this->artisan('billing:generate-recurring')->assertExitCode(0);
    $this->artisan('billing:generate-recurring')->assertExitCode(0);

    expect(Document::salesInvoices()->count())->toBe(1)
        ->and($template->fresh()->next_invoice_date->toDateString())->toBe('2026-06-15');
});

it('command skips non-due templates', function (): void {
    Mail::fake();

    $client = recurringClient();
    RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-06-01',
        'next_invoice_date' => '2026-06-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);

    $this->artisan('billing:generate-recurring')
        ->expectsOutput('No recurring invoices due.')
        ->assertExitCode(0);

    expect(Document::salesInvoices()->count())->toBe(0);
});

// --- Edit next invoice date ---

function editableTemplate(): RecurringInvoice
{
    $template = RecurringInvoice::create([
        'client_id' => recurringClient()->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 25,
        'start_date' => '2026-01-25',
        'next_invoice_date' => '2026-05-25',
        'next_period_anchor' => '2026-05-25',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'auto_send' => false,
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'Hosting',
        'quantity' => 1,
        'unit_price' => 395,
        'discount_percent' => 0,
    ]);

    return $template;
}

it('loads and saves the next invoice date, moving the schedule anchor with it', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']));
    $template = editableTemplate();

    Livewire::test('pages.recurring-invoices.index')
        ->call('edit', $template->id)
        ->assertSet('nextInvoiceDate', '2026-05-25')
        ->assertSee('Next Invoice Date')
        ->set('nextInvoiceDate', '2026-07-20')
        ->call('save')
        ->assertHasNoErrors();

    $template->refresh();

    expect($template->next_invoice_date->toDateString())->toBe('2026-07-20')
        ->and($template->next_period_anchor->toDateString())->toBe('2026-07-20');
});

it('generates on the edited date and then repeats from it', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']));
    $template = editableTemplate();

    Livewire::test('pages.recurring-invoices.index')
        ->call('edit', $template->id)
        ->set('nextInvoiceDate', '2026-05-15')
        ->call('save')
        ->assertHasNoErrors();

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template->fresh());

    expect($doc->issue_date->toDateString())->toBe('2026-05-15')
        ->and($template->fresh()->next_period_anchor->toDateString())->toBe('2026-06-15');
});

it('leaves the anchor alone when the next date is not changed', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']));
    $template = editableTemplate();
    $template->update(['next_invoice_date' => '2026-05-22']);

    Livewire::test('pages.recurring-invoices.index')
        ->call('edit', $template->id)
        ->set('notes', 'Updated note')
        ->call('save')
        ->assertHasNoErrors();

    expect($template->fresh()->next_period_anchor->toDateString())->toBe('2026-05-25');
});

it('requires a next invoice date when editing', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']));
    $template = editableTemplate();

    Livewire::test('pages.recurring-invoices.index')
        ->call('edit', $template->id)
        ->set('nextInvoiceDate', '')
        ->call('save')
        ->assertHasErrors(['nextInvoiceDate']);

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-05-25');
});

// --- InvoiceNinja date placeholders ---

it('resolves InvoiceNinja date placeholders relative to the invoice date', function (string $text, string $date, string $expected): void {
    expect(app(RecurringInvoiceService::class)->resolveDatePlaceholders($text, Carbon::parse($date)))->toBe($expected);
})->with([
    'month plus one' => ['VPS100: SSD 100 Cloud VPS for :MONTH+1', '2026-10-26', 'VPS100: SSD 100 Cloud VPS for November'],
    'month and year' => ['Managed WordPress web hosting :MONTH+1 :YEAR', '2026-10-26', 'Managed WordPress web hosting November 2026'],
    'year range' => ['Renewal from :MONTH :YEAR to :MONTH :YEAR+1', '2026-10-20', 'Renewal from October 2026 to October 2027'],
    'year plus two' => ['from 15/01/:YEAR+1 to 14/01/:YEAR+2', '2026-12-10', 'from 15/01/2027 to 14/01/2028'],
    'monthyear rolls the year' => ['Hosting :MONTHYEAR+1', '2026-12-20', 'Hosting January 2027'],
    'month minus one' => ['Usage for :MONTH-1', '2026-01-25', 'Usage for December'],
    'month end does not overflow' => [':MONTH+1', '2026-01-31', 'February'],
    'no placeholders' => ['Plain description', '2026-10-26', 'Plain description'],
]);

it('writes resolved placeholders into generated invoice lines and notes', function (): void {
    Mail::fake();

    $template = RecurringInvoice::create([
        'client_id' => recurringClient()->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 26,
        'start_date' => '2026-01-26',
        'next_invoice_date' => '2026-10-26',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
        'notes' => 'Service period :MONTH+1 :YEAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => 'VPS100: SSD 100 Cloud VPS for :MONTH+1',
        'quantity' => 1,
        'unit_price' => 450,
        'discount_percent' => 0,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->lines->first()->description)->toBe('VPS100: SSD 100 Cloud VPS for November')
        ->and($doc->notes)->toBe('Service period November 2026')
        ->and($template->fresh()->lines->first()->description)->toBe('VPS100: SSD 100 Cloud VPS for :MONTH+1');
});

// --- "Generating this month" filter ---

function filterTemplate(string $name, string $nextDate, RecurringInvoiceStatus $status = RecurringInvoiceStatus::Active): RecurringInvoice
{
    $client = app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => $name,
        'status' => 'active',
    ], ['client']);

    return RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-01-01',
        'next_invoice_date' => $nextDate,
        'status' => $status,
        'currency' => 'ZAR',
    ]);
}

it('lists only active templates a run this month would generate', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    // Clock is frozen at 2026-05-15.
    filterTemplate('Due Early May Ltd', '2026-05-03');
    filterTemplate('Due Month End Ltd', '2026-05-31');
    filterTemplate('Overdue April Ltd', '2026-04-20');
    filterTemplate('Due June Ltd', '2026-06-01');
    filterTemplate('Paused May Ltd', '2026-05-10', RecurringInvoiceStatus::Paused);
    filterTemplate('Completed May Ltd', '2026-05-10', RecurringInvoiceStatus::Completed);

    Livewire::test('pages.recurring-invoices.index')
        ->assertSee('Generating this month')
        ->assertSee('Due June Ltd')
        ->assertSee('Paused May Ltd')
        ->set('filterThisMonth', true)
        ->assertSee('Due Early May Ltd')
        ->assertSee('Due Month End Ltd')
        ->assertSee('Overdue April Ltd')
        ->assertDontSee('Due June Ltd')
        ->assertDontSee('Paused May Ltd')
        ->assertDontSee('Completed May Ltd');
});

it('matches exactly what the generation command would produce this month', function (): void {
    filterTemplate('Due Month End Ltd', '2026-05-31');
    filterTemplate('Due June Ltd', '2026-06-01');

    Carbon::setTestNow('2026-05-31 23:30:00');

    expect(RecurringInvoice::generatingThisMonth()->count())->toBe(1);

    Carbon::setTestNow('2026-06-01 00:30:00');

    expect(RecurringInvoice::generatingThisMonth()->count())->toBe(2);
});

it('keeps the this-month filter across page loads and can be switched off', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    filterTemplate('Due June Ltd', '2026-06-01');

    Livewire::test('pages.recurring-invoices.index')
        ->set('filterThisMonth', true)
        ->assertDontSee('Due June Ltd');

    Livewire::test('pages.recurring-invoices.index')
        ->assertSet('filterThisMonth', true)
        ->assertDontSee('Due June Ltd')
        ->set('filterThisMonth', false)
        ->assertSee('Due June Ltd');
});

// --- Bulk selection and bulk edit ---

function bulkUser(): User
{
    return riUserWith(['recurring-invoices-view-any', 'recurring-invoices-update']);
}

it('bulk edits only the selected templates and moves their schedule anchor', function (): void {
    $this->actingAs(bulkUser());

    $a = filterTemplate('Bulk A Ltd', '2026-05-10');
    $b = filterTemplate('Bulk B Ltd', '2026-05-20');
    $untouched = filterTemplate('Bulk C Ltd', '2026-05-25');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$a->id, $b->id])
        ->call('openBulkEdit')
        ->assertSet('showBulkEdit', true)
        ->set('bulkStatus', 'paused')
        ->set('bulkNextDate', '2026-07-01')
        ->call('applyBulkEdit')
        ->assertHasNoErrors()
        ->assertSet('showBulkEdit', false)
        ->assertSet('selectedIds', []);

    foreach ([$a, $b] as $template) {
        $template->refresh();

        expect($template->status)->toBe(RecurringInvoiceStatus::Paused)
            ->and($template->next_invoice_date->toDateString())->toBe('2026-07-01')
            ->and($template->next_period_anchor->toDateString())->toBe('2026-07-01')
            ->and(Activity::forSubject($template)->forEvent(ActivityEvent::Updated)->count())->toBe(1);
    }

    $untouched->refresh();

    expect($untouched->status)->toBe(RecurringInvoiceStatus::Active)
        ->and($untouched->next_invoice_date->toDateString())->toBe('2026-05-25');
});

it('leaves fields set to "no change" alone', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');
    $template->update(['auto_send' => true]);

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->set('bulkNextDate', '2026-08-15')
        ->call('applyBulkEdit')
        ->assertHasNoErrors();

    $template->refresh();

    expect($template->next_invoice_date->toDateString())->toBe('2026-08-15')
        ->and($template->status)->toBe(RecurringInvoiceStatus::Active)
        ->and($template->auto_send)->toBeTrue()
        ->and($template->payment_term_id)->toBeNull();
});

it('applies to every template matching the active filter across pages, and nothing else', function (): void {
    $this->actingAs(bulkUser());

    // Clock is frozen at 2026-05-15: five are due this month, two are not.
    $due = collect(range(1, 5))->map(fn (int $n) => filterTemplate("Due {$n} Ltd", '2026-05-'.str_pad((string) ($n + 10), 2, '0', STR_PAD_LEFT)));
    $later = filterTemplate('Later Ltd', '2026-06-01');
    $paused = filterTemplate('Paused Ltd', '2026-05-12', RecurringInvoiceStatus::Paused);

    Livewire::test('pages.recurring-invoices.index')
        ->set('perPage', 2)
        ->set('filterThisMonth', true)
        ->call('markSelectAllFiltered')
        ->assertSee('All 5 templates selected')
        ->call('openBulkEdit')
        ->set('bulkNextDate', '2026-09-01')
        ->call('applyBulkEdit')
        ->assertHasNoErrors();

    expect($due->every(fn (RecurringInvoice $t) => $t->fresh()->next_invoice_date->toDateString() === '2026-09-01'))->toBeTrue()
        ->and($later->fresh()->next_invoice_date->toDateString())->toBe('2026-06-01')
        ->and($paused->fresh()->next_invoice_date->toDateString())->toBe('2026-05-12');
});

it('clears the selection when the list is filtered differently', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->set('filterStatus', 'active')
        ->assertSet('selectedIds', []);

    Livewire::test('pages.recurring-invoices.index')
        ->call('markSelectAllFiltered')
        ->set('search', 'Bulk')
        ->assertSet('selectAllFiltered', false);

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->set('filterThisMonth', true)
        ->assertSet('selectedIds', []);
});

it('selects and deselects a whole page', function (): void {
    $this->actingAs(bulkUser());

    $a = filterTemplate('Bulk A Ltd', '2026-05-10');
    $b = filterTemplate('Bulk B Ltd', '2026-05-11');

    Livewire::test('pages.recurring-invoices.index')
        ->call('toggleSelectPage', [$a->id, $b->id])
        ->assertSet('selectedIds', [$a->id, $b->id])
        ->assertSee('2 selected')
        ->call('toggleSelectPage', [$a->id, $b->id])
        ->assertSet('selectedIds', []);
});

it('requires at least one change', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->call('applyBulkEdit')
        ->assertHasErrors(['bulkEdit'])
        ->assertSet('showBulkEdit', true);

    expect($template->fresh()->next_invoice_date->toDateString())->toBe('2026-05-10');
});

it('rejects invalid bulk values', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->set('bulkStatus', 'completed')
        ->set('bulkNextDate', 'not a date')
        ->set('bulkPaymentTermId', (string) Str::uuid())
        ->set('bulkAutoSend', 'maybe')
        ->call('applyBulkEdit')
        ->assertHasErrors(['bulkStatus', 'bulkNextDate', 'bulkPaymentTermId', 'bulkAutoSend']);

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Active);
});

it('sets and clears the payment term in bulk', function (): void {
    $this->actingAs(bulkUser());

    $term = PaymentTerm::create(['name' => '30 Days', 'rule' => PaymentTermRule::DaysAfterInvoice, 'days' => 30]);
    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->set('bulkPaymentTermId', $term->id)
        ->call('applyBulkEdit')
        ->assertHasNoErrors();

    expect($template->fresh()->payment_term_id)->toBe($term->id);

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->set('bulkPaymentTermId', 'none')
        ->call('applyBulkEdit')
        ->assertHasNoErrors();

    expect($template->fresh()->payment_term_id)->toBeNull();
});

it('forbids bulk edit without update permission and changes nothing', function (): void {
    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->call('openBulkEdit')
        ->assertForbidden();

    // The action is callable straight from the browser, so it must refuse on its own.
    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->set('bulkStatus', 'paused')
        ->call('applyBulkEdit')
        ->assertForbidden();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Active);
});

it('ignores tampered ids and only changes templates that exist', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id, 'not-a-uuid', (string) Str::uuid(), "' OR 1=1 --"])
        ->set('bulkStatus', 'paused')
        ->call('applyBulkEdit')
        ->assertHasNoErrors();

    expect($template->fresh()->status)->toBe(RecurringInvoiceStatus::Paused)
        ->and(RecurringInvoice::count())->toBe(1);
});

it('shows the bulk bar and a checkbox column only when appropriate', function (): void {
    $this->actingAs(bulkUser());

    $template = filterTemplate('Bulk A Ltd', '2026-05-10');

    Livewire::test('pages.recurring-invoices.index')
        ->assertDontSeeHtml('wire:click="openBulkEdit"')
        ->set('selectedIds', [$template->id])
        ->assertSeeHtml('wire:click="openBulkEdit"')
        ->assertSee('1 selected');

    $this->actingAs(riUserWith(['recurring-invoices-view-any']));

    Livewire::test('pages.recurring-invoices.index')
        ->set('selectedIds', [$template->id])
        ->assertSee('1 selected')
        ->assertDontSeeHtml('wire:click="openBulkEdit"');
});

it('carries a multi-line template line description onto the generated invoice', function (): void {
    Mail::fake();

    $client = recurringClient();
    $template = RecurringInvoice::create([
        'client_id' => $client->id,
        'frequency' => RecurringFrequency::Monthly,
        'billing_period_day' => 1,
        'start_date' => '2026-05-01',
        'next_invoice_date' => '2026-05-01',
        'status' => RecurringInvoiceStatus::Active,
        'currency' => 'ZAR',
    ]);
    $template->lines()->create([
        'line_number' => 1,
        'description' => "Hosting\nSupport hours included",
        'quantity' => 1,
        'unit_price' => 500,
        'discount_percent' => 0,
        'tax_rate' => 15,
    ]);

    $doc = app(RecurringInvoiceService::class)->generateFromTemplate($template);

    expect($doc->lines()->sole()->description)->toBe("Hosting\nSupport hours included");
});
