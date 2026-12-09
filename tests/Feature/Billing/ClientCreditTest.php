<?php

use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Settings\BillingSettings;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Services\PartyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();

    foreach ([['invoice', 'Invoice'], ['receipt', 'Payment Receipt']] as [$type, $name]) {
        BillingEmailTemplate::firstOrCreate(
            ['type' => $type, 'name' => $name],
            ['subject' => 'Hello {{client_name}}', 'body' => '<p>Hi {{first_name}}</p>', 'enabled' => true],
        );
    }
});

function ccClient(string $name = 'Credit Client'): Party
{
    $client = app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => "{$name} Ltd",
        'trading_name' => $name,
        'status' => 'active',
    ], ['client']);

    $person = app(PartyService::class)->createPerson([
        'first_name' => 'Robin',
        'last_name' => 'Client',
        'email' => strtolower(str_replace(' ', '', $name)).'@client.com',
        'status' => 'active',
    ]);

    $client->assignContact($person->person, [
        'role' => 'billing',
        'receives_invoices' => true,
        'is_active' => true,
    ]);

    return $client;
}

function ccDraftInvoice(Party $client, float $amount): Document
{
    $invoice = app(BillingService::class)->createDraft($client, ['issue_date' => now()->toDateString()]);
    $invoice->update(['receivable_account_id' => $invoice->receivable_account_id ?? Account::factory()->create()->id]);
    $invoice->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'account_id' => Account::factory()->create()->id,
        'quantity' => 1,
        'unit_price' => $amount,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 0,
    ]);
    $invoice->recalculateTotals();

    return $invoice->fresh();
}

/** Records a payment of $paid against a new sent invoice of $invoiceAmount. */
function ccOverpay(Party $client, float $invoiceAmount, float $paid): Document
{
    $invoice = ccDraftInvoice($client, $invoiceAmount);
    app(DocumentService::class)->markAsSent($invoice, User::factory()->create());

    return app(BillingService::class)->recordPayment($invoice->fresh(), [
        'amount' => $paid,
        'date' => now()->toDateString(),
    ], null);
}

it('applies a smaller credit to the next invoice as a part payment when it is sent', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 700.00); // 200.00 credit

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    $next = $next->fresh();
    expect($next->status)->toBe('partially_paid')
        ->and((float) $next->amount_paid)->toBe(200.00)
        ->and((float) $next->balance_due)->toBe(100.00)
        ->and($payment->fresh()->heldCreditAmount())->toBe(0.0)
        ->and($next->activities()->where('activity_type', 'credit_applied')->exists())->toBeTrue();
});

it('marks the invoice paid when the credit covers it and carries the rest forward', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 1000.00); // 500.00 credit

    $second = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($second, null);

    expect($second->fresh()->status)->toBe('paid')
        ->and((float) $second->fresh()->balance_due)->toBe(0.0)
        ->and($payment->fresh()->heldCreditAmount())->toBe(200.00);

    $third = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($third, null);

    expect($third->fresh()->status)->toBe('partially_paid')
        ->and((float) $third->fresh()->amount_paid)->toBe(200.00)
        ->and($payment->fresh()->heldCreditAmount())->toBe(0.0);
});

it('leaves an invoice alone when the client has no credit', function (): void {
    $client = ccClient();

    $invoice = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($invoice, null);

    expect($invoice->fresh()->status)->toBe('sent')
        ->and((float) $invoice->fresh()->amount_paid)->toBe(0.0);
});

it('does not use another client\'s credit', function (): void {
    ccOverpay(ccClient('First Client'), 500.00, 700.00);

    $other = ccDraftInvoice(ccClient('Second Client'), 300.00);
    app(BillingService::class)->sendInvoice($other, null);

    expect($other->fresh()->status)->toBe('sent');
});

it('does not treat a payment recorded before allocation amounts existed as credit', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 700.00);
    $payment->parentDocuments()->updateExistingPivot($payment->parentDocuments()->first()->id, ['amount' => null]);

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    expect($next->fresh()->status)->toBe('sent');
});

