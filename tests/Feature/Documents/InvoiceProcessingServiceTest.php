<?php

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentActivity;
use App\Modules\Core\Models\DocumentLine;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\DocumentTextExtractor;
use App\Modules\Core\Services\LlmService;
use App\Modules\Core\Services\PartyService;
use App\Modules\Core\Settings\CompanySettings;
use App\Modules\Core\Settings\CurrencySettings;
use App\Modules\Purchasing\DTO\ExtractedInvoice;
use App\Modules\Purchasing\DTO\ExtractedInvoiceLine;
use App\Modules\Purchasing\DTO\ExtractedPaymentNotification;
use App\Modules\Purchasing\Jobs\ProcessInvoiceDocument;
use App\Modules\Purchasing\Services\AccountResolver;
use App\Modules\Purchasing\Services\DocumentKindClassifier;
use App\Modules\Purchasing\Services\DocumentService;
use App\Modules\Purchasing\Services\DuplicateInvoiceMerger;
use App\Modules\Purchasing\Services\ExchangeRateService;
use App\Modules\Purchasing\Services\InvoiceProcessingService;
use App\Modules\Purchasing\Services\PaymentEvidenceRecorder;
use App\Modules\Purchasing\Services\PaymentNotificationMatcher;
use App\Modules\Purchasing\Services\PaymentNotificationProcessingService;
use App\Modules\Purchasing\Services\PostingRuleService;
use App\Modules\Purchasing\Services\SupplierPayableAccountService;
use App\Modules\Purchasing\Services\SupplierResolver;
use App\Modules\Purchasing\Settings\PurchasingSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    $this->actingAs(User::factory()->create());

    // Shared account for account resolver to find
    $this->account = Account::factory()->create([
        'code' => '5210',
        'name' => 'IT & Software',
        'is_active' => true,
        'allow_direct_posting' => true,
    ]);

    // Mock DocumentTextExtractor to avoid actual filesystem/pdftotext calls
    $this->extractorMock = Mockery::mock(DocumentTextExtractor::class);
    $this->extractorMock->allows('extract')->andReturn('fake extracted invoice text')->byDefault();

    // Mock LlmService to avoid live API calls
    $this->llmMock = Mockery::mock(LlmService::class);

    $this->paymentNotificationMatcher = app(PaymentNotificationMatcher::class);

    // Built manually (not via the container) so it shares the same LlmService
    // mock as the invoice pipeline — extractPaymentNotification() calls land
    // on $this->llmMock too.
    $this->paymentNotificationProcessor = new PaymentNotificationProcessingService(
        llm: $this->llmMock,
        matcher: $this->paymentNotificationMatcher,
        purchasingSettings: app(PurchasingSettings::class),
    );

    $this->service = new InvoiceProcessingService(
        extractor: $this->extractorMock,
        llm: $this->llmMock,
        supplierResolver: app(SupplierResolver::class),
        accountResolver: app(AccountResolver::class),
        exchangeRateService: app(ExchangeRateService::class),
        postingRuleService: app(PostingRuleService::class),
        currencySettings: app(CurrencySettings::class),
        purchasingSettings: app(PurchasingSettings::class),
        companySettings: app(CompanySettings::class),
        classifier: app(DocumentKindClassifier::class),
        paymentNotificationProcessor: $this->paymentNotificationProcessor,
        paymentNotificationMatcher: $this->paymentNotificationMatcher,
        duplicateInvoiceMerger: app(DuplicateInvoiceMerger::class),
        paymentEvidenceRecorder: app(PaymentEvidenceRecorder::class),
        supplierPayableAccountService: app(SupplierPayableAccountService::class),
    );
});

/**
 * Build a fake ExtractedInvoice with one line.
 *
 * @param  ExtractedInvoiceLine[]  $lines
 */
function fakeExtracted(array $lines = [], float $confidence = 0.95): ExtractedInvoice
{
    return new ExtractedInvoice(
        supplierName: 'Acme Hosting (Pty) Ltd',
        supplierTaxNumber: '4123456789',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'INV-2024-001',
        issueDate: Carbon::parse('2024-01-15'),
        dueDate: Carbon::parse('2024-02-14'),
        currency: config('currency.base', 'ZAR'),
        subtotal: 1000.0,
        taxTotal: 150.0,
        total: 1150.0,
        lines: $lines,
        confidence: $confidence,
        warnings: [],
    );
}

