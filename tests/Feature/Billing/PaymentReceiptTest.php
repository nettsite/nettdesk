<?php

use App\Mail\PaymentReceiptMail;
use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Services\InvoiceEmailTemplateService;
use App\Modules\Billing\Settings\BillingSettings;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Services\PartyService;
use Illuminate\Support\Facades\Mail;
use Nettsite\NettMail\Core\Domain\Templates\TemplateType;
use NettSite\NettMail\Models\Template;

beforeEach(function (): void {
    BillingEmailTemplate::firstOrCreate(
        ['type' => 'receipt', 'name' => 'Payment Receipt'],
        [
            'subject' => 'Payment received — {{invoices}}',
            'body' => '<p>Hi {{first_name}}, thanks for your payment of {{amount}} for {{invoices}}.</p>',
            'enabled' => true,
        ],
    );
});

function receiptClient(): Party
{
    return app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Receipt Client Ltd',
        'trading_name' => 'Receipt Client',
        'status' => 'active',
    ], ['client']);
}

function receiptRecipient(Party $client, string $email = 'billing@client.com', string $firstName = 'Robin'): void
{
    $personParty = app(PartyService::class)->createPerson([
        'first_name' => $firstName,
        'last_name' => 'Client',
        'email' => $email,
        'status' => 'active',
    ]);

    $client->assignContact($personParty->person, [
        'role' => 'billing',
        'receives_invoices' => true,
        'is_active' => true,
    ]);
}

function receiptSentInvoice(?Party $client = null, float $amount = 500.00): Document
{
    $client ??= receiptClient();
    $incomeAccount = Account::factory()->create();

    $invoice = app(BillingService::class)->createDraft($client, ['issue_date' => now()->toDateString()]);
    $invoice->lines()->create([
        'line_number' => 1,
        'type' => 'service',
        'description' => 'Consulting',
        'account_id' => $incomeAccount->id,
        'quantity' => 1,
        'unit_price' => $amount,
        'discount_percent' => 0,
        'discount_amount' => 0,
        'tax_rate' => 0,
    ]);
    $invoice->recalculateTotals();
    app(DocumentService::class)->markAsSent($invoice, User::factory()->create());

    return $invoice->fresh();
}

it('emails a receipt automatically when a payment is recorded', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client, 500.00);

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail): bool => $mail->hasTo('billing@client.com')
        && str_contains($mail->emailHtml, $invoice->document_number)
    );
});

it('attaches a receipt PDF to the receipt email', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->fresh()->getFirstMedia('payment_receipt'))->not->toBeNull();
});

it('records a receipt_sent activity on the payment', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->fresh()->activities()->where('activity_type', 'receipt_sent')->exists())->toBeTrue();
});

it('does not send a receipt when there are no flagged recipients', function (): void {
    Mail::fake();

    $invoice = receiptSentInvoice();

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    Mail::assertNothingSent();
});

it('numbers a new payment with plain digits, no prefix', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->document_number)->toMatch('/^\d+$/');
});

it('gives each payment its own number even though invoices number independently', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoiceOne = receiptSentInvoice($client);
    $invoiceTwo = receiptSentInvoice($client);

    $paymentOne = app(BillingService::class)->recordPayment($invoiceOne, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);
    $paymentTwo = app(BillingService::class)->recordPayment($invoiceTwo, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    // Payments and invoices number independently (each type has its own
    // sequence), so a payment legitimately can share a number with an
    // invoice — uniqueness is only guaranteed within the same document type.
    expect($paymentOne->document_number)->not->toBe($paymentTwo->document_number);
});

it('uses the NettMail payment email over the Templates tab text when one is configured', function (): void {
    Mail::fake();

    $template = Template::create([
        'name' => 'Payment Email',
        'type' => TemplateType::Transactional,
        'subject' => 'Received {{amount}}',
        'html' => '<p>Dear {{first_name}}, thanks.</p>',
    ]);
    $settings = app(BillingSettings::class);
    $settings->payment_email_template_id = $template->id;
    $settings->save();

    $client = receiptClient();
    receiptRecipient($client, 'billing@client.com', 'Robin');
    $invoice = receiptSentInvoice($client, 500.00);

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail): bool => $mail->hasTo('billing@client.com')
        && $mail->emailHtml === '<p>Dear Robin, thanks.</p>'
    );
});

it('applies one payment across several invoices for the same client', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoiceOne = receiptSentInvoice($client, 300.00);
    $invoiceTwo = receiptSentInvoice($client, 200.00);

    $payment = app(BillingService::class)->recordPaymentForInvoices([
        ['invoice' => $invoiceOne, 'amount' => 300.00],
        ['invoice' => $invoiceTwo, 'amount' => 200.00],
    ], ['date' => now()->toDateString()]);

    expect((float) $payment->total)->toBe(500.00)
        ->and($invoiceOne->fresh()->status)->toBe('paid')
        ->and($invoiceTwo->fresh()->status)->toBe('paid')
        ->and($payment->parentDocuments()->wherePivot('relationship_type', 'payment_for')->count())->toBe(2);
});

