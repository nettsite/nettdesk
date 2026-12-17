<?php

use App\Exceptions\InvalidDocumentStateException;
use App\Exceptions\PostedDocumentImmutableException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Services\InvoiceEmailTemplateService;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentActivity;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->user->givePermissionTo(['documents-view-any', 'documents-view', 'documents-update']);
    $this->actingAs($this->user);

    $this->ar = Account::factory()->create(['code' => '1100', 'allow_direct_posting' => true]);
    $this->income = Account::factory()->create(['code' => '4000', 'allow_direct_posting' => true]);

    BillingEmailTemplate::firstOrCreate(
        ['type' => 'invoice', 'name' => 'Default Invoice'],
        ['subject' => 'Invoice {{invoice_number}}', 'body' => '<p>Please find your invoice attached.</p>', 'enabled' => true],
    );
});

function amendableInvoice(object $test, float $unitPrice = 100): Document
{
    $doc = Document::create([
        'document_type' => 'sales_invoice',
        'direction' => 'outbound',
        'status' => 'draft',
        'issue_date' => now()->toDateString(),
        'currency' => 'ZAR',
        'exchange_rate' => 1.0,
        'source' => 'manual',
        'receivable_account_id' => $test->ar->id,
    ]);

    $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Retainer',
        'account_id' => $test->income->id,
        'quantity' => 1,
        'unit_price' => $unitPrice,
        'tax_rate' => null,
    ]);

    app(DocumentService::class)->markAsSent($doc->fresh(), $test->user);

    return $doc->fresh();
}

function inLedger(Document $doc): bool
{
    return DB::table('postings')->where('document_id', $doc->id)->exists();
}

it('reopens a sent, unpaid invoice as a draft, marks it amended and logs the audit trail', function (): void {
    $doc = amendableInvoice($this);
    $number = $doc->document_number;

    expect($doc->canBeAmended())->toBeTrue()
        ->and(inLedger($doc))->toBeTrue();

    app(DocumentService::class)->amend($doc, $this->user);

    $doc->refresh();
    expect($doc->status)->toBe('draft')
        ->and($doc->amended_at->toDateString())->toBe(now()->toDateString())
        ->and($doc->document_number)->toBe($number)
        ->and(inLedger($doc))->toBeFalse();

    $activity = DocumentActivity::where('document_id', $doc->id)->where('activity_type', 'amended')->sole();
    expect($activity->metadata['previous_total'])->toBe('100.00');
});

it('lets lines be added, edited and removed after amending, then re-sends into the ledger with new totals', function (): void {
    $doc = amendableInvoice($this);
    app(DocumentService::class)->amend($doc, $this->user);

    $doc->lines()->create([
        'line_number' => 2, 'type' => 'service', 'description' => 'Missed item', 'account_id' => $this->income->id,
        'quantity' => 1, 'unit_price' => 50, 'tax_rate' => null,
    ]);
    $doc->lines()->where('line_number', 1)->first()->update(['unit_price' => 120]);

    expect($doc->fresh()->total)->toBe('170.00');

    $doc->lines()->where('line_number', 2)->first()->delete();
    expect($doc->fresh()->total)->toBe('120.00');

    app(DocumentService::class)->markAsSent($doc->fresh(), $this->user);

    $doc->refresh();
    expect($doc->status)->toBe('sent')
        ->and($doc->total)->toBe('120.00')
        ->and((float) DB::table('postings')->where('document_id', $doc->id)->sum('debit'))->toBe(120.0);
});

it('still blocks edits on a sent invoice that has not been amended', function (): void {
    $doc = amendableInvoice($this);

    expect(fn () => $doc->lines()->first()->update(['unit_price' => 1]))
        ->toThrow(PostedDocumentImmutableException::class);
});

it('refuses to amend an invoice that is not sent, or has a payment or credit applied', function (): void {
    $svc = app(DocumentService::class);

    $draft = amendableInvoice($this);
    $svc->amend($draft, $this->user);
    expect(fn () => $svc->amend($draft->fresh(), $this->user))->toThrow(InvalidDocumentStateException::class);

    $part = amendableInvoice($this);
    $svc->recordPayment($part, 40.0, now());
    expect($part->fresh()->status)->toBe('partially_paid')
        ->and(fn () => $svc->amend($part->fresh(), $this->user))->toThrow(InvalidDocumentStateException::class);

    $paid = amendableInvoice($this);
    $svc->recordPayment($paid, 100.0, now());
    expect(fn () => $svc->amend($paid->fresh(), $this->user))->toThrow(InvalidDocumentStateException::class);

    $credited = amendableInvoice($this);
    $credited->credits_applied = 10;
    $credited->saveQuietly();
    expect($credited->fresh()->canBeAmended())->toBeFalse()
        ->and(fn () => $svc->amend($credited->fresh(), $this->user))->toThrow(InvalidDocumentStateException::class);
});

it('prefixes the invoice email subject and shows the marker on the PDF only once amended', function (): void {
    $doc = amendableInvoice($this);
    $templates = app(InvoiceEmailTemplateService::class);

    expect($templates->render($doc, null)['subject'])->not->toContain('Amended')
        ->and(view('pdf.sales-invoice', ['invoice' => $doc, 'lines' => $doc->lines])->render())->not->toContain('Amended');

    app(DocumentService::class)->amend($doc, $this->user);
    $doc->refresh();

    expect($templates->render($doc, null)['subject'])->toStartWith('Amended: ')
        ->and(view('pdf.sales-invoice', ['invoice' => $doc, 'lines' => $doc->lines])->render())->toContain('Amended');
});

it('amends through the sales invoices page and hides the button when ineligible', function (): void {
    $doc = amendableInvoice($this);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertSee('Amend')
        ->call('amend')
        ->assertSee('Amended');

    expect($doc->fresh()->status)->toBe('draft');

    app(DocumentService::class)->markAsSent($doc->fresh(), $this->user);
    app(DocumentService::class)->recordPayment($doc->fresh(), 100.0, now());

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->assertDontSeeHtml('wire:click="amend"');
});

it('forbids amending without update permission', function (): void {
    $doc = amendableInvoice($this);
    $this->actingAs(User::factory()->create()->givePermissionTo(['documents-view-any', 'documents-view']));

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $doc->id)
        ->call('amend')
        ->assertForbidden();

    expect($doc->fresh()->status)->toBe('sent');
});

it('leaves the audit trail clean after an amend and re-send cycle', function (): void {
    $doc = amendableInvoice($this);
    app(DocumentService::class)->amend($doc, $this->user);
    app(DocumentService::class)->markAsSent($doc->fresh(), $this->user);

    $this->artisan('documents:verify-audit-trail')->assertSuccessful();
});
