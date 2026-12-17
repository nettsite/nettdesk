# Amend sent invoices and roomier line descriptions

**Status:** implemented (2026-12-17)

## Problem
Sometimes an invoice needs changing after it is sent but before it is paid, e.g. adding a missed line. Today lines can only be added, edited or removed while the invoice is Draft, so there is no straightforward way to do this.

Separately, the description input on invoice lines is a single-line field squeezed into about 38% of the row. There is very little room to type a description. The same cramped field is used on recurring invoice templates.

## Proposed outcome
- A sent invoice with no payments against it can be amended by an explicit "Amend" action that reverts it to draft. Lines can then be added, edited or removed as for any draft, and the invoice is sent again.
- The invoice keeps its number. On re-send, the postings made when it was first sent are replaced by postings for the amended invoice.
- An amended invoice carries an "Amended" marker, showing the word and the amendment date, so the client can see it replaces an earlier version.
- Re-sending an amended invoice emails the client automatically.
- Amending is blocked when a credit note has already been applied to the invoice.
- Line description is a multi-line, wrapping textarea wherever lines are added or edited: sales invoice line add/edit and recurring invoice template lines. Line breaks are shown wherever the description is displayed (on-screen detail, PDF/printed invoice, emails).
- Success: on a sent, unpaid invoice I can add a line, edit a line and remove a line, then re-send, and totals, balance, ledger and audit trail stay correct. I can type a multi-line description without it being cramped.

## Affected users and systems
- Whoever issues and amends sales invoices (the owner/admin users).
- Sales invoices page (line add/edit, status actions), recurring invoice template form, `resources/views/pdf/sales-invoice.blade.php`, invoice emails.
- Document state machine, document_balances, postings/journals created when an invoice is sent, audit trail (`documents:verify-audit-trail`).

## Constraints
- Only for sent invoices with no payments or allocations; partially paid and paid invoices are out of scope.
- Replacing postings must not leave orphaned or duplicated entries; the ledger must stay consistent and auditable.
- Existing max description length (1000) and existing data must keep working.

## Open questions
None
