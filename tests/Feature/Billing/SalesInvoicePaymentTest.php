<?php

use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentRelationship;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Services\PartyService;
use Livewire\Livewire;

function sipClient()
{
    return app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Payment Test Client Ltd',
        'trading_name' => 'Payment Test Client',
        'status' => 'active',
    ], ['client']);
}

function sipSentInvoice($client = null): Document
{
    $client ??= sipClient();
    $doc = app(BillingService::class)->createDraft($client, ['issue_date' => now()->toDateString()]);

    $doc->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'quantity' => 1,
        'unit_price' => 1000.00,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 0,
    ]);
    $doc->recalculateTotals();
    app(DocumentService::class)->markAsSent($doc, User::factory()->create());

    return $doc->fresh();
}

it('still rejects an overpayment recorded directly against an invoice', function () {
    $invoice = sipSentInvoice(); // total 1000.00

    expect(fn () => app(DocumentService::class)->recordPayment($invoice, 1500.00, now()))
        ->toThrow(InvalidArgumentException::class, 'exceeds the balance due');

    $fresh = $invoice->fresh();
    expect((float) $fresh->amount_paid)->toBe(0.0)
        ->and($fresh->status)->toBe('sent');
});

it('accepts an overpayment: the invoice is paid and the excess is held as credit', function () {
    $invoice = sipSentInvoice(); // total 1000.00

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 1500.00,
        'date' => '2026-05-10',
    ], null);

    $fresh = $invoice->fresh();
    expect((float) $fresh->amount_paid)->toBe(1000.00)
        ->and((float) $fresh->balance_due)->toBe(0.0)
        ->and($fresh->status)->toBe('paid')
        // One payment document for the full amount received.
        ->and(Document::where('document_type', 'payment')->count())->toBe(1)
        ->and((float) $payment->total)->toBe(1500.00);

    $link = DocumentRelationship::where('child_document_id', $payment->id)
        ->where('relationship_type', 'payment_for')
        ->sole();

    expect($link->parent_document_id)->toBe($invoice->id)
        ->and((float) $link->amount)->toBe(1000.00);
});

it('does not hold a cent of credit for a one-cent overpayment', function () {
    $invoice = sipSentInvoice(); // total 1000.00

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 1000.01,
        'date' => '2026-05-10',
    ], null);

    $link = DocumentRelationship::where('child_document_id', $payment->id)->sole();

    expect((float) $link->amount)->toBe(1000.01)
        ->and($invoice->fresh()->status)->toBe('paid');
});

it('rejects a payment against an already paid invoice', function () {
    $invoice = sipSentInvoice();
    app(BillingService::class)->recordPayment($invoice, ['amount' => 1000.00, 'date' => '2026-05-10'], null);

    expect(fn () => app(BillingService::class)->recordPayment($invoice->fresh(), [
        'amount' => 50.00,
        'date' => '2026-05-11',
    ], null))->toThrow(RuntimeException::class, 'Cannot record payment against a paid invoice');

    // Rolled back: still just the one payment document.
    expect(Document::where('document_type', 'payment')->count())->toBe(1);
});

it('rejects a received amount below the amount allocated to invoices', function () {
    $invoice = sipSentInvoice();

    expect(fn () => app(BillingService::class)->recordPaymentForInvoices(
        [['invoice' => $invoice, 'amount' => 1000.00]],
        ['date' => '2026-05-10', 'received_amount' => 900.00],
    ))->toThrow(InvalidArgumentException::class, 'cannot be less');
});

it('rejects a zero or negative payment amount', function () {
    $invoice = sipSentInvoice();

    expect(fn () => app(BillingService::class)->recordPayment($invoice, [
        'amount' => 0.0,
        'date' => '2026-05-10',
    ], null))->toThrow(InvalidArgumentException::class, 'greater than zero');

    expect(fn () => app(BillingService::class)->recordPayment($invoice, [
        'amount' => -50.0,
        'date' => '2026-05-10',
    ], null))->toThrow(InvalidArgumentException::class, 'greater than zero');

    expect(Document::where('document_type', 'payment')->count())->toBe(0);
});

it('creates a payment document linked to the invoice', function () {
    $invoice = sipSentInvoice();

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => '2026-05-10',
        'reference' => 'EFT-001',
    ], null);

    $this->assertDatabaseHas('documents', [
        'document_type' => 'payment',
        'direction' => 'inbound',
        'party_id' => $invoice->party_id,
        'reference' => 'EFT-001',
    ]);

    $payment = Document::where('document_type', 'payment')->latest()->first();

    $this->assertDatabaseHas('document_relationships', [
        'parent_document_id' => $invoice->id,
        'child_document_id' => $payment->id,
        'relationship_type' => 'payment_for',
    ]);
});

