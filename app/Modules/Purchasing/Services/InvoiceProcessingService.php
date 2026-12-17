<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentLine;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Services\DocumentTextExtractor;
use App\Modules\Core\Services\LlmService;
use App\Modules\Core\Settings\CompanySettings;
use App\Modules\Core\Settings\CurrencySettings;
use App\Modules\Purchasing\Settings\PurchasingSettings;
use Illuminate\Support\Facades\Log;

class InvoiceProcessingService
{
    public function __construct(
        private readonly DocumentTextExtractor $extractor,
        private readonly LlmService $llm,
        private readonly SupplierResolver $supplierResolver,
        private readonly AccountResolver $accountResolver,
        private readonly ExchangeRateService $exchangeRateService,
        private readonly PostingRuleService $postingRuleService,
        private readonly CurrencySettings $currencySettings,
        private readonly PurchasingSettings $purchasingSettings,
        private readonly CompanySettings $companySettings,
        private readonly DocumentKindClassifier $classifier,
        private readonly PaymentNotificationProcessingService $paymentNotificationProcessor,
        private readonly PaymentNotificationMatcher $paymentNotificationMatcher,
        private readonly DuplicateInvoiceMerger $duplicateInvoiceMerger,
        private readonly PaymentEvidenceRecorder $paymentEvidenceRecorder,
        private readonly SupplierPayableAccountService $supplierPayableAccountService,
    ) {}

