# Amend sent invoices and roomier line descriptions

**Status:** implemented (2026-12-17)
**Derived from:** [intent.md](./intent.md)

Two independent pieces. §1 (amend) and §2 (multi-line descriptions) can ship separately; §2 is the smaller and has no ledger impact.

## 1. Amend a sent, unpaid sales invoice

### 1.1 How the existing design shapes this

- The ledger is the `postings` SQL view, derived from each document's current status. Nothing writes to it. A sales invoice is "in the ledger" only while its status is `sent` or later, and every line is coded. So **reverting an invoice to `draft` removes its postings from the ledger automatically, and re-sending puts the amended ones back.** "Replace postings on re-send" needs no posting code at all. See `.claude/docs/ledger.md`.
- Lines and the commercial header columns (`total`, `subtotal`, `tax_total`, `issue_date`, `party_id`, `document_number`) are frozen once the invoice is issued (`DocumentLine::saving()/deleting()`, `Document::guardAgainstIssuedMutation()`). Both guards read the persisted status, so once the invoice is back to `draft` normal line editing works with no bypass.
- Status lives in `document_balances`, not `documents`. Every transition goes through `DocumentService::transition()`, which validates against `getAllowedTransitions()`, writes with `saveQuietly()` and records a `DocumentActivity`. The amend transition follows the same path, so `documents:verify-audit-trail` sees a legitimate change.
- `BillingService::sendInvoice()` already does what re-send needs for a `draft`: applies held client credit, regenerates the PDF, emails every recipient, then calls `markAsSent()` (which re-stamps the VAT account). Sending an amended invoice is just sending a draft. No new send path.

### 1.2 State machine

`DocumentService::getAllowedTransitions()` for `sales_invoice`:

```php
'sent' => ['partially_paid', 'paid', 'cancelled', 'draft'],
```

`sent → draft` is allowed only through the new `amend()` below, which adds the eligibility checks. `partially_paid`, `paid` and `cancelled` get no path back.

### 1.3 `DocumentService::amend()`

```php
public function amend(Document $invoice, ?User $by): void
```

Inside one `DB::transaction()`:

1. Lock and reload the row (as `transition()` does) and throw `InvalidDocumentStateException::cannotAmend($invoice)` unless **all** hold:
   - `document_type === 'sales_invoice'` and `status === 'sent'` (so not draft, partially paid, paid or cancelled)
   - `amount_paid` is 0 (no payment recorded or client credit applied)
   - `credits_applied` is 0 (no credit note applied — the §1.5 block)
2. `transition($invoice, 'draft', $by, 'Invoice reopened for amendment.')`
3. Set `amended_at = today` via `saveQuietly()` (see §1.4).
4. `recordActivity($invoice, $by, 'amended', 'Invoice amended.', ['previous_total' => …])` so the audit trail shows what the total was before the edit.

`Document::canBeAmended(): bool` holds the same checks so the UI can show or hide the button without duplicating them. `amend()` re-checks regardless (never trust the UI).

### 1.4 Amended marker

- New migration: nullable `amended_at` (date) on `documents`. Not part of `IMMUTABLE_ONCE_ISSUED`, so it can be written on an issued document. Documents already sent before this ships keep `null`.
- Set on each amend (a second amend overwrites the date). Never cleared: the marker stays once the invoice has been amended.
- Shown as "Amended {d M Y}":
  - PDF (`resources/views/pdf/sales-invoice.blade.php`): near the invoice number/date block.
  - Sales invoice detail header: a badge next to the status badge.
  - Email: subject gets an "Amended: " prefix when `amended_at` is set. Body is unchanged. *(Decision to confirm: prefix only vs. a new template tag.)*
- The marker shows only once the invoice is re-sent. While it is back in `draft` the detail page shows "Amended draft" so it's obvious the client is looking at an older version.

### 1.5 Credit-note block

`credits_applied > 0` blocks amending (`canBeAmended()` returns false and `amend()` throws). The UI shows the Amend button disabled with the reason: "A credit note has been applied. Issue a further credit note instead." A draft credit note pre-filled from the invoice (`createCreditNoteFromInvoice()`) that has not been applied does not block, but is left as-is and may no longer match the amended lines.

### 1.6 UI

`resources/views/livewire/pages/sales-invoices/index.blade.php`, detail header next to the existing status actions (around line 1456, `in_array($detail->status, ['sent', 'partially_paid', 'paid'])`):

- An `Amend` button, shown only when `$detail->canBeAmended()`, gated by `@can('update', $detail)`.
- Clicking opens a confirm modal: "Reopen invoice {number} for editing? It will be removed from the ledger until you send it again. The client will receive the amended invoice by email when you send."
- `confirmAmend()` (public Livewire action): `$this->authorize('update', $document)`, re-fetch the invoice, call `DocumentService::amend()`, flash "Invoice reopened. Edit it, then send it again."
- No other change to the edit or send UI: once `draft`, the existing draft line add/edit/remove and the existing Send action apply. Sending emails the client automatically, as it does for any draft.