it('sends one combined receipt listing every invoice in a multi-invoice payment', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);
    $invoiceOne = receiptSentInvoice($client, 300.00);
    $invoiceTwo = receiptSentInvoice($client, 200.00);

    app(BillingService::class)->recordPaymentForInvoices([
        ['invoice' => $invoiceOne, 'amount' => 300.00],
        ['invoice' => $invoiceTwo, 'amount' => 200.00],
    ], ['date' => now()->toDateString()]);

    Mail::assertSent(PaymentReceiptMail::class, 1);
    Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail): bool => str_contains($mail->emailHtml, $invoiceOne->document_number)
        && str_contains($mail->emailHtml, $invoiceTwo->document_number)
    );
});

it('rejects a multi-invoice payment spanning more than one client', function (): void {
    $invoiceOne = receiptSentInvoice();
    $invoiceTwo = receiptSentInvoice();

    expect(fn () => app(BillingService::class)->recordPaymentForInvoices([
        ['invoice' => $invoiceOne, 'amount' => 500.00],
        ['invoice' => $invoiceTwo, 'amount' => 500.00],
    ], ['date' => now()->toDateString()]))->toThrow(RuntimeException::class);
});

it('jumps to the configured next receipt number instead of the natural one', function (): void {
    Mail::fake();

    $settings = app(BillingSettings::class);
    $settings->next_receipt_number = 5000;
    $settings->save();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->document_number)->toBe('5000');
});

it('advances the configured next receipt number after each payment', function (): void {
    Mail::fake();

    $settings = app(BillingSettings::class);
    $settings->next_receipt_number = 5000;
    $settings->save();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect(app(BillingSettings::class)->next_receipt_number)->toBe(5001);
});

it('ignores a configured next receipt number lower than numbers already issued', function (): void {
    Mail::fake();

    $client = receiptClient();
    receiptRecipient($client);

    $invoiceOne = receiptSentInvoice($client);
    $paymentOne = app(BillingService::class)->recordPayment($invoiceOne, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    $settings = app(BillingSettings::class);
    $settings->next_receipt_number = 1;
    $settings->save();

    $invoiceTwo = receiptSentInvoice($client);
    $paymentTwo = app(BillingService::class)->recordPayment($invoiceTwo, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect((int) $paymentTwo->document_number)->toBeGreaterThan((int) $paymentOne->document_number);
});

it('does not roll back the payment when sending the receipt fails', function (): void {
    BillingEmailTemplate::where('type', 'receipt')->delete();

    $client = receiptClient();
    receiptRecipient($client);
    $invoice = receiptSentInvoice($client);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->exists)->toBeTrue()
        ->and($invoice->fresh()->balance_due)->toBe('0.00');
});

it('holds the excess of an overpayment as credit on the payment', function (): void {
    Mail::fake();

    $invoice = receiptSentInvoice(null, 500.00);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 700.00,
        'date' => now()->toDateString(),
    ], null);

    expect($payment->fresh()->heldCreditAmount())->toBe(200.00);
});