function fakeLine(string $description = 'Monthly hosting fee', ?string $accountCode = '5210'): ExtractedInvoiceLine
{
    return new ExtractedInvoiceLine(
        description: $description,
        quantity: 1,
        unitPrice: 1000,
        lineTotal: 1000,
        taxRate: null,
        suggestedAccountCode: $accountCode,
        accountConfidence: 0.92,
        accountReason: 'IT service',
    );
}

/**
 * Attach a fake media item to a document (bypasses actual file storage).
 */
function attachFakeMedia(Document $document): void
{
    Media::create([
        'model_type' => (new Document)->getMorphClass(),
        'model_id' => $document->id,
        'uuid' => Str::uuid(),
        'collection_name' => 'source_document',
        'name' => 'invoice',
        'file_name' => 'invoice.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'local',
        'conversions_disk' => 'local',
        'size' => 1024,
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ]);
}

it('creates document lines from extracted invoice data', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($document);

    expect(DocumentLine::where('document_id', $document->id)->count())->toBe(1);

    $line = DocumentLine::where('document_id', $document->id)->first();
    expect($line->description)->toBe('Monthly hosting fee')
        ->and($line->quantity)->toBe('1.00')
        ->and($line->unit_price)->toBe('1000.00');
});

it('does not duplicate lines when the job runs twice', function (): void {
    // process() appends lines; the queued job has tries=3, so a retry after a
    // partial failure must clear the previous attempt's lines first.
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $job = new ProcessInvoiceDocument($document);
    $job->handle($this->service);
    $job->handle($this->service); // simulated queue retry

    expect(DocumentLine::where('document_id', $document->id)->count())->toBe(1);
});

it('flags the document when the processing job fails permanently', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();

    (new ProcessInvoiceDocument($document))->failed(new RuntimeException('LLM exploded'));

    expect($document->fresh()->metadata['extraction_failed'] ?? false)->toBeTrue()
        ->and(DocumentActivity::where('document_id', $document->id)
            ->where('activity_type', 'extraction_failed')
            ->exists())->toBeTrue();
});

it('clears the extraction failure flag on successful processing', function (): void {
    $document = Document::factory()->purchaseInvoice()->create([
        'metadata' => ['extraction_failed' => true],
    ]);
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($document);

    expect($document->fresh()->metadata['extraction_failed'] ?? false)->toBeFalse();
});

it('sets llm_confidence on the document', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([], 0.87));

    $this->service->process($document);

    expect((float) $document->fresh()->llm_confidence)->toBe(0.87);
});

it('sets source to llm_extracted', function (): void {
    $document = Document::factory()->purchaseInvoice()->create(['source' => 'manual']);
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted());

    $this->service->process($document);

    expect($document->fresh()->source)->toBe('llm_extracted');
});

it('records an llm_extracted activity', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($document);

    $activity = DocumentActivity::where('document_id', $document->id)
        ->where('activity_type', 'llm_extracted')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->description)->toContain('95%');
});

it('sets the llm account suggestion on lines', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($document);

    $line = DocumentLine::where('document_id', $document->id)->first();
    expect($line->llm_account_suggestion)->toBe($this->account->id);
});

it('throws when no source document is attached', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();

    expect(fn () => $this->service->process($document))
        ->toThrow(RuntimeException::class, 'No source document');
});

// --- Supplier payable sub-account ---

it('posts the invoice to the resolved supplier\'s own payable sub-account, not the shared control account', function (): void {
    $control = Account::factory()->create(['code' => '2000', 'allow_direct_posting' => true]);

    $document = Document::factory()->purchaseInvoice()->create(['party_id' => null, 'payable_account_id' => $control->id]);
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));
    $this->service->process($document);

    $doc = $document->fresh();

    expect($doc->payable_account_id)->not->toBe($control->id)
        ->and($doc->payableAccount->parent_id)->toBe($control->id)
        ->and($doc->payableAccount->allow_direct_posting)->toBeFalse()
        ->and($control->fresh()->allow_direct_posting)->toBeFalse();
});

