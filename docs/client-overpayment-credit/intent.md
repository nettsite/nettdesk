# Client Overpayment Credit

**Status:** implemented (2026-12-09)

## Problem
When a client pays more than an invoice's outstanding balance, the system rejects the payment ("Payment of X exceeds the balance due of Y", `DocumentService::recordPayment()`). Nothing can hold the excess, so the user has to handle it outside the system. There is no record of the full amount received, no receipt for it, and no way for the client to use the surplus against their next invoice.

## Proposed outcome
When a client overpays an invoice:
1. The full amount received is recorded in a single payment document.
2. The part that is outstanding on the invoice is allocated to that invoice.
3. The excess is held as a credit on the client.
4. A receipt for the full amount is sent. It shows the amount allocated to the invoice and the amount that is now a credit.
5. The credit is applied automatically when the next invoice for that client is sent (the point where its total is final), whether it is a repeat (recurring) invoice or a normal manual invoice.
6. If the credit is larger than that invoice's total, it is applied up to the invoice total and the remainder carries forward to the following invoice. If it is smaller, it is applied as a part payment and the invoice shows the balance still due.
7. If there is no open invoice to allocate to (for example the invoice is already fully paid), the whole payment is held as client credit.
8. A held credit can be applied by the user to a chosen existing unpaid invoice, or refunded to the client.
9. A credit note also generates a held credit for the client, regardless of where the credited invoice's payment came from: the part of the credit note that exceeds what its invoice still owed is held, and can be applied to other invoices or refunded like an overpayment. A credit note can be applied to an invoice that is already paid, in which case all of it is held. Imported payments and bank-reconciliation entries never count as credit.

The primary route is the "Record Payment" action on a sales invoice. Bank statements will no longer generate transactions, and the InvoiceNinja import is unaffected (it keeps rejecting overpayments).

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
Decided: the credit stays in the client's AR account (the payment document is for the full amount received, so AR is already credited and no new postings are needed). "Next invoice" means the next one sent. A paid or part-paid invoice cannot be cancelled, so there is no allocation reversal to handle.

- ~~Should the credit show on the invoice PDF, the client detail page, or both?~~ Resolved: the client detail page shows **Credit Held**, and the receipt shows the allocated and held amounts. The invoice PDF does not show it.
- ~~How does a refund post to the ledger?~~ Resolved: one outbound payment document per source payment, debiting the client's AR account; the existing outbound branch of the `postings` view handles it unchanged (`BillingService::refundClientCredit()`).
