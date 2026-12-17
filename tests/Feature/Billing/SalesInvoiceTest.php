<?php

use App\Exceptions\InvalidDocumentStateException;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentLine;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\PaymentTerm;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Services\PartyService;
use App\Modules\Core\Settings\CompanySettings;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function (): void {
    BillingEmailTemplate::firstOrCreate(
        ['type' => 'invoice', 'name' => 'Default Invoice'],
        ['subject' => 'Invoice {{invoice_number}}', 'body' => '<p>Please find your invoice attached.</p>', 'enabled' => true],
    );
});

function siUserWith(array $permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

function siClient(): Party
{
    return app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Test Client Ltd',
        'trading_name' => 'Test Client',
        'status' => 'active',
    ], ['client']);
}

/**
 * Given a distinctive high document_number — plain small numbers (1, 2, 3, ...)
 * collide with incidental digits elsewhere on the rendered page (tab badge counts,
 * wire:id hashes), making assertSee/assertDontSee on them unreliable.
 */
function siDraft(?Party $client = null): Document
{
    $client ??= siClient();

    $doc = app(BillingService::class)->createDraft($client, [
        'issue_date' => now()->toDateString(),
    ]);
    $doc->update(['document_number' => (string) random_int(100000, 999999)]);

    return $doc;
}

// --- Access ---

it('redirects unauthenticated users to login', function (): void {
    $this->get('/sales-invoices')->assertRedirect('/login');
});

it('forbids users without documents-view-any', function (): void {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages.sales-invoices.index')->assertForbidden();
});

it('renders the sales invoices page', function (): void {
    $this->actingAs(siUserWith(['documents-view-any']));

    Livewire::test('pages.sales-invoices.index')
        ->assertOk()
        ->assertSee('Sales Invoices');
});

it('shows the outstanding balance column', function (): void {
    $invoice = siDraft();
    $invoice->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'quantity' => 1,
        'unit_price' => 1000.00,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 0,
    ]);
    $invoice->recalculateTotals();
    app(DocumentService::class)->markAsSent($invoice, User::factory()->create());
    app(BillingService::class)->recordPayment($invoice->fresh(), ['amount' => 400.00, 'date' => now()->toDateString()], null);

    $this->actingAs(siUserWith(['documents-view-any']));

    Livewire::test('pages.sales-invoices.index')
        ->assertOk()
        ->assertSee('600.00'); // balance_due after a 400 payment on a 1000 invoice
});

it('filters to unpaid invoices (sent + partially_paid combined)', function (): void {
    $sent = siDraft();
    $sent->lines()->create(['line_number' => 1, 'type' => 'service', 'description' => 'A', 'quantity' => 1, 'unit_price' => 100, 'discount_percent' => 0, 'discount_amount' => 0, 'tax_rate' => 0]);
    $sent->recalculateTotals();
    app(DocumentService::class)->markAsSent($sent, User::factory()->create());

    $paid = siDraft();
    $paid->lines()->create(['line_number' => 1, 'type' => 'service', 'description' => 'B', 'quantity' => 1, 'unit_price' => 200, 'discount_percent' => 0, 'discount_amount' => 0, 'tax_rate' => 0]);
    $paid->recalculateTotals();
    app(DocumentService::class)->markAsSent($paid, User::factory()->create());
    app(BillingService::class)->recordPayment($paid->fresh(), ['amount' => 200.00, 'date' => now()->toDateString()], null);

    $this->actingAs(siUserWith(['documents-view-any']));

    $component = Livewire::test('pages.sales-invoices.index')->set('statusFilter', 'unpaid');

    $component->assertSee($sent->document_number)
        ->assertDontSee($paid->document_number);
});

// --- BillingService::createDraft ---

it('creates a draft document', function (): void {
    $client = siClient();

    $doc = app(BillingService::class)->createDraft($client, [
        'issue_date' => '2026-05-01',
    ]);

    expect($doc)->toBeInstanceOf(Document::class)
        ->and($doc->document_type)->toBe('sales_invoice')
        ->and($doc->direction)->toBe('outbound')
        ->and($doc->status)->toBe('draft')
        ->and($doc->party_id)->toBe($client->id)
        ->and($doc->issue_date->toDateString())->toBe('2026-05-01');
});