it('reuses the same supplier sub-account across multiple invoices for the same supplier', function (): void {
    Account::factory()->create(['code' => '2000', 'allow_direct_posting' => true]);

    $this->llmMock->allows('extractInvoice')->andReturnValues([fakeExtracted([fakeLine()]), fakeExtracted([fakeLine()])]);

    $first = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($first);
    $this->service->process($first);

    // Different invoice number so it isn't treated as a duplicate/resend.
    $second = Document::factory()->purchaseInvoice()->create(['party_id' => null, 'reference' => 'INV-2024-002']);
    attachFakeMedia($second);
    $this->service->process($second);

    expect($first->fresh()->payable_account_id)->toBe($second->fresh()->payable_account_id);
});

// --- Foreign currency ---

it('leaves exchange rate at 1.0 and no foreign amounts for a ZAR invoice', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($document);

    $doc = $document->fresh();
    expect($doc->currency)->toBe(config('currency.base', 'ZAR'))
        ->and((float) $doc->exchange_rate)->toBe(1.0)
        ->and($doc->exchange_rate_date)->toBeNull()
        ->and($doc->foreign_total)->toBeNull();
});

// --- VAT / tax handling ---

it('does not double-count VAT when LLM extracts VAT-inclusive line prices with an explicit tax rate', function (): void {
    // Reproduces real bug: invoice total R4085 (VAT-inclusive at 15%).
    // LLM extracted unit prices as shown on invoice (VAT-inclusive) and also
    // set tax_rate = 15 on each line, causing the system to add 15% on top of
    // amounts that already include VAT, producing total = R4697.75 instead of R4085.
    // VAT is only split for a VAT-registered business.
    app(CompanySettings::class)->fill(['tax_number' => '4123456789'])->save();

    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    // Simulate the real invoice: five lines whose totals sum to R4085 (incl. VAT)
    // LLM sets tax_rate=15 on each — these are the VAT-inclusive amounts.
    $vatInclusiveLines = [
        new ExtractedInvoiceLine('Service A', 1, 740.00, 740.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Service B', 1, 1820.00, 1820.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Service C', 1, 1610.00, 1610.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Service D', 1, 130.00, 130.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Discount', 1, -215.00, -215.00, 15.0, '5210', 0.9, ''),
    ];

    // sum(lineTotal) = 4085, which equals extracted.total → prices are VAT-inclusive
    $extracted = new ExtractedInvoice(
        supplierName: 'Hosting Co',
        supplierTaxNumber: '4123456789',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'INV-001',
        issueDate: Carbon::parse('2026-02-01'),
        dueDate: Carbon::parse('2026-03-01'),
        currency: config('currency.base', 'ZAR'),
        subtotal: 3552.17,
        taxTotal: 532.83,
        total: 4085.00,
        lines: $vatInclusiveLines,
        confidence: 0.95,
        warnings: [],
    );

    $this->llmMock->allows('extractInvoice')->andReturn($extracted);
    $this->service->process($document);

    $doc = $document->fresh();

    // The recorded total must match the original invoice — not be inflated by double VAT
    expect((float) $doc->total)->toBe(4085.00);
});

