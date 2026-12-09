<?php

use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Services\PartyService;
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