it('resolves payment term from client default', function (): void {
    $client = siClient();
    $term = PaymentTerm::factory()->daysAfterInvoice(30)->create(['name' => '30 Days']);

    $rel = $client->relationships()->where('relationship_type', 'client')->first();
    $rel->mergeMetadata(['payment_term_id' => $term->id]);

    $doc = app(BillingService::class)->createDraft($client, ['issue_date' => '2026-05-01']);

    expect($doc->payment_term_id)->toBe($term->id)
        ->and($doc->due_date->toDateString())->toBe('2026-05-31');
});

it('explicit term overrides the client default', function (): void {
    $client = siClient();
    $clientTerm = PaymentTerm::factory()->daysAfterInvoice(30)->create(['name' => '30 Days']);
    $explicitTerm = PaymentTerm::factory()->daysAfterInvoice(7)->create(['name' => '7 Days']);

    $rel = $client->relationships()->where('relationship_type', 'client')->first();
    $rel->mergeMetadata(['payment_term_id' => $clientTerm->id]);

    $doc = app(BillingService::class)->createDraft($client, [
        'issue_date' => '2026-05-01',
        'payment_term_id' => $explicitTerm->id,
    ]);

    expect($doc->payment_term_id)->toBe($explicitTerm->id)
        ->and($doc->due_date->toDateString())->toBe('2026-05-08');
});

// --- Lines ---

it('updates document totals when a line is added', function (): void {
    $doc = siDraft();

    $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'quantity' => 1,
        'unit_price' => 1000.00,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 15.00,
    ]);

    $doc->refresh();
    expect($doc->subtotal)->toBe('1000.00')
        ->and($doc->tax_total)->toBe('150.00')
        ->and($doc->total)->toBe('1150.00');
});

// --- Status transitions ---

it('send transitions invoice to sent', function (): void {
    Mail::fake();

    $client = siClient();
    $personParty = app(PartyService::class)->createPerson([
        'first_name' => 'Billing',
        'last_name' => 'Contact',
        'email' => 'billing@client.com',
        'status' => 'active',
    ]);
    $client->assignContact($personParty->person, ['role' => 'billing', 'receives_invoices' => true, 'is_active' => true]);

    $doc = siDraft($client);
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'can-send-sales-invoices']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('openSendModal')
        ->call('confirmSend');

    expect($doc->fresh()->status)->toBe('sent');
});

it('fresh user lacks can-send-sales-invoices', function (): void {
    expect(User::factory()->create()->can('can-send-sales-invoices'))->toBeFalse();
});

it('cannot void a sent invoice — a credit note is the only reversal', function (): void {
    $doc = siDraft();
    $actor = User::factory()->create();
    app(DocumentService::class)->markAsSent($doc, $actor);

    expect(method_exists(DocumentService::class, 'voidDocument'))->toBeFalse();

    // The transition map has no 'voided' entry for any status any more —
    // reach it via reflection since transition() is protected, guarding
    // against the map quietly growing a 'voided' entry back in.
    $svc = app(DocumentService::class);
    $transition = new ReflectionMethod($svc, 'transition');
    $transition->setAccessible(true);

    expect(fn () => $transition->invoke($svc, $doc->fresh(), 'voided', $actor, 'attempted void'))
        ->toThrow(InvalidDocumentStateException::class);
});

it('cannot delete a sent invoice — only a never-issued draft can be deleted', function (): void {
    $doc = siDraft();
    $actor = User::factory()->create();
    app(DocumentService::class)->markAsSent($doc, $actor);

    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-delete']));

    $component = Livewire::test('pages.sales-invoices.index')->call('openDetail', $doc->id);

    expect(fn () => $component->call('confirmDelete'))
        ->toThrow(InvalidDocumentStateException::class);

    expect($doc->fresh())->not->toBeNull();
});

it('issues a credit note from a sent invoice, copying its lines', function (): void {
    $client = siClient();
    $doc = siDraft($client);
    $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'quantity' => 2,
        'unit_price' => 500.00,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 0,
    ]);
    $doc->recalculateTotals();

    $actor = User::factory()->create();
    app(DocumentService::class)->markAsSent($doc->fresh(), $actor);

    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-create']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('createCreditNoteForInvoice')
        ->assertRedirect();

    $creditNote = Document::where('document_type', 'credit_note')->where('party_id', $client->id)->sole();

    expect($creditNote->status)->toBe('draft')
        ->and((float) $creditNote->total)->toBe(1000.0)
        ->and($creditNote->lines)->toHaveCount(1)
        ->and((float) $doc->fresh()->total)->toBe(1000.0); // the invoice itself is untouched
});