it('keeps the authoritative invoice amount on VAT-inclusive lines (no cent drift)', function (): void {
    // Regression for invoice #12255 (ITAD): VAT-inclusive monitor line shown as
    // R700.00 gross. Recomputing VAT as 15% of the rounded ex-VAT (608.70) yields
    // 91.31 → gross 700.01. Deriving VAT by subtraction (700 − 608.70 = 91.30)
    // must keep the line gross at exactly R700.00.
    app(CompanySettings::class)->fill(['tax_number' => '4830301166'])->save();

    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    // Amounts as shown on the invoice (VAT-inclusive), summing to the 829 total.
    $lines = [
        new ExtractedInvoiceLine('Used 22 Inch Wide Lcd Monitor', 1, 700.00, 700.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Kettle Power Cord - Single', 1, 0.00, 0.00, 15.0, '5210', 0.9, ''),
        new ExtractedInvoiceLine('Shipping (Economy Door to Door)', 1, 129.00, 129.00, 15.0, '5210', 0.9, ''),
    ];

    $extracted = new ExtractedInvoice(
        supplierName: 'ITAD AFRICA (PTY) LTD',
        supplierTaxNumber: '4830301166',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: '#12255',
        issueDate: Carbon::parse('2026-08-06'),
        dueDate: null,
        currency: config('currency.base', 'ZAR'),
        subtotal: 700.00,
        taxTotal: 108.13,
        total: 829.00,
        lines: $lines,
        confidence: 0.85,
        warnings: [],
    );

    $this->llmMock->allows('extractInvoice')->andReturn($extracted);
    $this->service->process($document);

    $monitor = DocumentLine::where('document_id', $document->id)
        ->where('description', 'Used 22 Inch Wide Lcd Monitor')
        ->first();

    expect((float) $monitor->line_total + (float) $monitor->tax_amount)->toBe(700.00)
        ->and((float) $monitor->tax_amount)->toBe(91.30)
        ->and((float) $document->fresh()->total)->toBe(829.00)
        ->and((float) $document->fresh()->tax_total)->toBe(108.13);
});

it('never splits VAT off a line when the business has no VAT number configured', function (): void {
    // Company settings default tax_number is blank — not VAT registered.
    // Supplier VAT is not recoverable, so the invoiced amount is the full
    // cost: the line must record the gross R250.00, not the ex-VAT R219.30.
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $line = new ExtractedInvoiceLine('Credit Balance Update', 1, 250.00, 250.00, 14.0, '5210', 0.9, '');

    $extracted = new ExtractedInvoice(
        supplierName: 'DiaMatrix C.C.',
        supplierTaxNumber: '4070203098',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: '31921',
        issueDate: Carbon::parse('2014-06-28'),
        dueDate: Carbon::parse('2014-07-01'),
        currency: config('currency.base', 'ZAR'),
        subtotal: 219.30,
        taxTotal: 30.70,
        total: 250.00,
        lines: [$line],
        confidence: 0.85,
        warnings: [],
    );

    $this->llmMock->allows('extractInvoice')->andReturn($extracted);
    $this->service->process($document);

    $stored = DocumentLine::where('document_id', $document->id)->first();

    expect((float) $stored->line_total)->toBe(250.00)
        ->and((float) $stored->tax_amount)->toBe(0.0)
        ->and($stored->tax_rate)->toBeNull()
        ->and((float) $document->fresh()->total)->toBe(250.00);
});

it('sets exchange rate and foreign amounts when invoice is in USD', function (): void {
    // USD rate: 1 ZAR = 0.054674 USD  →  1 USD = 18.29 ZAR (approx)
    Http::fake(['*' => Http::response([
        'result' => 'success',
        'base_code' => config('currency.base', 'ZAR'),
        'conversion_rates' => [config('currency.base', 'ZAR') => 1.0, 'USD' => 0.054674],
    ], 200)]);

    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $usdLine = new ExtractedInvoiceLine(
        description: 'Cloud hosting',
        quantity: 1,
        unitPrice: 100.0,   // $100 USD
        lineTotal: 100.0,
        taxRate: null,
        suggestedAccountCode: '5210',
        accountConfidence: 0.9,
        accountReason: 'IT service',
    );

    $usdExtracted = new ExtractedInvoice(
        supplierName: 'AWS',
        supplierTaxNumber: null,
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'AWS-001',
        issueDate: Carbon::parse('2024-01-15'),
        dueDate: null,
        currency: 'USD',
        subtotal: 100.0,
        taxTotal: 0.0,
        total: 100.0,
        lines: [$usdLine],
        confidence: 0.95,
        warnings: [],
    );

    $this->llmMock->allows('extractInvoice')->andReturn($usdExtracted);

    $this->service->process($document);

    $doc = $document->fresh();
    $line = DocumentLine::where('document_id', $document->id)->first();

    $expectedRate = round(1 / 0.054674, 6);

    expect($doc->currency)->toBe('USD')
        ->and((float) $doc->exchange_rate)->toBe($expectedRate)
        ->and($doc->exchange_rate_date)->not->toBeNull()
        ->and((bool) $doc->exchange_rate_provisional)->toBeTrue()
        ->and((float) $line->foreign_unit_price)->toBe(100.0)
        ->and((float) $line->foreign_line_total)->toBe(100.0)
        ->and($line->foreign_tax_amount)->not->toBeNull()
        ->and((float) $line->unit_price)->toBe(round(100.0 * $expectedRate, 2));
});

// --- Payment notification classification & matching ---

it('reclassifies a dropped file as a payment notification and skips invoice extraction', function (): void {
    $document = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($document);

    $this->extractorMock->allows('extract')->andReturn(
        'PayPal — You sent a payment of $100.00 USD to Acme Hosting. Receipt for your payment.'
    );

    $this->llmMock->expects('extractPaymentNotification')->once()->andReturn(new ExtractedPaymentNotification(
        paymentDate: Carbon::parse('2024-01-16'),
        paidAmount: 1150.0,
        paidCurrency: 'ZAR',
        referenceText: 'INV-2024-001',
        payeeName: 'Acme Hosting',
        method: 'PayPal',
        confirmed: true,
        confidence: 0.9,
        warnings: [],
    ));

    $this->service->process($document);

    $document->refresh();

    expect($document->document_type)->toBe('payment_notification')
        ->and($document->currency)->toBe('ZAR')
        ->and((float) $document->total)->toBe(1150.0)
        ->and(DocumentLine::where('document_id', $document->id)->count())->toBe(0);
});

it('matches order-independently: a payment notification arriving before the invoice still auto-merges once the invoice is processed', function (): void {
    // 1. Payment notification arrives first — no invoice exists yet, so it stays pending.
    $paymentDoc = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($paymentDoc);

    $this->extractorMock->allows('extract')->andReturnValues([
        'PayPal — You sent a payment of $100.00 USD to Acme Hosting. Receipt for your payment.',
        'fake extracted invoice text',
    ]);
    $this->llmMock->allows('extractPaymentNotification')->andReturn(new ExtractedPaymentNotification(
        paymentDate: Carbon::now()->subDays(5),
        paidAmount: 1150.0,
        paidCurrency: 'ZAR',
        referenceText: 'INV-2024-001',
        payeeName: 'Acme Hosting',
        method: 'PayPal',
        confirmed: true,
        confidence: 0.9,
        warnings: [],
    ));

    $this->service->process($paymentDoc);

    expect($paymentDoc->fresh()->document_type)->toBe('payment_notification');

    // 2. The invoice it settles arrives afterwards and should auto-merge on processing.
    $invoiceDoc = Document::factory()->purchaseInvoice()->create([
        'document_number' => 'PINV-2024-00099',
        'issue_date' => now()->subDays(10)->toDateString(),
    ]);
    attachFakeMedia($invoiceDoc);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));

    $this->service->process($invoiceDoc);

    expect(Document::find($paymentDoc->id))->toBeNull()
        ->and($invoiceDoc->fresh()->metadata['payment_notification']['payee_name'] ?? null)->toBe('Acme Hosting');
});