### 1.7 Behaviours to preserve (verify in implementation)

- **Invoice number and issue date stay the same.** Confirm that the number is already assigned before first send (the `document_number` column is nullable) and that `markAsSent()`/`sendInvoice()` do not regenerate it for a draft that has one.
- On re-send, `sendInvoice()` applies any client credit now held for the client (existing behaviour for drafts). That is fine, but note it can mean the amended invoice goes out part or fully paid, and the PDF/email already show the credit.
- Totals and `balance_due` recompute through `recalculateTotals()` as line edits happen, so the balance on re-send matches the amended lines.
- While amended invoices are in `draft`, the reminder job (`SendReminders`) must not email them. Confirm it filters on `sent`/`partially_paid` status as well as `balance_due > 0`, and add the status filter if it does not.

### 1.8 Tests (Pest feature, existing data patterns, factories)

- `amend()` moves a `sent`, unpaid invoice to `draft`, sets `amended_at`, writes a `status_changed` and an `amended` activity row.
- `amend()` throws for `draft`, `partially_paid`, `paid`, `cancelled`, an invoice with `amount_paid > 0`, and an invoice with `credits_applied > 0`.
- After amend: line add, edit and remove succeed (no `PostedDocumentImmutableException`); the invoice is absent from `postings`; after `sendInvoice()` it is back in `postings` with the new totals and the same `document_number`.
- Sent PDF and email subject carry the Amended marker; a never-amended invoice does not.
- Livewire: Amend button hidden/disabled in the ineligible cases; `confirmAmend()` authorizes and re-checks eligibility server-side.
- `documents:verify-audit-trail` flags nothing after an amend + resend cycle.

## 2. Multi-line description on invoice lines

### 2.1 Inputs

Replace the single-line `<input type="text">` with a `<textarea>` for the line description in:

- `resources/views/livewire/pages/sales-invoices/index.blade.php`: the edit-line input (`editingLine.description`, ~line 1616) and the add-line input (`newLine.description`, ~line 1687).
- `resources/views/livewire/pages/recurring-invoices/index.blade.php`: the template line input (`formLines.{i}.description`, ~line 841).

Behaviour:

- `rows="3"`, `resize-y`, same border/focus classes as the current input, with the text wrapping.
- Auto-grows with content via a small Alpine `x-data` handler (`$el.style.height = 'auto'; $el.style.height = $el.scrollHeight + 'px'` on input). No library.
- In the lines table the description column is widened (currently `w-[38%]`) so the textarea is not squeezed: roughly half the row, with the other columns shrinking.
- Enter inserts a newline (default textarea behaviour). Make sure it does not submit the row: no `wire:keydown.enter` on these fields.

### 2.2 Validation and storage

No schema change. `description` is already stored as text. Keep `nullable|string|max:1000` in the existing rules (`editingLine.description`, `newLine.description` and the recurring form rules). Newlines count toward the 1000 limit. Normalise `\r\n` to `\n` on save so stored values are consistent.

Recurring invoice generation copies `description` verbatim to the generated invoice's lines, so line breaks carry through with no change there.

### 2.3 Rendering line breaks

Wherever a sales invoice line description is displayed, show line breaks:

- Sales invoice detail lines table (`index.blade.php`, ~line 1653): `<td class="… whitespace-pre-line">`.
- PDF (`resources/views/pdf/sales-invoice.blade.php`, line 163): `white-space: pre-line` on the description cell (dompdf supports `pre-line` / `pre-wrap`; fall back to `nl2br(e($line->description))` if the renderer in use ignores it — check against a generated PDF).
- Recurring template line preview, if any.
- Emails: the invoice email body is rendered from `BillingEmailTemplate` text and the PDF is attached, so no line-item description appears in the email body today. If any template tag outputs line descriptions, it needs the same treatment. Confirm during implementation.
- Output stays escaped (`e()`); only whitespace handling changes, never raw HTML.

### 2.4 Tests

- Adding and editing a line with a multi-line description on a draft invoice saves with newlines intact.
- A recurring template with a multi-line description generates an invoice whose lines keep the line breaks.
- Rendering a multi-line description in the detail view and the PDF HTML includes the line breaks (assert `whitespace-pre-line` or `<br>` as implemented) and still escapes HTML.
- A description over 1000 characters is rejected.

## 3. Out of scope

- Partially paid and paid invoices; removing or editing payments to enable an amend.
- Purchase invoices, credit notes, quotes (descriptions there are untouched unless they share a lines component, in which case the shared component gets the textarea too, noted when found).
- A full amendment history or side-by-side version diff. The audit trail records the previous total and the date only.
- Rich text or markdown in descriptions.

## 4. Order of work

1. §2 (textarea and line-break rendering): independent, no ledger impact, ships alone.
2. §1.2–1.3: state-machine entry and `amend()` with tests.
3. §1.4: migration, marker on PDF, detail page and email subject.
4. §1.6: Amend button and modal.

Run `vendor/bin/pint --dirty`, `npm run build`, the full suite, and `php artisan documents:verify-audit-trail` before calling it done.