it('shows the applied credit as paid to date on the invoice', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    $invoice = $next->fresh();
    $html = view('pdf.sales-invoice', ['invoice' => $invoice, 'lines' => $invoice->lines])->render();

    expect($invoice->getFirstMedia('invoice_pdf'))->not->toBeNull()
        ->and($html)->toContain('Paid to Date')->toContain('200.00')->toContain('100.00');
});

function ccSentInvoice(Party $client, float $amount): Document
{
    $invoice = ccDraftInvoice($client, $amount);
    app(DocumentService::class)->markAsSent($invoice, User::factory()->create());

    return $invoice->fresh();
}

function ccUserWhoCanRecordPayments(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);

    return $user;
}

it('reports the credit held for a client', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);

    expect(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(200.00)
        ->and(app(BillingService::class)->clientCreditBalance(ccClient('Other Client')->id, 'ZAR'))->toBe(0.0);
});

it('applies held credit to a chosen sent invoice', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 700.00); // 200.00 credit
    $chosen = ccSentInvoice($client, 300.00);

    $this->actingAs(ccUserWhoCanRecordPayments());

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $chosen->id)
        ->assertSee('Apply Credit')
        ->call('applyClientCredit')
        ->assertHasNoErrors();

    expect($chosen->fresh()->status)->toBe('partially_paid')
        ->and((float) $chosen->fresh()->balance_due)->toBe(100.00)
        ->and($payment->fresh()->heldCreditAmount())->toBe(0.0);
});

it('does not offer to apply credit when the client has none', function (): void {
    $chosen = ccSentInvoice(ccClient(), 300.00);

    $this->actingAs(ccUserWhoCanRecordPayments());

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $chosen->id)
        ->assertDontSee('Apply Credit');
});

it('forbids applying credit without permission', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);
    $chosen = ccSentInvoice($client, 300.00);

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $chosen->id)
        ->call('applyClientCredit')
        ->assertForbidden();

    expect($chosen->fresh()->status)->toBe('sent');
});

it('applies credit to a part-paid invoice up to its remaining balance', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 1000.00); // 500.00 credit
    $chosen = ccSentInvoice($client, 300.00);
    app(BillingService::class)->recordPayment($chosen, ['amount' => 100.00, 'date' => now()->toDateString()], null);

    $applied = app(BillingService::class)->applyClientCredit($chosen->fresh());

    expect($applied)->toBe(200.00)
        ->and($chosen->fresh()->status)->toBe('paid')
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(300.00);
});

function ccRefundData(array $extra = []): array
{
    return $extra + [
        'date' => now()->toDateString(),
        'reference' => 'REFUND-1',
        'contra_account_id' => Account::factory()->create()->id,
    ];
}

it('refunds part of the held credit as an outbound payment that debits the client\'s AR', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 700.00); // 200.00 credit
    $data = ccRefundData();

    $refunds = app(BillingService::class)->refundClientCredit($client->id, 150.00, $data);

    expect($refunds)->toHaveCount(1);

    $refund = $refunds[0];
    expect($refund->direction)->toBe('outbound')
        ->and((float) $refund->total)->toBe(150.00)
        ->and($refund->payable_account_id)->toBe($payment->receivable_account_id)
        ->and($refund->contra_account_id)->toBe($data['contra_account_id'])
        ->and($payment->fresh()->heldCreditAmount())->toBe(50.00)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(50.00);

    // Dr client AR, Cr bank, so the books balance and the AR credit is cleared.
    $postings = DB::table('postings')->where('document_id', $refund->id)->get();
    expect($postings)->toHaveCount(2)
        ->and((float) $postings->firstWhere('account_id', $payment->receivable_account_id)->debit)->toBe(150.00)
        ->and((float) $postings->firstWhere('account_id', $data['contra_account_id'])->credit)->toBe(150.00);
});

it('refunds the whole credit and leaves nothing to apply to the next invoice', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);

    app(BillingService::class)->refundClientCredit($client->id, 200.00, ccRefundData());

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    expect(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(0.0)
        ->and($next->fresh()->status)->toBe('sent');
});

it('refuses to refund more than the credit held', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);

    expect(fn () => app(BillingService::class)->refundClientCredit($client->id, 250.00, ccRefundData()))
        ->toThrow(InvalidArgumentException::class, 'exceeds the credit held');

    expect(Document::where('document_type', 'payment')->where('direction', 'outbound')->count())->toBe(0);
});