// --- Duplicate invoice resends ---

it('attaches a resent/duplicate invoice to the original instead of creating a second invoice', function (): void {
    // party_id left null so SupplierResolver actually resolves (and reuses) the
    // same supplier by tax number on both calls — the factory default would
    // otherwise assign each document its own random, unrelated party.
    $original = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($original);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));
    $this->service->process($original);

    expect(DocumentLine::where('document_id', $original->id)->count())->toBe(1);

    // Same invoice resent as a different file (e.g. the supplier's "paid" reissue)
    // — same supplier and invoice number extracted again.
    $resend = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($resend);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));
    $this->service->process($resend);

    expect(Document::find($resend->id))->toBeNull()
        ->and(DocumentLine::where('document_id', $original->id)->count())->toBe(1)
        ->and(DocumentActivity::where('document_id', $original->id)
            ->where('activity_type', 'duplicate_invoice_attached')
            ->exists())->toBeTrue();
});

it('does not merge two distinct recurring invoices with the same amount and no paid language', function (): void {
    // A recurring supplier (hosting, rent, retainer) routinely bills the same
    // amount roughly monthly — same party, same-ish amount, ~30 days apart is
    // normal billing, not a duplicate. Only the invoice number distinguishes
    // them, and neither carries paid-evidence language, so fuzzy matching
    // must not kick in.
    $january = new ExtractedInvoice(
        supplierName: 'Acme Hosting (Pty) Ltd',
        supplierTaxNumber: '4123456789',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'INV-2024-001',
        issueDate: Carbon::parse('2024-01-15'),
        dueDate: Carbon::parse('2024-02-14'),
        currency: config('currency.base', 'ZAR'),
        subtotal: 1000.0,
        taxTotal: 150.0,
        total: 1150.0,
        lines: [fakeLine()],
        confidence: 0.95,
        warnings: [],
    );

    $february = new ExtractedInvoice(
        supplierName: 'Acme Hosting (Pty) Ltd',
        supplierTaxNumber: '4123456789',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'INV-2024-002',
        issueDate: Carbon::parse('2024-02-14'),
        dueDate: Carbon::parse('2024-03-15'),
        currency: config('currency.base', 'ZAR'),
        subtotal: 1000.0,
        taxTotal: 150.0,
        total: 1150.0,
        lines: [fakeLine()],
        confidence: 0.95,
        warnings: [],
    );

    $this->llmMock->allows('extractInvoice')->andReturnValues([$january, $february]);

    $januaryDoc = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($januaryDoc);
    $this->service->process($januaryDoc);

    $februaryDoc = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($februaryDoc);
    $this->service->process($februaryDoc);

    expect(Document::find($februaryDoc->id))->not->toBeNull()
        ->and(Document::where('document_type', 'purchase_invoice')->count())->toBe(2)
        ->and(DocumentLine::where('document_id', $januaryDoc->id)->count())->toBe(1)
        ->and(DocumentLine::where('document_id', $februaryDoc->id)->count())->toBe(1);
});