it('holds no credit for an exact payment or a payment recorded before allocation amounts existed', function (): void {
    Mail::fake();

    $exact = app(BillingService::class)->recordPayment(receiptSentInvoice(null, 500.00), [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null);

    expect($exact->fresh()->heldCreditAmount())->toBe(0.0);

    // A legacy link has no allocation amount, so the payment counts as fully allocated.
    $exact->parentDocuments()->updateExistingPivot($exact->parentDocuments()->first()->id, ['amount' => null]);

    expect($exact->fresh()->heldCreditAmount())->toBe(0.0);
});

it('shows the allocated and credit amounts on the receipt PDF', function (): void {
    Mail::fake();

    $invoice = receiptSentInvoice(null, 500.00);

    $payment = app(BillingService::class)->recordPayment($invoice, [
        'amount' => 700.00,
        'date' => now()->toDateString(),
    ], null)->fresh();

    $html = view('pdf.payment-receipt', [
        'payment' => $payment,
        'lines' => app(BillingService::class)->receiptLines($payment),
    ])->render();

    expect($html)
        ->toContain('Allocated to Invoices')
        ->toContain('Credit Held')
        ->toContain('700.00')
        ->toContain('500.00')
        ->toContain('200.00')
        ->toContain('applied to your next invoice');
});

it('leaves the credit lines off the receipt PDF when there is no credit', function (): void {
    Mail::fake();

    $payment = app(BillingService::class)->recordPayment(receiptSentInvoice(null, 500.00), [
        'amount' => 500.00,
        'date' => now()->toDateString(),
    ], null)->fresh();

    $html = view('pdf.payment-receipt', [
        'payment' => $payment,
        'lines' => app(BillingService::class)->receiptLines($payment),
    ])->render();

    expect($html)->not->toContain('Credit Held')->not->toContain('Allocated to Invoices');
});

it('fills the credit merge tags in the receipt email', function (): void {
    Mail::fake();

    BillingEmailTemplate::where('type', 'receipt')->update([
        'body' => '<p>Paid {{amount}}, applied {{allocated}}, credit {{credit}}.</p><p>{{credit_message}}</p>',
    ]);

    $client = receiptClient();
    receiptRecipient($client);

    $payment = app(BillingService::class)->recordPayment(receiptSentInvoice($client, 500.00), [
        'amount' => 700.00,
        'date' => now()->toDateString(),
    ], null)->fresh();

    $rendered = app(InvoiceEmailTemplateService::class)->renderReceipt($payment, 'Robin');

    expect($rendered['html'])
        ->toContain('applied')
        ->toContain('500.00')
        ->toContain('200.00')
        ->toContain('applied to your next invoice');
});

it('lists every invoice and receipt email tag in the NettMail template editor', function (): void {
    $tags = collect(InvoiceEmailTemplateService::availableShortcodes())
        ->merge(InvoiceEmailTemplateService::availableReceiptShortcodes())
        ->keys()
        ->map(fn (string $tag): string => trim($tag, '{}'))
        ->reject(fn (string $tag): bool => $tag === 'first_name') // built into NettMail
        ->unique()
        ->values()
        ->all();

    expect(config('nettmail.extra_merge_tags'))->toHaveKeys($tags);
});

it('works out each receipt line as at the payment: invoice amount, outstanding before, allocated and balance', function (): void {
    Mail::fake();

    $invoice = receiptSentInvoice(null, 1000.00);

    $first = app(BillingService::class)->recordPayment($invoice, ['amount' => 400.00, 'date' => now()->toDateString()], null);
    $second = app(BillingService::class)->recordPayment($invoice->fresh(), ['amount' => 300.00, 'date' => now()->toDateString()], null);

    $firstLine = app(BillingService::class)->receiptLines($first->fresh())->sole();
    $secondLine = app(BillingService::class)->receiptLines($second->fresh())->sole();

    // The first receipt is not thrown off by the later payment.
    expect($firstLine['outstanding_before'])->toBe(1000.00)
        ->and($firstLine['allocated'])->toBe(400.00)
        ->and($firstLine['balance'])->toBe(600.00)
        ->and($secondLine['outstanding_before'])->toBe(600.00)
        ->and($secondLine['allocated'])->toBe(300.00)
        ->and($secondLine['balance'])->toBe(300.00);
});

it('shows only what the invoice owed as allocated when a payment overpays it', function (): void {
    Mail::fake();

    $payment = app(BillingService::class)->recordPayment(receiptSentInvoice(null, 500.00), [
        'amount' => 700.00,
        'date' => now()->toDateString(),
    ], null);

    $line = app(BillingService::class)->receiptLines($payment->fresh())->sole();

    expect($line['outstanding_before'])->toBe(500.00)
        ->and($line['allocated'])->toBe(500.00)
        ->and($line['balance'])->toBe(0.0);
});

it('gives one receipt line per invoice for a payment across several invoices', function (): void {
    Mail::fake();

    $client = receiptClient();
    $one = receiptSentInvoice($client, 500.00);
    $two = receiptSentInvoice($client, 300.00);

    $payment = app(BillingService::class)->recordPaymentForInvoices([
        ['invoice' => $one, 'amount' => 500.00],
        ['invoice' => $two, 'amount' => 100.00],
    ], ['date' => now()->toDateString()]);

    $lines = app(BillingService::class)->receiptLines($payment->fresh())->keyBy(fn (array $line) => $line['invoice']->id);

    expect($lines)->toHaveCount(2)
        ->and($lines[$one->id]['balance'])->toBe(0.0)
        ->and($lines[$two->id]['outstanding_before'])->toBe(300.00)
        ->and($lines[$two->id]['allocated'])->toBe(100.00)
        ->and($lines[$two->id]['balance'])->toBe(200.00);
});

it('falls back to the current balance for a payment recorded before allocation amounts existed', function (): void {
    Mail::fake();

    $invoice = receiptSentInvoice(null, 1000.00);
    $payment = app(BillingService::class)->recordPayment($invoice, ['amount' => 400.00, 'date' => now()->toDateString()], null);
    $payment->parentDocuments()->updateExistingPivot($invoice->id, ['amount' => null]);

    $line = app(BillingService::class)->receiptLines($payment->fresh())->sole();

    expect($line['allocated'])->toBe(400.00)
        ->and($line['balance'])->toBe(600.00)
        ->and($line['outstanding_before'])->toBe(1000.00);
});

it('labels the receipt invoice columns with the amounts a client needs', function (): void {
    Mail::fake();

    $payment = app(BillingService::class)->recordPayment(receiptSentInvoice(null, 1000.00), [
        'amount' => 400.00,
        'date' => now()->toDateString(),
    ], null)->fresh();

    $html = view('pdf.payment-receipt', [
        'payment' => $payment,
        'lines' => app(BillingService::class)->receiptLines($payment),
    ])->render();

    expect($html)
        ->toContain('Invoice Amount')
        ->toContain('Outstanding Before')
        ->toContain('Allocated')
        ->toContain('Balance')
        ->toContain('1,000.00')
        ->toContain('400.00')
        ->toContain('600.00');
});