it('refuses a refund with no bank account', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);

    expect(fn () => app(BillingService::class)->refundClientCredit($client->id, 50.00, ['date' => now()->toDateString()]))
        ->toThrow(InvalidArgumentException::class, 'bank account');
});

it('draws a refund from the oldest payments first', function (): void {
    $client = ccClient();
    $first = ccOverpay($client, 500.00, 600.00); // 100.00 credit
    $second = ccOverpay($client, 500.00, 800.00); // 300.00 credit

    $refunds = app(BillingService::class)->refundClientCredit($client->id, 150.00, ccRefundData());

    expect($refunds)->toHaveCount(2)
        ->and($first->fresh()->heldCreditAmount())->toBe(0.0)
        ->and($second->fresh()->heldCreditAmount())->toBe(250.00);
});

it('refunds held credit through the invoice view', function (): void {
    $client = ccClient();
    $payment = ccOverpay($client, 500.00, 700.00);
    $invoice = ccSentInvoice($client, 300.00);

    $settings = app(BillingSettings::class);
    $settings->default_contra_account_id = Account::factory()->create()->id;
    $settings->save();

    $this->actingAs(ccUserWhoCanRecordPayments());

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->assertSee('Refund Credit')
        ->call('openRefundModal')
        ->assertSet('refundForm.amount', '200.00')
        ->set('refundForm.amount', '100.00')
        ->call('submitRefund')
        ->assertHasNoErrors()
        ->assertSet('showRefundModal', false);

    expect($payment->fresh()->heldCreditAmount())->toBe(100.00);
});

it('forbids refunding credit without permission', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00);
    $invoice = ccSentInvoice($client, 300.00);

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openRefundModal')
        ->assertForbidden();
});

function ccAppliedCreditNote(Document $invoice): Document
{
    $actor = User::factory()->create();
    $service = app(DocumentService::class);

    $creditNote = $service->createCreditNoteFromInvoice($invoice->fresh(), $actor);
    $service->issueCreditNote($creditNote->fresh(), $actor);
    $service->applyCreditNote($creditNote->fresh(), $invoice->fresh(), $actor);

    return $creditNote->fresh();
}

function ccPaidInvoice(Party $client, float $amount): Document
{
    $invoice = ccSentInvoice($client, $amount);
    app(BillingService::class)->recordPayment($invoice, ['amount' => $amount, 'date' => now()->toDateString()], null);

    return $invoice->fresh();
}

it('holds the whole credit note as client credit when its invoice was already paid', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccPaidInvoice($client, 1000.00));

    expect($creditNote->heldCreditAmount())->toBe(1000.00)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(1000.00);
});

it('holds no credit when a credit note only cancels what its invoice still owed', function (): void {
    $client = ccClient();
    $invoice = ccSentInvoice($client, 1000.00);
    $creditNote = ccAppliedCreditNote($invoice);

    expect($invoice->fresh()->status)->toBe('paid')
        ->and($creditNote->heldCreditAmount())->toBe(0.0)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(0.0);
});

it('holds only the part of a credit note that exceeded the invoice balance', function (): void {
    $client = ccClient();
    $invoice = ccSentInvoice($client, 1000.00);
    app(BillingService::class)->recordPayment($invoice, ['amount' => 400.00, 'date' => now()->toDateString()], null);

    $creditNote = ccAppliedCreditNote($invoice->fresh()); // credits the full 1000.00, but only 600.00 was owed

    expect($creditNote->heldCreditAmount())->toBe(400.00)
        ->and($creditNote->activities()->where('activity_type', 'credit_held')->exists())->toBeTrue();
});

it('applies credit note credit to the next invoice when it is sent', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccPaidInvoice($client, 1000.00));

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    expect($next->fresh()->status)->toBe('paid')
        ->and($creditNote->fresh()->heldCreditAmount())->toBe(700.00);
});

it('does not treat a credit note applied before allocation amounts existed as credit', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccPaidInvoice($client, 1000.00));
    $creditNote->parentDocuments()->updateExistingPivot($creditNote->parentDocuments()->first()->id, ['amount' => null]);

    expect($creditNote->fresh()->heldCreditAmount())->toBe(0.0)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(0.0);
});