// --- Payment evidence: GL payment recording without duplication ---

it('does not double-record a payment when both a bank notification and a supplier receipt confirm the same payment', function (): void {
    // 1. Unpaid invoice arrives and is posted.
    $original = Document::factory()->purchaseInvoice()->create(['party_id' => null, 'status' => 'received', 'issue_date' => null]);
    attachFakeMedia($original);

    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()]));
    $this->service->process($original);
    $original->refresh();

    app(DocumentService::class)->post($original, User::factory()->create());
    $original->refresh();
    expect($original->status)->toBe('posted');

    // 2. A bank payment notification arrives and settles it — creates the GL payment.
    $bankDoc = Document::factory()->purchaseInvoice()->create();
    attachFakeMedia($bankDoc);

    $this->extractorMock->allows('extract')->andReturn(
        'FNB Connect — Proof of Payment. Beneficiary: Acme Hosting. Amount: R1150.00. Reference: INV-2024-001'
    );
    $this->llmMock->allows('extractPaymentNotification')->andReturn(new ExtractedPaymentNotification(
        paymentDate: Carbon::parse($original->issue_date->toDateString())->addDay(),
        paidAmount: 1150.0,
        paidCurrency: 'ZAR',
        referenceText: 'INV-2024-001',
        payeeName: 'Acme Hosting',
        method: 'EFT',
        confirmed: true,
        confidence: 0.9,
        warnings: [],
    ));
    $this->service->process($bankDoc);

    $original->refresh();
    expect((float) $original->balance_due)->toBe(0.0)
        ->and($original->status)->toBe('paid')
        ->and($original->childDocuments()
            ->wherePivot('relationship_type', 'payment_for')
            ->where('document_type', 'payment')
            ->count())->toBe(1);

    // 3. The supplier's own "paid" receipt arrives afterwards, under its own
    // receipt number (no reference match) — must attach as evidence only,
    // not create a second GL payment.
    $receipt = Document::factory()->purchaseInvoice()->create(['party_id' => null, 'issue_date' => null]);
    attachFakeMedia($receipt);

    $this->extractorMock->allows('extract')->andReturn(<<<'TEXT'
        Tax Invoice / Receipt #RCPT-9001
        Subtotal: 1000.00
        VAT No: 4123456789
        Amount Paid: 1150.00
        Balance Due: R0.00
        TEXT);
    $this->llmMock->allows('extractInvoice')->andReturn(new ExtractedInvoice(
        supplierName: 'Acme Hosting (Pty) Ltd',
        supplierTaxNumber: '4123456789',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: 'RCPT-9001',
        issueDate: Carbon::parse($original->issue_date->toDateString())->addDays(2),
        dueDate: null,
        currency: config('currency.base', 'ZAR'),
        subtotal: 1000.0,
        taxTotal: 150.0,
        total: 1150.0,
        lines: [],
        confidence: 0.9,
        warnings: [],
    ));
    $this->service->process($receipt);

    expect(Document::find($receipt->id))->toBeNull();

    $original->refresh();
    expect($original->childDocuments()
        ->wherePivot('relationship_type', 'payment_for')
        ->where('document_type', 'payment')
        ->count())->toBe(1)
        ->and(DocumentActivity::where('document_id', $original->id)
            ->where('activity_type', 'payment_evidence_noted')
            ->exists())->toBeTrue();
});