    /**
     * Process an uploaded invoice PDF attached to a Document.
     *
     * Extracts text, calls the LLM, resolves supplier and GL accounts,
     * and populates the document with lines ready for human review.
     */
    public function process(Document $document): void
    {
        $media = $document->getFirstMedia('source_document');

        if (! $media) {
            throw new \RuntimeException("No source document attached to document {$document->id}");
        }

        // 1. Extract text from PDF (pdftotext → Claude vision fallback)
        $text = $this->extractor->extract($media->getPath(), $document);

        // 1a. A dropped file might be a payment notification (PayPal receipt,
        // FNB Connect email) rather than an invoice — reclassify and hand off
        // to the dedicated pipeline instead of running invoice extraction on it.
        if ($this->classifier->classify($text) === DocumentKindClassifier::KIND_PAYMENT_NOTIFICATION) {
            $document->update([
                'document_type' => 'payment_notification',
                'status' => config('documents.types.payment_notification.default_status', 'received'),
            ]);

            $this->paymentNotificationProcessor->process($document, $text);

            return;
        }

        // 2. Build supplier history context and any configured payment-behaviour
        // note if we already know the supplier (both no-ops otherwise — a new
        // supplier isn't resolved until step 4, below).
        $history = $document->party_id ? $this->getSupplierHistory($document->party) : [];
        $paymentBehaviorNotes = $document->party_id ? $this->getSupplierPaymentBehaviorNotes($document->party) : null;

        // 3. Call LLM for structured extraction
        $extracted = $this->llm->extractInvoice($text, $history, $document, $paymentBehaviorNotes);

        // 4. Resolve supplier (no-op if party_id already set)
        $this->supplierResolver->resolve($document, $extracted);
        $document->refresh();

        // 4a. Post to the supplier's own payable sub-account, never the
        // shared control account directly — an account with sub-accounts
        // can't be posted to directly (see Account::booted()). Supplier
        // resolution above always succeeds (falls through to creating a
        // pending supplier), so party_id is guaranteed set here.
        $payableAccount = $this->supplierPayableAccountService->getOrCreateForParty($document->party);

        if ($payableAccount !== null) {
            $document->update(['payable_account_id' => $payableAccount->id]);
        }

        // 5. Resolve currency and exchange rate
        $currency = strtoupper($extracted->currency ?: $this->currencySettings->base_currency);
        $base = strtoupper($this->currencySettings->base_currency);
        $isForeign = $currency !== $base;

        $exchangeRate = 1.0;
        $exchangeRateDate = null;

        if ($isForeign) {
            $exchangeRate = $this->exchangeRateService->getRate($currency);
            $exchangeRateDate = now()->toDateString();
        }

        // 6. Update document header fields (clearing any failure flag from a
        // previous attempt — this run succeeded in extracting)
        $metadata = $document->metadata ?? [];
        unset($metadata['extraction_failed']);

        $document->update([
            'metadata' => $metadata ?: null,
            'reference' => $document->reference ?? $extracted->invoiceNumber,
            'issue_date' => $document->issue_date ?? $extracted->issueDate,
            'due_date' => $document->due_date ?? $extracted->dueDate,
            'currency' => $currency,
            'exchange_rate' => $exchangeRate,
            'exchange_rate_date' => $exchangeRateDate,
            'exchange_rate_provisional' => $isForeign,
            'llm_confidence' => $extracted->confidence,
            'source' => 'llm_extracted',
        ]);

        // 6a. Suppliers sometimes resend the same invoice as a different file
        // (e.g. an "unpaid" copy followed by a "paid" copy, or a "tax invoice
        // / receipt" combo with its own receipt number). That's a reissue,
        // not a second invoice — attach it to the original instead of
        // creating a duplicate row. Invoice number/reference is the reliable
        // signal and always applies. Amount+date fuzzy matching is NOT a
        // reliable duplicate signal on its own — recurring suppliers (hosting,
        // rent, retainers) routinely bill the same amount roughly monthly, so
        // it's only used as a fallback when the document also carries actual
        // paid-evidence language ("receipt", "paid in full", ...), i.e. it's
        // already known to be evidence of payment rather than a new invoice.
        $duplicate = $this->duplicateInvoiceMerger->findDuplicate($document);

        // A configured supplier payment-behaviour note lets the LLM decide
        // "already_paid" directly from the note plus this invoice's own
        // content — more reliable than generic text-pattern matching for a
        // supplier with a known, fixed invoicing style. Suppliers without a
        // note configured keep the existing generic detection unchanged.
        $hasPaidSignal = $paymentBehaviorNotes !== null
            ? (bool) $extracted->alreadyPaid
            : $this->classifier->hasPaidSignal($text);

        if ($duplicate === null && $hasPaidSignal) {
            $duplicate = $this->duplicateInvoiceMerger->findFuzzyDuplicate($document, $extracted->total);
        }

        if ($duplicate !== null) {
            $this->duplicateInvoiceMerger->merge($document, $duplicate);

            if ($hasPaidSignal) {
                $this->paymentEvidenceRecorder->record(
                    $duplicate->fresh(),
                    $extracted->total,
                    $extracted->issueDate ?? now(),
                    $extracted->invoiceNumber,
                    'supplier receipt',
                );
            }

            return;
        }

        // 7. Create document lines with account resolution
        //
        // A blank company VAT/tax number means this business is not VAT
        // registered — VAT charged by suppliers is not recoverable, so it's
        // part of the cost of doing business, not a separate input-tax line.
        // In that case never split tax out: the invoiced amount, whatever it
        // is, is the full cost.
        $vatRegistered = trim($this->companySettings->tax_number) !== '';
        //
        // Tax rate precedence (VAT-registered businesses only):
        //   1. LLM-provided per-line tax_rate (explicit, most accurate)
        //   2. If the header tax_total > 0 but no per-line rate, default to the purchasing settings rate
        //   3. If the header tax_total is zero, no tax on any line
        $headerHasTax = $vatRegistered && $extracted->taxTotal > 0;

        // Detect VAT-inclusive line prices: if sum(extracted line totals) ≈ extracted.total
        // and the invoice has tax, the LLM extracted amounts that already include VAT.
        // In that case we must back-calculate to ex-VAT before storing.
        $extractedLineSum = array_sum(array_map(fn ($l) => $l->lineTotal, $extracted->lines));
        $vatInclusivePrices = $extracted->total > 0
            && $headerHasTax
            && abs($extractedLineSum - $extracted->total) / $extracted->total < 0.02;

        // Suspend the per-line document recalculation (2–4 SUM queries + a
        // save per line) and recalculate once after all lines are created.
        DocumentLine::$recalculatesDocumentTotals = false;

        try {
            foreach ($extracted->lines as $i => $extractedLine) {
                $accountData = $this->accountResolver->resolve(
                    $extractedLine->description,
                    $document->party_id,
                    $extractedLine,
                );

                $taxRate = match (true) {
                    ! $vatRegistered => null,
                    $extractedLine->taxRate !== null => $extractedLine->taxRate,
                    $headerHasTax => $this->purchasingSettings->tax_default_rate,
                    default => null,
                };

                // When prices are VAT-inclusive, back-calculate to the ex-VAT amount so
                // DocumentLine::calculateTotals() doesn't add tax on top of a price that
                // already includes it.
                $pricesIncludeTax = $vatInclusivePrices && $taxRate !== null && $taxRate > 0;
                $divisor = $pricesIncludeTax ? (1 + $taxRate / 100) : 1.0;

                $exVatUnitPrice = round($extractedLine->unitPrice / $divisor, 2);
                // Net line total as DocumentLine::calculateTotals() will compute it,
                // so VAT-by-subtraction below reconstructs the gross exactly.
                $netLineTotal = round((float) $extractedLine->quantity * $exVatUnitPrice, 2);

                // For VAT-inclusive lines, derive VAT by subtraction (gross − net) so the
                // stored gross equals the authoritative invoice amount, rather than
                // recomputing rate × net (which drifts a cent on rounding).
                $statedTax = $pricesIncludeTax
                    ? round($extractedLine->lineTotal - $netLineTotal, 2)
                    : null;

                $line = $document->lines()->make(array_merge([
                    'line_number' => $i + 1,
                    'type' => 'service',
                    'description' => $extractedLine->description,
                    'quantity' => $extractedLine->quantity,
                    'unit_price' => $isForeign
                        ? round($exVatUnitPrice * $exchangeRate, 2)
                        : $exVatUnitPrice,
                    'foreign_unit_price' => $isForeign ? $exVatUnitPrice : null,
                    'foreign_line_total' => $isForeign ? $netLineTotal : null,
                    'tax_rate' => $taxRate,
                ], $accountData));

                if ($statedTax !== null) {
                    $line->taxAmountOverride = $isForeign
                        ? round($statedTax * $exchangeRate, 2)
                        : $statedTax;
                }

                if ($isForeign && $line->foreign_line_total !== null) {
                    $line->foreign_tax_amount = match (true) {
                        $statedTax !== null => $statedTax,
                        $line->tax_rate !== null => round((float) $line->foreign_line_total * ((float) $line->tax_rate / 100), 2),
                        default => 0,
                    };
                }

                $line->save();
            }
        } finally {
            DocumentLine::$recalculatesDocumentTotals = true;
        }

        $document->recalculateTotals();

        // 7a. This invoice carries paid-evidence language but no earlier
        // "unpaid" version was found to merge it into — it's a standalone
        // invoice that arrived already settled (e.g. a supplier tax
        // invoice/receipt combo, or one pre-paid from an existing account
        // credit balance, which nets its own header total to 0 — the cost
        // was still genuinely incurred, so use the document's own recorded
        // total, not the LLM's post-credit header figure). Stash the
        // evidence against itself; it's recorded for real once the invoice
        // is reviewed and posted (see PaymentEvidenceRecorder and
        // DocumentService::recordPendingPurchasePayment()).
        if ($hasPaidSignal) {
            $this->paymentEvidenceRecorder->record(
                $document,
                (float) $document->total,
                $extracted->issueDate ?? now(),
                $extracted->invoiceNumber,
                'supplier receipt',
            );
        }

        // 8. Record LLM extraction activity
        $document->activities()->create([
            'activity_type' => 'llm_extracted',
            'description' => sprintf(
                'Invoice extracted by LLM with %.0f%% confidence. %d line(s) created.',
                $extracted->confidence * 100,
                count($extracted->lines),
            ),
            'metadata' => [
                'confidence' => $extracted->confidence,
                'warnings' => $extracted->warnings,
                'supplier_resolved' => $document->party_id !== null,
            ],
        ]);

        if (! empty($extracted->warnings)) {
            Log::debug('InvoiceProcessingService: LLM warnings', [
                'document_id' => $document->id,
                'warnings' => $extracted->warnings,
            ]);
        }

        // 9. Evaluate autonomous posting rules
        $this->postingRuleService->evaluateAndPost($document);

        // 10. A payment notification for this invoice may have already arrived
        // and be waiting unmatched — check regardless of arrival order.
        $document->refresh();
        $match = $this->paymentNotificationMatcher->findPaymentMatch($document);

        if ($match !== null && $match['confidence'] >= $this->purchasingSettings->payment_match_auto_confidence) {
            $this->paymentNotificationMatcher->merge($document, $match['document'], $match['confidence'], $match['reason']);
        } elseif ($match !== null) {
            $match['document']->update([
                'metadata' => array_merge($match['document']->metadata ?? [], [
                    'suggested_invoice_id' => $document->id,
                    'match_confidence' => $match['confidence'],
                    'match_reason' => $match['reason'],
                ]),
            ]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSupplierHistory(Party $supplier): array
    {
        return Document::query()
            ->where('party_id', $supplier->id)
            ->where('document_type', 'purchase_invoice')
            ->postedOnwards()
            ->orderByDesc('issue_date')
            ->limit(5)
            ->with('lines.account')
            ->get()
            ->map(fn (Document $doc) => [
                'invoice_number' => $doc->reference,
                'total' => $doc->total,
                'lines' => $doc->lines->map(fn ($l) => [
                    'description' => $l->description,
                    'account_code' => $l->account?->code,
                    'account_name' => $l->account?->name,
                ])->toArray(),
            ])
            ->toArray();
    }

    private function getSupplierPaymentBehaviorNotes(Party $supplier): ?string
    {
        return $supplier->relationships->firstWhere('relationship_type', 'supplier')?->payment_behavior_notes;
    }
}