it('refunds credit note credit and clears the client\'s AR in the ledger', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccPaidInvoice($client, 1000.00));
    $arAccountId = $creditNote->receivable_account_id;

    $arNet = fn (): float => (float) DB::table('postings')
        ->where('party_id', $client->id)
        ->where('account_id', $arAccountId)
        ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')
        ->value('net');

    // Invoice debit 1000, payment credit 1000, credit note credit 1000.
    expect($arNet())->toBe(-1000.00);

    $refunds = app(BillingService::class)->refundClientCredit($client->id, 1000.00, ccRefundData());

    expect($refunds)->toHaveCount(1)
        ->and($refunds[0]->payable_account_id)->toBe($arAccountId)
        ->and($arNet())->toBe(0.0)
        ->and($creditNote->fresh()->heldCreditAmount())->toBe(0.0);
});

it('shows the credit held for a client on the client page', function (): void {
    $client = ccClient();
    ccOverpay($client, 500.00, 700.00); // 200.00 credit

    $user = User::factory()->create();
    $user->givePermissionTo(['parties-view-any', 'parties-view']);
    $this->actingAs($user);

    Livewire::test('pages.clients.show', ['id' => $client->id])
        ->assertSee('Credit Held')
        ->assertSee('200.00');
});

it('shows nil credit on the client page when none is held', function (): void {
    $client = ccClient();

    $user = User::factory()->create();
    $user->givePermissionTo(['parties-view-any', 'parties-view']);
    $this->actingAs($user);

    Livewire::test('pages.clients.show', ['id' => $client->id])
        ->assertSee('Credit Held')
        ->assertSee('0.00');
});

function ccClientWithReceivableAccount(string $name = 'Credit Client'): array
{
    $client = ccClient($name);
    $account = Account::factory()->create();
    $client->relationships()->where('relationship_type', 'client')->first()
        ->mergeMetadata(['default_receivable_account_id' => $account->id]);

    return [$client, $account];
}

it('records a payment with no invoices as client credit', function (): void {
    [$client, $account] = ccClientWithReceivableAccount();
    $contra = Account::factory()->create();

    $payment = app(BillingService::class)->recordPaymentForInvoices([], [
        'party_id' => $client->id,
        'received_amount' => 500.00,
        'date' => now()->toDateString(),
        'contra_account_id' => $contra->id,
    ]);

    expect((float) $payment->total)->toBe(500.00)
        ->and($payment->parentDocuments()->count())->toBe(0)
        ->and($payment->heldCreditAmount())->toBe(500.00)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(500.00);

    // Dr bank, Cr the client's AR: the credit is in the ledger from the start.
    $postings = DB::table('postings')->where('document_id', $payment->id)->get();
    expect((float) $postings->firstWhere('account_id', $contra->id)->debit)->toBe(500.00)
        ->and((float) $postings->firstWhere('account_id', $account->id)->credit)->toBe(500.00);
});

it('applies a no-invoice payment to the next invoice that is sent', function (): void {
    [$client] = ccClientWithReceivableAccount();

    app(BillingService::class)->recordPaymentForInvoices([], [
        'party_id' => $client->id,
        'received_amount' => 400.00,
        'date' => now()->toDateString(),
    ]);

    $next = ccDraftInvoice($client, 300.00);
    app(BillingService::class)->sendInvoice($next, null);

    expect($next->fresh()->status)->toBe('paid')
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(100.00);
});

it('needs a client and an amount to record a payment with no invoices', function (): void {
    [$client] = ccClientWithReceivableAccount();

    expect(fn () => app(BillingService::class)->recordPaymentForInvoices([], ['date' => now()->toDateString()]))
        ->toThrow(RuntimeException::class, 'state the client and the amount received');

    expect(fn () => app(BillingService::class)->recordPaymentForInvoices([], [
        'party_id' => $client->id,
        'date' => now()->toDateString(),
    ]))->toThrow(RuntimeException::class, 'state the client and the amount received');
});