// --- Create via Volt UI ---

it('creates an invoice through the Volt UI', function (): void {
    $client = siClient();
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-create']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openCreate')
        ->assertSet('showCreateModal', true)
        ->set('createForm.party_id', $client->id)
        ->set('createForm.issue_date', '2026-05-01')
        ->call('createInvoice')
        ->assertSet('showCreateModal', false)
        ->assertSet('showDetail', true);

    $this->assertDatabaseHas('documents', [
        'document_type' => 'sales_invoice',
        'party_id' => $client->id,
    ]);

    $doc = Document::where('document_type', 'sales_invoice')->where('party_id', $client->id)->sole();
    expect($doc->status)->toBe('draft');
});

// --- Multi-line line descriptions ---

it('saves a multi-line description added to a draft invoice line', function (): void {
    $doc = siDraft();
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-update']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('openAddLine')
        ->assertSeeHtml('<textarea')
        ->set('newLine.description', "Website retainer\nNovember 2026\nIncludes hosting")
        ->set('newLine.unit_price', '100')
        ->call('saveNewLine');

    expect($doc->lines()->sole()->description)->toBe("Website retainer\nNovember 2026\nIncludes hosting");
});

it('edits a draft invoice line description in a textarea and keeps the line breaks', function (): void {
    $doc = siDraft();
    $line = $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Old',
        'quantity' => 1,
        'unit_price' => 100,
        'discount_percent' => 0,
        'discount_amount' => 0,
    ]);
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-update']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('editLine', $line->id)
        ->assertSeeHtml('<textarea')
        ->set('editingLine.description', "First\nSecond")
        ->call('saveLine');

    expect($line->fresh()->description)->toBe("First\nSecond");
});

it('shows line breaks in a saved line description', function (): void {
    $doc = siDraft();
    $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => "First\nSecond",
        'quantity' => 1,
        'unit_price' => 100,
        'discount_percent' => 0,
        'discount_amount' => 0,
    ]);
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertSeeHtml('whitespace-pre-line');
});

it('rejects a line description over 1000 characters', function (): void {
    $doc = siDraft();
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-update']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('openAddLine')
        ->set('newLine.description', str_repeat('a', 1001))
        ->set('newLine.unit_price', '100')
        ->call('saveNewLine')
        ->assertHasErrors(['newLine.description']);
});

it('hides the tax column when the company has no VAT number and no line carries tax', function (): void {
    $company = app(CompanySettings::class);
    $company->tax_number = '';
    $company->save();

    $doc = siDraft();
    $doc->lines()->create([
        'line_number' => 1, 'type' => 'service', 'description' => 'Fee', 'quantity' => 1,
        'unit_price' => 100, 'discount_percent' => 0, 'discount_amount' => 0, 'tax_rate' => 0,
    ]);
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-update']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertDontSee('Tax%');

    $company->tax_number = '4540254788';
    $company->save();

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertSee('Tax%');
});

it('shows and edits unit prices to two decimals', function (): void {
    expect(DocumentLine::formatPrice('300.0000'))->toBe('300.00')
        ->and(DocumentLine::formatPrice('1234.5000', true))->toBe('1,234.50')
        ->and(DocumentLine::formatPrice('0.0125'))->toBe('0.01');

    $doc = siDraft();
    $line = $doc->lines()->create([
        'line_number' => 1, 'type' => 'service', 'description' => 'Fee', 'quantity' => 10,
        'unit_price' => 300, 'discount_percent' => 0, 'discount_amount' => 0,
    ]);
    $this->actingAs(siUserWith(['documents-view-any', 'documents-view', 'documents-update']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertSee('300.00')
        ->assertDontSee('300.0000')
        ->call('editLine', $line->id)
        ->assertSet('editingLine.unit_price', '300.00');
});

it('rounds line quantity and unit price to two decimals so line_total matches what is stored', function (): void {
    $doc = siDraft();
    $line = $doc->lines()->create([
        'line_number' => 1, 'type' => 'service', 'description' => 'Fee', 'quantity' => 0.254,
        'unit_price' => 86.9565, 'discount_percent' => 0, 'discount_amount' => 0,
    ]);

    $line->refresh();
    expect((float) $line->quantity)->toBe(0.25)
        ->and((float) $line->unit_price)->toBe(86.96)
        ->and((float) $line->line_total)->toBe(round(0.25 * 86.96, 2));
});
