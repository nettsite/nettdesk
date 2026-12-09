# Client Overpayment Credit

**Status:** draft

## Problem
When a client pays more than an invoice's outstanding balance, the system rejects the payment ("Payment of X exceeds the balance due of Y", `DocumentService::recordPayment()`). Nothing can hold the excess, so the user has to handle it outside the system. There is no record of the full amount received, no receipt for it, and no way for the client to use the surplus against their next invoice.

## Proposed outcome
When a client overpays an invoice:
1. The full amount received is recorded in a single payment document.
2. The part that is outstanding on the invoice is allocated to that invoice.
3. The excess is held as a credit on the client.
4. A receipt for the full amount is sent. It shows the amount allocated to the invoice and the amount that is now a credit.
5. The credit is applied automatically, at creation, to the next invoice generated for that client, whether it is a repeat (recurring) invoice or a normal manual invoice.
6. If the credit is larger than that invoice's total, it is applied up to the invoice total and the remainder carries forward to the following invoice.
7. If there is no open invoice to allocate to (for example the invoice is already fully paid), the whole payment is held as client credit.

Success criteria:
- An overpayment is accepted and is no longer rejected.
- The invoice's balance and status reflect only the allocated portion.
- The receipt shows the full amount, the allocated amount and the credit amount.
- The next generated invoice, recurring or manual, has the credit applied automatically and shows it.
- The credit balance on the client is correct and visible after each step.
- The ledger stays balanced, and `documents:verify-audit-trail` flags nothing.

## Affected users and systems
- Business owner (user): records payments and reviews receipts.
- Clients: receive a receipt that now shows an allocated amount and a credit amount, and see the credit on their next invoice.
- Systems: `BillingService::recordPayment()` and `recordPaymentForInvoices()`; the overpayment guard in `DocumentService::recordPayment()`; receipt generation (`generateReceiptPdf()` / `sendReceipt()`) and its email template; recurring invoice generation (`RecurringInvoiceService`) and manual invoice creation; `Document::recalculateBalance()` and `credits_applied`; the Payments page; the client's receivable account and ledger postings.

## Constraints
- Existing payment, receipt and invoice behaviour for exact and partial payments must not change.
- Credit must be traceable in the audit trail and the ledger, so it can be explained later.
- Control accounts (AR) can't take direct postings once they have children, so the credit has to follow the existing receivable account rules.
- Must follow the project's safety rules: no destructive operations against the real database; the user runs any migration.

## Open questions
- How should the credit be recorded in the ledger and on the client: a liability account, a customer-credit balance, or reuse of the existing credit-note mechanism (`credits_applied`, `applyCreditNote()`)?
- Should the user be able to refund the credit or apply it to a different invoice manually before the next one is generated?
- Which invoice counts as "next": the next one created, or the next one issued or sent?
- Does automatic application also run on invoices created from the Ninja import or other bulk paths?
- Should the credit show on the invoice PDF, the client detail page, or both?