it('stashes payment evidence against a standalone invoice that arrives already paid with no earlier version to merge into', function (): void {
    // e.g. a WHMCS invoice pre-settled by an existing account credit balance
    // — there's no prior "unpaid" invoice for it to be a duplicate/reissue
    // of, so it must keep its own line(s) and record the evidence against
    // itself instead of searching for something to merge into.
    $document = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($document);

    $this->extractorMock->allows('extract')->andReturn(<<<'TEXT'
        Invoice #1730422
        Sub Total    $18.95 USD
        Credit       $18.95 USD
        Total        $0.00 USD
        Balance      $0.00 USD
        TEXT);
    $this->llmMock->allows('extractInvoice')->andReturn(fakeExtracted([fakeLine()], confidence: 0.9));

    $this->service->process($document);

    $document->refresh();
    expect(DocumentLine::where('document_id', $document->id)->count())->toBe(1)
        ->and($document->status)->toBe('received')
        // Evidence is capped to the invoice's own recorded balance (sum of
        // its lines), not the extracted header total.
        ->and((float) ($document->metadata['pending_payment']['amount'] ?? 0))->toBe(1000.0)
        ->and(DocumentActivity::where('document_id', $document->id)
            ->where('activity_type', 'payment_evidence_pending')
            ->exists())->toBeTrue();

    // Once reviewed, approved, and posted, the stashed evidence replays and
    // the invoice settles automatically.
    $user = User::factory()->create();
    app(DocumentService::class)->markAsReviewed($document, $user);
    app(DocumentService::class)->approve($document, $user);
    app(DocumentService::class)->post($document, $user);

    $document->refresh();
    expect($document->status)->toBe('paid')
        ->and((float) $document->balance_due)->toBe(0.0);
});

it('uses the invoice own recorded total, not a zero extracted header total, when an account credit offsets it to $0', function (): void {
    // Real bug: WHMCS nets "Total" to $0.00 when an existing account credit
    // covers the full charge. That's not "amount paid = $0" — the cost was
    // genuinely incurred (the credit is what settled it) — so the extracted
    // header total (0.00) must not be used as the payment amount, or
    // PaymentEvidenceRecorder's `amount <= 0` guard silently no-ops.
    Http::fake(['*' => Http::response([
        'result' => 'success',
        'base_code' => config('currency.base', 'ZAR'),
        'conversion_rates' => [config('currency.base', 'ZAR') => 1.0, 'USD' => 0.054674],
    ], 200)]);

    $document = Document::factory()->purchaseInvoice()->create(['party_id' => null]);
    attachFakeMedia($document);

    $this->extractorMock->allows('extract')->andReturn(<<<'TEXT'
        Invoice #1730422
        Sub Total    $18.95 USD
        Credit       $18.95 USD
        Total        $0.00 USD
        Balance      $0.00 USD
        TEXT);
    $this->llmMock->allows('extractInvoice')->andReturn(new ExtractedInvoice(
        supplierName: 'WHMCS Limited',
        supplierTaxNumber: 'GB 927 7746 76',
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: '1730422',
        issueDate: Carbon::parse('2014-06-22'),
        dueDate: Carbon::parse('2014-06-27'),
        currency: 'USD',
        subtotal: 18.95,
        taxTotal: 0.0,
        total: 0.0,
        lines: [new ExtractedInvoiceLine(
            description: 'Monthly Lease',
            quantity: 1,
            unitPrice: 18.95,
            lineTotal: 18.95,
            taxRate: null,
            suggestedAccountCode: '5210',
            accountConfidence: 0.9,
            accountReason: 'hosting',
        )],
        confidence: 0.82,
        warnings: [],
    ));

    $this->service->process($document);

    $document->refresh();
    // The line's real (converted) cost was incurred regardless of the $0
    // header total — the stashed evidence amount must match it exactly.
    expect((float) $document->total)->toBeGreaterThan(0.0)
        ->and((float) ($document->metadata['pending_payment']['amount'] ?? 0))->toBe((float) $document->total);
});

