<?php

namespace App\Modules\Billing\Services;

use App\Mail\PaymentReceiptMail;
use App\Mail\SalesInvoiceMail;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Billing\Settings\BillingSettings;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentRelationship;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Models\PaymentTerm;
use App\Modules\Core\Models\Person;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Core\Settings\CurrencySettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class BillingService
{
    public function __construct(
        private readonly BillingSettings $billingSettings,
        private readonly CurrencySettings $currencySettings,
        private readonly DueDateCalculator $dueDateCalculator,
    ) {}

    /**
     * Create a draft sales invoice for the given client.
     *
     * @param  array<string, mixed>  $data  Accepted keys: issue_date, payment_term_id, notes, reference, terms, footer
     */
    public function createDraft(Party $client, array $data): Document
    {
        $issueDate = isset($data['issue_date'])
            ? Carbon::parse($data['issue_date'])
            : Carbon::today();

        $paymentTermId = $this->resolvePaymentTermId($client, $data['payment_term_id'] ?? null);
        $dueDate = $this->resolveDueDate($issueDate, $paymentTermId);

        $clientRel = $client->relationships()->where('relationship_type', 'client')->first();
        $receivableAccountId = $clientRel?->default_receivable_account_id
            ?? $this->billingSettings->default_receivable_account_id;

        return Document::create([
            'document_type' => 'sales_invoice',
            'direction' => 'outbound',
            'status' => 'draft',
            'party_id' => $client->id,
            'receivable_account_id' => $receivableAccountId,
            'payment_term_id' => $paymentTermId,
            'issue_date' => $issueDate->toDateString(),
            'due_date' => $dueDate?->toDateString(),
            'currency' => $this->currencySettings->base_currency,
            'exchange_rate' => 1.0,
            'source' => 'manual',
            'notes' => $data['notes'] ?? null,
            'reference' => $data['reference'] ?? null,
            'terms' => $data['terms'] ?? null,
            'footer' => $data['footer'] ?? null,
        ]);
    }

    /**
     * Generate a PDF for the invoice and store it in the invoice_pdf media collection.
     */
    public function generatePdf(Document $invoice): void
    {
        $invoice->load(['party.business', 'party.addresses', 'lines.account', 'paymentTerm']);

        $pdf = Pdf::loadView('pdf.sales-invoice', [
            'invoice' => $invoice,
            'lines' => $invoice->lines,
        ]);

        $invoice->clearMediaCollection('invoice_pdf');

        $invoice->addMediaFromString($pdf->output())
            ->usingFileName('invoice-'.($invoice->document_number ?? $invoice->id).'.pdf')
            ->usingName('Invoice '.($invoice->document_number ?? $invoice->id))
            ->toMediaCollection('invoice_pdf');
    }

    /**
     * Reminder and custom emails attach whatever PDF is already on the invoice rather
     * than regenerating one on every send; this regenerates it if the media row has
     * outlived its file (storage cleared/moved outside the app) so the attachment
     * never silently fails to build.
     */
    private function ensureInvoicePdf(Document $invoice): void
    {
        $media = $invoice->getFirstMedia('invoice_pdf');

        if ($media !== null && is_file($media->getPath())) {
            return;
        }

        $this->generatePdf($invoice);
        $invoice->refresh();
    }

    /**
     * Send the invoice to recipients, generate PDF, and transition to "sent".
     *
     * @param  string[]  $recipientEmails  Explicit list; resolves from flagged contacts when empty.
     */
    public function sendInvoice(Document $invoice, ?User $by, array $recipientEmails = []): Document
    {
        if (empty($recipientEmails)) {
            $recipientEmails = $this->resolveRecipientEmails($invoice);
        }

        if (empty($recipientEmails)) {
            throw new RuntimeException(
                'No invoice recipients found for '.($invoice->party?->displayName ?? 'this client').'. Add contacts with "receives invoices" enabled.'
            );
        }

        // One transaction so a failed send leaves no credit applied to a draft
        // that never went out.
        DB::transaction(function () use ($invoice, $by, $recipientEmails): void {
            // Before the PDF and email are built, so both show the credit.
            if ($invoice->status === 'draft') {
                $this->applyClientCredit($invoice, $by);
            }

            $this->generatePdf($invoice);

            $invoice->refresh();

            $templates = app(InvoiceEmailTemplateService::class);

            // Rendered per recipient: {{first_name}} is the contact receiving that copy.
            foreach ($recipientEmails as $email) {
                $firstName = (string) Person::where('email', $email)->value('first_name');
                $rendered = $templates->render($invoice, null, $firstName);

                Mail::mailer('nettmail')->to($email)->send(new SalesInvoiceMail($invoice, $rendered['subject'], $rendered['html']));
            }

            if ($invoice->status === 'draft') {
                app(DocumentService::class)->markAsSent($invoice, $by);
            } else {
                app(DocumentService::class)->recordResend($invoice, $by);
            }
        });

        return $invoice->refresh();
    }

    /**
     * The total credit currently held for a client in one currency.
     */
    public function clientCreditBalance(string $partyId, string $currency): float
    {
        return round($this->creditSources($partyId, $currency)
            ->get()
            ->sum(fn (Document $payment): float => $payment->heldCreditAmount()), 2);
    }

    /**
     * Refund part or all of a client's held credit. The money goes back out
     * of the bank account: one outbound payment document per source payment
     * drawn on (oldest first), each debiting the AR account that payment
     * credited, so the client's AR returns to nil for the refunded amount.
     * The postings view already posts an outbound payment as payable-account
     * debit / contra credit, and does not care that the "payable" account is
     * a client's receivable account.
     *
     * @param  array{date: string, reference?: string|null, contra_account_id?: string|null, currency?: string}  $data
     * @return array<int, Document> The refund payment documents created.
     */
    public function refundClientCredit(string $partyId, float $amount, array $data, ?User $by = null): array
    {
        $amount = round($amount, 2);

        if ($amount <= 0) {
            throw new InvalidArgumentException('Refund amount must be greater than zero.');
        }

        $currency = $data['currency'] ?? $this->currencySettings->base_currency;
        $date = Carbon::parse($data['date']);
        $reference = $data['reference'] ?? null;
        $bankAccountId = $data['contra_account_id'] ?? $this->billingSettings->default_contra_account_id;

        if ($bankAccountId === null) {
            throw new InvalidArgumentException('Choose the bank account the refund is paid from.');
        }

        app(DocumentService::class)->assertValidContraAccount($bankAccountId);

        return DB::transaction(function () use ($partyId, $amount, $currency, $date, $reference, $bankAccountId, $by): array {
            $payments = $this->creditSources($partyId, $currency)->lockForUpdate()->get();
            $available = round($payments->sum(fn (Document $payment): float => $payment->heldCreditAmount()), 2);

            if ($amount - $available > 0.01) {
                throw new InvalidArgumentException(sprintf('Refund of %.2f exceeds the credit held of %.2f.', $amount, $available));
            }

            $remaining = $amount;
            $refunds = [];

            foreach ($payments as $payment) {
                $take = min($payment->heldCreditAmount(), $remaining);

                if ($take <= 0) {
                    continue;
                }

                // Without the AR account the postings view would skip the debit
                // leg and leave the ledger one-sided.
                if ($payment->receivable_account_id === null) {
                    throw new RuntimeException("{$payment->document_number} has no receivable account, so its credit cannot be refunded.");
                }

                $refund = Document::create([
                    'document_type' => 'payment',
                    'direction' => 'outbound',
                    'status' => 'draft',
                    'party_id' => $partyId,
                    'issue_date' => $date->toDateString(),
                    'currency' => $currency,
                    'exchange_rate' => $payment->exchange_rate ?? 1.0,
                    'subtotal' => $take,
                    'tax_total' => 0,
                    'total' => $take,
                    'payable_account_id' => $payment->receivable_account_id,
                    'contra_account_id' => $bankAccountId,
                    'source' => 'manual',
                    'reference' => $reference,
                ]);

                DocumentRelationship::create([
                    'parent_document_id' => $payment->id,
                    'child_document_id' => $refund->id,
                    'relationship_type' => 'refund_for',
                    'amount' => $take,
                ]);

                app(DocumentService::class)->recordActivity(
                    $payment,
                    $by,
                    'credit_refunded',
                    "{$currency} {$take} of held credit refunded to the client (refund {$refund->document_number}).",
                    ['amount' => $take, 'refund_id' => $refund->id],
                );

                $refunds[] = $refund;
                $remaining = round($remaining - $take, 2);

                if ($remaining <= 0) {
                    break;
                }
            }

            return $refunds;
        });
    }

    /**
     * Documents that may hold unallocated credit for a client, oldest first:
     * inbound payments, and credit notes that have been applied. Only
     * documents written with allocation amounts can hold credit (see
     * Document::heldCreditAmount()).
     *
     * @return Builder<Document>
     */
    private function creditSources(string $partyId, string $currency): Builder
    {
        // Constants only: a payment's allocations are `payment_for` links, a
        // credit note's are `credited_by` links.
        $linkType = "CASE documents.document_type WHEN 'credit_note' THEN 'credited_by' ELSE 'payment_for' END";

        return Document::query()
            ->where('party_id', $partyId)
            ->where('currency', $currency)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $payment) => $payment->where('document_type', 'payment')->where('direction', 'inbound')->where('source', 'manual'))
                ->orWhere(fn (Builder $creditNote) => $creditNote->where('document_type', 'credit_note')
                    ->whereExists(fn ($balance) => $balance->select(DB::raw(1))
                        ->from('document_balances')
                        ->whereColumn('document_balances.document_id', 'documents.id')
                        ->where('document_balances.status', 'applied'))
                    ->whereExists(fn ($link) => $link->select(DB::raw(1))
                        ->from('document_relationships')
                        ->whereColumn('document_relationships.child_document_id', 'documents.id')
                        ->where('document_relationships.relationship_type', 'credited_by'))))
            ->whereRaw("NOT EXISTS (SELECT 1 FROM document_relationships r WHERE r.child_document_id = documents.id AND r.relationship_type = {$linkType} AND r.amount IS NULL)")
            ->whereRaw("documents.total > COALESCE((SELECT SUM(r.amount) FROM document_relationships r WHERE r.child_document_id = documents.id AND r.relationship_type = {$linkType}), 0) + COALESCE((SELECT SUM(r.amount) FROM document_relationships r WHERE r.parent_document_id = documents.id AND r.relationship_type = 'refund_for'), 0)")
            ->orderBy('issue_date')
            ->orderBy('created_at');
    }

    /**
     * Apply the client's held credit (the unallocated part of earlier
     * overpayments, oldest first) to an invoice that is not yet settled.
     * Credit larger than the invoice carries to the next one; credit smaller
     * than it is a part payment. No posting is needed: the payment already
     * credited the client's AR for its full total.
     *
     * @return float The amount of credit applied.
     */
    public function applyClientCredit(Document $invoice, ?User $by = null): float
    {
        if ($invoice->document_type !== 'sales_invoice'
            || ! in_array($invoice->status, ['draft', 'sent', 'partially_paid'], true)
            || $invoice->party_id === null
            || $invoice->is_foreign_currency) {
            return 0.0;
        }

        return DB::transaction(function () use ($invoice, $by): float {
            $remaining = round((float) $invoice->total - (float) $invoice->amount_paid - (float) $invoice->credits_applied, 2);

            if ($remaining <= 0) {
                return 0.0;
            }

            $payments = $this->creditSources($invoice->party_id, $invoice->currency)
                ->lockForUpdate()
                ->get();

            $applied = 0.0;

            foreach ($payments as $payment) {
                $take = min($payment->heldCreditAmount(), $remaining);

                if ($take <= 0) {
                    continue;
                }

                $isCreditNote = $payment->document_type === 'credit_note';

                $link = DocumentRelationship::firstOrNew([
                    'parent_document_id' => $invoice->id,
                    'child_document_id' => $payment->id,
                    'relationship_type' => $isCreditNote ? 'credited_by' : 'payment_for',
                ]);
                $link->amount = round((float) $link->amount + $take, 2);
                $link->save();

                $invoice->amount_paid = (float) $invoice->amount_paid + $take;
                $invoice->recalculateBalance();

                if (in_array($invoice->status, ['sent', 'partially_paid'], true)) {
                    $invoice->status = (float) $invoice->balance_due <= 0 ? 'paid' : 'partially_paid';
                }

                $invoice->saveQuietly();

                app(DocumentService::class)->recordActivity(
                    $invoice,
                    $by,
                    'credit_applied',
                    'Client credit of '.$invoice->currency." {$take} from ".($isCreditNote ? 'credit note' : 'payment')." {$payment->document_number} applied.",
                    ['amount' => $take, 'source_document_id' => $payment->id],
                );

                $applied += $take;
                $remaining = round($remaining - $take, 2);

                if ($remaining <= 0) {
                    break;
                }
            }

            return $applied;
        });
    }

    /**
     * Record a payment against a sales invoice.
     *
     * @param  array{amount: float, date: string, reference?: string|null, contra_account_id?: string|null}  $data
     */
    public function recordPayment(Document $invoice, array $data, ?User $by): Document
    {
        $received = (float) $data['amount'];
        $balanceDue = (float) $invoice->balance_due;

        // Anything above the balance is an overpayment: the invoice takes only
        // what it owes and the rest is held as client credit. The cent of
        // tolerance matches the guard in DocumentService::recordPayment().
        // An invoice with nothing owing is not split: its status check in
        // recordPaymentForInvoices() rejects the payment.
        $allocated = $balanceDue > 0 && $received - $balanceDue > 0.01 ? $balanceDue : $received;

        return $this->recordPaymentForInvoices(
            [['invoice' => $invoice, 'amount' => $allocated]],
            $data + ['received_amount' => $received],
        );
    }

    /**
     * Record a single payment that covers one or more sales invoices for the
     * same client — one EFT settling several invoices at once. Creates one
     * payment Document, linked to every invoice via DocumentRelationship,
     * then delegates each invoice's amount/balance update to
     * DocumentService::recordPayment().
     *
     * The payment document is for the full amount received (`received_amount`,
     * defaulting to the sum of the allocations). Whatever exceeds the
     * allocations is held as client credit: the postings view already credits
     * AR for the payment's full total, so the excess sits in the client's AR
     * account until it is applied to an invoice.
     *
     * With no allocations, pass `party_id` and `received_amount`: the whole
     * payment is then held as client credit.
     *
     * @param  array<int, array{invoice: Document, amount: float}>  $allocations
     * @param  array{date: string, reference?: string|null, contra_account_id?: string|null, received_amount?: float, party_id?: string}  $data
     */
    public function recordPaymentForInvoices(array $allocations, array $data): Document
    {
        // With no invoices the whole payment is held as client credit, so the
        // client and the amount received must be given.
        if ($allocations === [] && (! isset($data['party_id']) || (float) ($data['received_amount'] ?? 0) <= 0)) {
            throw new RuntimeException('A payment must cover at least one invoice, or state the client and the amount received.');
        }

        $invoices = array_map(fn (array $a): Document => $a['invoice'], $allocations);
        $firstInvoice = $invoices[0] ?? null;

        if (collect($invoices)->pluck('party_id')->unique()->count() > 1) {
            throw new RuntimeException('All invoices in a single payment must belong to the same client.');
        }

        if ($firstInvoice === null) {
            $partyId = $data['party_id'];
            $clientRelationship = Party::findOrFail($partyId)->relationships()->where('relationship_type', 'client')->first();
            $receivableAccountId = $clientRelationship?->default_receivable_account_id
                ?? $this->billingSettings->default_receivable_account_id;
            $currency = $this->currencySettings->base_currency;
            $exchangeRate = 1.0;

            // With no invoice to take the account from, a missing one would
            // leave the payment out of the ledger and the credit with it.
            if ($receivableAccountId === null) {
                throw new RuntimeException('The client has no receivable account, so the payment cannot be posted.');
            }
        } else {
            $partyId = $firstInvoice->party_id;
            $receivableAccountId = $firstInvoice->receivable_account_id;
            $currency = $firstInvoice->currency;
            $exchangeRate = $firstInvoice->exchange_rate ?? 1.0;
        }

        $date = Carbon::parse($data['date']);
        $reference = $data['reference'] ?? null;
        $bankAccountId = $data['contra_account_id'] ?? $this->billingSettings->default_contra_account_id;
        $allocatedTotal = array_sum(array_map(fn (array $a): float => (float) $a['amount'], $allocations));
        $total = (float) ($data['received_amount'] ?? $allocatedTotal);

        if ($total - $allocatedTotal < -0.005) {
            throw new InvalidArgumentException('The amount received cannot be less than the amount allocated to invoices.');
        }

        app(DocumentService::class)->assertValidContraAccount($bankAccountId);

        // Transactional so a rejected payment (e.g. overpayment guard in
        // DocumentService) doesn't leave an orphaned payment document behind.
        $payment = DB::transaction(function () use ($allocations, $partyId, $currency, $exchangeRate, $receivableAccountId, $total, $date, $reference, $bankAccountId) {
            $payment = Document::create([
                'document_type' => 'payment',
                'direction' => 'inbound',
                'status' => 'draft',
                'party_id' => $partyId,
                'issue_date' => $date->toDateString(),
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'subtotal' => $total,
                'tax_total' => 0,
                'total' => $total,
                'receivable_account_id' => $receivableAccountId,
                'contra_account_id' => $bankAccountId,
                'source' => 'manual',
                'reference' => $reference,
            ]);

            foreach ($allocations as $allocation) {
                $invoice = $allocation['invoice'];
                $amount = (float) $allocation['amount'];

                if ($invoice->document_type !== 'sales_invoice') {
                    throw new RuntimeException("Cannot record a sales payment against a {$invoice->document_type} ({$invoice->document_number}).");
                }

                if (! in_array($invoice->status, ['sent', 'partially_paid'])) {
                    throw new RuntimeException("Cannot record payment against a {$invoice->status} invoice ({$invoice->document_number}).");
                }

                DocumentRelationship::create([
                    'parent_document_id' => $invoice->id,
                    'child_document_id' => $payment->id,
                    'relationship_type' => 'payment_for',
                    'amount' => $amount,
                ]);

                app(DocumentService::class)->recordPayment($invoice, $amount, $date, $reference);
            }

            return $payment;
        });

        // Outside the transaction: a receipt-sending failure must not roll back an
        // already-committed payment.
        $this->sendReceipt($payment);

        return $payment;
    }

    /**
     * One row per invoice the payment was allocated to, for the receipt: the
     * invoice amount, what was still owed just before this payment, what this
     * payment took off it, and what is left. Worked out as at the payment, so
     * regenerating a receipt later is not thrown off by later payments.
     *
     * Payments recorded before allocation amounts were stored fall back to the
     * invoice's current balance.
     *
     * @return Collection<int, array{invoice: Document, outstanding_before: float, allocated: float, balance: float}>
     */
    public function receiptLines(Document $payment): Collection
    {
        $invoices = $payment->parentDocuments()->wherePivot('relationship_type', 'payment_for')->get();

        // Date, then creation time, then payment number: payments recorded in the
        // same second still have an order.
        $orderKey = fn (mixed $issueDate, mixed $createdAt, ?string $number): array => [
            Carbon::parse($issueDate)->toDateString(),
            Carbon::parse($createdAt)->getTimestamp(),
            ctype_digit((string) $number) ? (int) $number : 0,
        ];
        $paymentKey = $orderKey($payment->issue_date, $payment->created_at, $payment->document_number);

        return $invoices->map(function (Document $invoice) use ($payment, $invoices, $paymentKey, $orderKey): array {
            $others = DocumentRelationship::query()
                ->join('documents as other_payments', 'other_payments.id', '=', 'document_relationships.child_document_id')
                ->where('document_relationships.parent_document_id', $invoice->id)
                ->where('document_relationships.relationship_type', 'payment_for')
                ->where('document_relationships.child_document_id', '!=', $payment->id)
                ->whereNull('other_payments.deleted_at')
                ->get(['document_relationships.amount', 'other_payments.issue_date', 'other_payments.created_at', 'other_payments.document_number']);

            $allocated = $invoice->pivot->amount;

            if ($allocated !== null && $others->every(fn ($other): bool => $other->amount !== null)) {
                $paidEarlier = $others
                    ->filter(fn ($other): bool => $orderKey($other->issue_date, $other->created_at, $other->document_number) < $paymentKey)
                    ->sum(fn ($other): float => (float) $other->amount);

                $before = max(0.0, round((float) $invoice->total - (float) $invoice->credits_applied - $paidEarlier, 2));
                $allocated = (float) $allocated;
                $balance = max(0.0, round($before - $allocated, 2));
            } else {
                $allocated = $invoices->count() === 1 ? (float) $payment->total : (float) $invoice->amount_paid;
                $balance = max(0.0, (float) $invoice->balance_due);
                $before = round($balance + $allocated, 2);
            }

            return [
                'invoice' => $invoice,
                'outstanding_before' => $before,
                'allocated' => $allocated,
                'balance' => $balance,
            ];
        })->values();
    }

    /**
     * Generate a PDF receipt for the payment and store it in the payment_receipt media collection.
     */
    public function generateReceiptPdf(Document $payment): void
    {
        $payment->load('party.business', 'party.addresses');

        $pdf = Pdf::loadView('pdf.payment-receipt', [
            'payment' => $payment,
            'lines' => $this->receiptLines($payment),
        ]);

        $payment->clearMediaCollection('payment_receipt');

        $payment->addMediaFromString($pdf->output())
            ->usingFileName('receipt-'.($payment->document_number ?? $payment->id).'.pdf')
            ->usingName('Receipt '.($payment->document_number ?? $payment->id))
            ->toMediaCollection('payment_receipt');
    }

    /**
     * Email the payment receipt to the client's invoice contacts. Logged and
     * swallowed on failure — a receipt that fails to send must not undo an
     * already-recorded payment.
     */
    public function sendReceipt(Document $payment): void
    {
        try {
            $recipientEmails = $this->resolveRecipients($payment);

            if ($recipientEmails === []) {
                return;
            }

            $this->generateReceiptPdf($payment);
            $payment->refresh();

            $templates = app(InvoiceEmailTemplateService::class);

            foreach ($recipientEmails as $recipient) {
                $rendered = $templates->renderReceipt($payment, $recipient['name'] !== '' ? explode(' ', $recipient['name'])[0] : '');

                Mail::mailer('nettmail')->to($recipient['email'])->send(
                    new PaymentReceiptMail($payment, $rendered['subject'], $rendered['html']),
                );
            }

            $payment->activities()->create([
                'activity_type' => 'receipt_sent',
                'description' => 'Payment receipt emailed to '.implode(', ', array_column($recipientEmails, 'email')).'.',
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to send payment receipt.', ['payment_id' => $payment->id, 'exception' => $e]);
        }
    }

    /**
     * Send a reminder email for one invoice, using the given reminder template.
     * Called both by the billing:send-reminders schedule and by the manual
     * "Send Email" action on the sales invoices list.
     *
     * @throws RuntimeException if the invoice has no resolvable recipients.
     */
    public function sendReminder(
        Document $invoice,
        BillingEmailTemplate $reminder,
        ?User $by,
        ?string $subjectOverride = null,
        ?string $bodyOverride = null,
    ): void {
        $recipients = $this->resolveRecipients($invoice);

        if ($recipients === []) {
            throw new RuntimeException('No recipients found for '.($invoice->party?->displayName ?? 'this client').'.');
        }

        $this->ensureInvoicePdf($invoice);

        $templates = app(InvoiceEmailTemplateService::class);

        foreach ($recipients as $recipient) {
            $firstName = $recipient['name'] !== '' ? explode(' ', $recipient['name'])[0] : '';

            $rendered = $subjectOverride !== null || $bodyOverride !== null
                ? $templates->renderWithOverride($invoice, $reminder, $subjectOverride, $bodyOverride, $firstName)
                : $templates->render($invoice, $reminder, $firstName);

            Mail::mailer('nettmail')->to($recipient['email'])->send(
                new SalesInvoiceMail($invoice, $rendered['subject'], $rendered['html']),
            );
        }

        app(DocumentService::class)->recordActivity(
            $invoice,
            $by,
            'reminder_sent',
            "Reminder email ({$reminder->name}) sent to ".implode(', ', array_column($recipients, 'email')).'.',
        );
    }

    /**
     * Send a fully ad hoc email for one invoice — no underlying BillingEmailTemplate,
     * subject/body authored directly in the "Send Email" modal for this send only.
     *
     * @throws RuntimeException if the invoice has no resolvable recipients.
     */
    public function sendCustomEmail(Document $invoice, string $subject, string $body, ?User $by): void
    {
        $recipients = $this->resolveRecipients($invoice);

        if ($recipients === []) {
            throw new RuntimeException('No recipients found for '.($invoice->party?->displayName ?? 'this client').'.');
        }

        $this->ensureInvoicePdf($invoice);

        $templates = app(InvoiceEmailTemplateService::class);

        foreach ($recipients as $recipient) {
            $firstName = $recipient['name'] !== '' ? explode(' ', $recipient['name'])[0] : '';
            $rendered = $templates->renderCustom($invoice, $subject, $body, $firstName);

            Mail::mailer('nettmail')->to($recipient['email'])->send(
                new SalesInvoiceMail($invoice, $rendered['subject'], $rendered['html']),
            );
        }

        app(DocumentService::class)->recordActivity(
            $invoice,
            $by,
            'custom_email_sent',
            'Custom email sent to '.implode(', ', array_column($recipients, 'email')).'.',
        );
    }

    /**
     * Resolve recipient email addresses from contact assignments flagged receives_invoices=true.
     *
     * @return string[]
     */
    public function resolveRecipients(Document $invoice): array
    {
        if ($invoice->party_id === null) {
            return [];
        }

        return $invoice->party
            ->contactAssignments()
            ->where('receives_invoices', true)
            ->where('is_active', true)
            ->with('person')
            ->get()
            ->map(fn ($ca) => $ca->person?->email !== null
                ? ['name' => $ca->person->full_name, 'email' => $ca->person->email]
                : null
            )
            ->filter()
            ->unique('email')
            ->values()
            ->all();
    }

    private function resolveRecipientEmails(Document $invoice): array
    {
        return array_column($this->resolveRecipients($invoice), 'email');
    }

    private function resolvePaymentTermId(Party $client, ?string $explicit): ?string
    {
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }

        $clientTermId = $client->relationships()
            ->where('relationship_type', 'client')
            ->first()
            ?->payment_term_id;

        return $clientTermId ?? $this->billingSettings->default_payment_term_id;
    }

    private function resolveDueDate(Carbon $issueDate, ?string $paymentTermId): ?Carbon
    {
        if ($paymentTermId === null) {
            return null;
        }

        $term = PaymentTerm::find($paymentTermId);

        if ($term === null) {
            return null;
        }

        return $this->dueDateCalculator->calculate(
            $issueDate,
            $term,
            $this->billingSettings->billing_period_day,
        );
    }
}