it('refuses a no-invoice payment for a client with no receivable account', function (): void {
    $client = ccClient('No Account Client');

    expect(fn () => app(BillingService::class)->recordPaymentForInvoices([], [
        'party_id' => $client->id,
        'received_amount' => 100.00,
        'date' => now()->toDateString(),
    ]))->toThrow(RuntimeException::class, 'no receivable account');

    expect(Document::where('document_type', 'payment')->count())->toBe(0);
});

it('never treats an imported or reconciled payment with no invoice links as credit', function (): void {
    [$client, $account] = ccClientWithReceivableAccount();

    $imported = Document::create([
        'document_type' => 'payment',
        'direction' => 'inbound',
        'status' => 'posted',
        'party_id' => $client->id,
        'issue_date' => now()->toDateString(),
        'currency' => 'ZAR',
        'subtotal' => 300,
        'tax_total' => 0,
        'total' => 300,
        'receivable_account_id' => $account->id,
        'source' => 'import',
    ]);

    expect($imported->heldCreditAmount())->toBe(0.0)
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(0.0);
});

it('records a payment with no invoices through the Payments page', function (): void {
    [$client] = ccClientWithReceivableAccount();

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.payments.index')
        ->call('openNewPaymentModal')
        ->set('newPaymentClientId', $client->id)
        ->set('newPaymentAmountReceived', '400.00')
        ->call('submitNewPayment')
        ->assertSet('newPaymentError', '')
        ->assertSet('showNewPaymentModal', false);

    expect(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(400.00);
});

it('holds the excess over the selected invoices as credit on the Payments page', function (): void {
    [$client] = ccClientWithReceivableAccount();
    $invoice = ccSentInvoice($client, 300.00);

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.payments.index')
        ->call('openNewPaymentModal')
        ->set('newPaymentClientId', $client->id)
        ->set("newPaymentAllocations.{$invoice->id}.selected", true)
        ->set('newPaymentAmountReceived', '450.00')
        ->call('submitNewPayment')
        ->assertSet('newPaymentError', '');

    expect($invoice->fresh()->status)->toBe('paid')
        ->and(app(BillingService::class)->clientCreditBalance($client->id, 'ZAR'))->toBe(150.00);
});

it('still asks for an invoice or an amount on the Payments page', function (): void {
    [$client] = ccClientWithReceivableAccount();

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'can-record-payments']);
    $this->actingAs($user);

    Livewire::test('pages.payments.index')
        ->call('openNewPaymentModal')
        ->set('newPaymentClientId', $client->id)
        ->call('submitNewPayment')
        ->assertSet('newPaymentError', 'Select at least one invoice, or enter the amount received to hold it as credit.');
});

function ccUserWhoCanManageCreditNotes(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'documents-update', 'documents-create']);

    return $user;
}

it('lets a credit note be applied to an invoice that is already paid and holds the whole amount', function (): void {
    $client = ccClient();
    $paid = ccPaidInvoice($client, 1000.00);

    $actor = User::factory()->create();
    $creditNote = app(DocumentService::class)->createCreditNoteFromInvoice($paid, $actor);
    app(DocumentService::class)->issueCreditNote($creditNote->fresh(), $actor);

    $this->actingAs(ccUserWhoCanManageCreditNotes());

    Livewire::test('pages.credit-notes.index')
        ->call('openDetail', $creditNote->id)
        ->call('openApplyModal')
        ->assertSee('paid in full')
        ->set('applyToInvoiceId', $paid->id)
        ->call('confirmApply');

    expect($creditNote->fresh()->status)->toBe('applied')
        ->and($creditNote->fresh()->heldCreditAmount())->toBe(1000.00);
});

it('shows the credit held on an applied credit note', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccPaidInvoice($client, 1000.00));

    $this->actingAs(ccUserWhoCanManageCreditNotes());

    Livewire::test('pages.credit-notes.index')
        ->call('openDetail', $creditNote->id)
        ->assertSee('Credit held for the client')
        ->assertSee('1,000.00');
});

it('shows no credit held on a credit note that only cancelled what was owed', function (): void {
    $client = ccClient();
    $creditNote = ccAppliedCreditNote(ccSentInvoice($client, 1000.00));

    $this->actingAs(ccUserWhoCanManageCreditNotes());

    Livewire::test('pages.credit-notes.index')
        ->call('openDetail', $creditNote->id)
        ->assertDontSee('Credit held for the client');
});