// --- Per-supplier payment-behaviour notes ---

it('uses the LLM-decided already_paid over generic text detection when the supplier has a payment-behaviour note configured', function (): void {
    $party = app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'WHMCS Reseller Pty Ltd',
        'status' => 'active',
    ], ['supplier']);
    $party->relationships->firstWhere('relationship_type', 'supplier')
        ->mergeMetadata(['payment_behavior_notes' => 'This supplier always sends the invoice already paid.']);

    // Document already has the supplier linked (e.g. a reprocess), so the
    // note is available before the LLM call — mirrors how supplier history
    // is only used once the party is already known.
    $document = Document::factory()->purchaseInvoice()->create(['party_id' => $party->id]);
    attachFakeMedia($document);

    // Text has NO paid-evidence language the generic classifier would catch —
    // only the LLM's own already_paid=true (informed by the note) should count.
    $this->extractorMock->allows('extract')->andReturn('Invoice #999. Total: R100.00.');
    $this->llmMock->allows('extractInvoice')->andReturn(new ExtractedInvoice(
        supplierName: 'WHMCS Reseller Pty Ltd',
        supplierTaxNumber: null,
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: '999',
        issueDate: Carbon::parse('2026-01-01'),
        dueDate: null,
        currency: config('currency.base', 'ZAR'),
        subtotal: 100.0,
        taxTotal: 0.0,
        total: 100.0,
        lines: [fakeLine()],
        confidence: 0.9,
        warnings: [],
        alreadyPaid: true,
    ));

    $this->service->process($document);

    $document->refresh();
    expect((float) ($document->metadata['pending_payment']['amount'] ?? 0))->toBe((float) $document->total);
});

it('ignores a false already_paid from a configured supplier note and does not stash evidence', function (): void {
    $party = app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Regular Supplier Pty Ltd',
        'status' => 'active',
    ], ['supplier']);
    $party->relationships->firstWhere('relationship_type', 'supplier')
        ->mergeMetadata(['payment_behavior_notes' => 'This supplier always sends the invoice already paid.']);

    $document = Document::factory()->purchaseInvoice()->create(['party_id' => $party->id]);
    attachFakeMedia($document);

    // Text DOES contain paid-evidence language the generic classifier would
    // normally catch — but a configured note means the LLM's own
    // already_paid decision (false here) takes over instead.
    $this->extractorMock->allows('extract')->andReturn('Invoice #999. Amount Paid: R100.00. Balance Due: R0.00.');
    $this->llmMock->allows('extractInvoice')->andReturn(new ExtractedInvoice(
        supplierName: 'Regular Supplier Pty Ltd',
        supplierTaxNumber: null,
        supplierEmail: null,
        supplierPhone: null,
        invoiceNumber: '999',
        issueDate: Carbon::parse('2026-01-01'),
        dueDate: null,
        currency: config('currency.base', 'ZAR'),
        subtotal: 100.0,
        taxTotal: 0.0,
        total: 100.0,
        lines: [fakeLine()],
        confidence: 0.9,
        warnings: [],
        alreadyPaid: false,
    ));

    $this->service->process($document);

    $document->refresh();
    expect($document->metadata['pending_payment'] ?? null)->toBeNull();
});