it('sets receivable_account_id on the payment document so AR is credited in reports', function () {
    $invoice = sipSentInvoice();
    $invoice->update(['receivable_account_id' => Account::factory()->create()->id]);

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 250.00,
        'date' => '2026-05-10',
    ], null);

    $payment = Document::where('document_type', 'payment')->latest()->first();

    expect($payment->receivable_account_id)->toBe($invoice->fresh()->receivable_account_id)
        ->and($payment->receivable_account_id)->not->toBeNull();
});

it('updates invoice amount_paid and balance_due', function () {
    $invoice = sipSentInvoice();

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 600.00,
        'date' => '2026-05-10',
    ], null);

    $invoice->refresh();

    expect((float) $invoice->amount_paid)->toBe(600.0)
        ->and((float) $invoice->balance_due)->toBe(400.0);
});

it('transitions invoice to partially_paid on partial payment', function () {
    $invoice = sipSentInvoice();

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 400.00,
        'date' => '2026-05-10',
    ], null);

    expect($invoice->fresh()->status)->toBe('partially_paid');
});

it('transitions invoice to paid when balance is cleared', function () {
    $invoice = sipSentInvoice();

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 1000.00,
        'date' => '2026-05-10',
    ], null);

    expect($invoice->fresh()->status)->toBe('paid');
});

it('allows multiple partial payments', function () {
    $invoice = sipSentInvoice();

    app(BillingService::class)->recordPayment($invoice, ['amount' => 400.00, 'date' => '2026-05-10'], null);
    app(BillingService::class)->recordPayment($invoice->fresh(), ['amount' => 600.00, 'date' => '2026-05-15'], null);

    $invoice->refresh();

    expect((float) $invoice->amount_paid)->toBe(1000.0)
        ->and((float) $invoice->balance_due)->toBe(0.0)
        ->and($invoice->status)->toBe('paid');

    expect(
        DocumentRelationship::where('parent_document_id', $invoice->id)
            ->where('relationship_type', 'payment_for')
            ->count()
    )->toBe(2);
});

it('throws when recording payment against a draft invoice', function () {
    $client = sipClient();
    $draft = app(BillingService::class)->createDraft($client, ['issue_date' => now()->toDateString()]);

    expect(fn () => app(BillingService::class)->recordPayment($draft, [
        'amount' => 100.00,
        'date' => now()->toDateString(),
    ], null))->toThrow(RuntimeException::class);
});

it('throws when recording payment against a fully credited invoice', function () {
    $invoice = sipSentInvoice();
    $actor = User::factory()->create();
    $svc = app(DocumentService::class);

    $creditNote = $svc->createCreditNoteFromInvoice($invoice, $actor);
    $svc->issueCreditNote($creditNote->fresh(), $actor);
    $svc->applyCreditNote($creditNote->fresh(), $invoice->fresh(), $actor);

    expect($invoice->fresh()->status)->toBe('paid');

    expect(fn () => app(BillingService::class)->recordPayment($invoice->fresh(), [
        'amount' => 100.00,
        'date' => now()->toDateString(),
    ], null))->toThrow(RuntimeException::class);
});

it('opens payment modal with balance pre-filled', function () {
    $invoice = sipSentInvoice();
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openPaymentModal')
        ->assertSet('showPaymentModal', true)
        ->assertSet('paymentForm.amount', '1000.00');
});

it('records payment through the Volt UI', function () {
    $invoice = sipSentInvoice();
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openPaymentModal')
        ->set('paymentForm.amount', '1000.00')
        ->set('paymentForm.date', now()->toDateString())
        ->set('paymentForm.reference', 'EFT-XYZ')
        ->call('submitPayment')
        ->assertSet('showPaymentModal', false);

    expect($invoice->fresh()->status)->toBe('paid');
});

it('records an overpayment through the UI and tells the user how it will be split', function () {
    $invoice = sipSentInvoice(); // total 1000.00
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openPaymentModal')
        ->set('paymentForm.amount', '1250.00')
        ->assertSee('is held as credit for the client')
        ->set('paymentForm.date', now()->toDateString())
        ->call('submitPayment')
        ->assertHasNoErrors()
        ->assertSet('showPaymentModal', false);

    expect($invoice->fresh()->status)->toBe('paid')
        ->and((float) Document::where('document_type', 'payment')->sole()->total)->toBe(1250.00);
});

it('forbids recording payment without permission', function () {
    $invoice = sipSentInvoice();
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openPaymentModal')
        ->assertForbidden();
});
