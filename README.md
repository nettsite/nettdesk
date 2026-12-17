<p align="center">
  <img src="public/logo.svg" alt="NettDesk" width="196" height="56">
</p>

<p align="center">
  <a href="https://github.com/nettsite/nettdesk/actions/workflows/tests.yml"><img src="https://github.com/nettsite/nettdesk/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
</p>

<br>

NettDesk is a business management app for small businesses, built around a double-entry general ledger. It handles client billing (clients, sales invoices, quotes, credit notes, recurring invoices, payment terms, payment recording with overpayment credit, amending sent invoices, reminder emails) and supplier expenses (suppliers, purchase invoices, posting rules) side by side on the same chart of accounts, with bank statement import/reconciliation and full financial reporting (income statement, trial balance, balance sheet) on top. On the expense side, an LLM pipeline reads supplier invoices — PDFs, DOCX, XLSX, CSV — extracts line items, suggests GL account codes, and applies confidence-based auto-posting rules so routine invoices never need human review. It also includes transactional and campaign email via NettMail.

## Stack

| Layer | Package |
|---|---|
| Framework | Laravel 13, PHP 8.4 |
| Frontend | Livewire 4 (single-file classes, no Volt), Flux UI, Alpine.js, Tailwind CSS 4 |
| Auth | Laravel Breeze (Livewire stack) |
| LLM | laravel/ai (`Laravel\Ai` Agent classes — Anthropic today, multi-vendor ready) |
| Roles & permissions | spatie/laravel-permission |
| Audit log | spatie/laravel-activitylog |
| File storage | spatie/laravel-medialibrary |
| Settings | spatie/laravel-settings |
| Email | nettsite/nettmail-laravel (transactional + campaigns) |
| Testing | Pest + PHPUnit 12 |

## Local setup

```bash
git clone https://github.com/nettsite/nettdesk.git
cd nettdesk
composer run setup      # install, .env, key:generate, migrate, npm install + build
```

Copy `.env` and fill in:

```env
DB_CONNECTION=mysql     # MariaDB preferred
DB_DATABASE=merlin
DB_USERNAME=...
DB_PASSWORD=...

ANTHROPIC_API_KEY=...          # Claude API key for invoice extraction
ANTHROPIC_MODEL=claude-sonnet-4-6
ANTHROPIC_MODEL_FAST=claude-haiku-4-5-20251001
ANTHROPIC_MODEL_BACKUP=claude-opus-4-8
ANTHROPIC_ALERT_RECIPIENTS=...  # email(s) alerted when a model is retired/unreachable
ANTHROPIC_MODEL_DOWN_TTL=3600   # seconds to circuit-break a down model
AI_PROVIDER=anthropic           # default laravel/ai provider (config/ai.php); Anthropic-only for now

EXCHANGERATE_API_KEY=...  # exchangerate-api.com — for foreign currency invoices
```

Seed reference data after migrating:

```bash
php artisan db:seed
```

## Development

```bash
composer run dev        # starts server + queue + pail + vite concurrently
composer run test       # clears config cache, then runs full test suite
vendor/bin/pint --dirty # format changed PHP files
```

Run a single test:

```bash
php artisan test --compact --filter=TestName
```

## Architecture

Business logic lives under `app/Modules/`, grouped by domain:

```
app/Ai/Agents/   laravel/ai Agent classes — invoice/bank-statement/payment-notification extraction, PDF vision, bank template hints

app/Modules/
├── Core/        User, Party, Person, Business, Address, ContactAssignment, Document, DocumentLine, DocumentBalance, LlmLog
├── Accounting/  Account, AccountGroup, AccountType, FinancialYearService — the ledger itself is the `postings` SQL view, not a table
├── Purchasing/  PostingRule + invoice/payment-notification pipeline services
└── Billing/     PaymentTerm, RecurringInvoice + BillingService, RecurringInvoiceService, DueDateCalculator, WorkingDayCalculator
```

All models use UUID primary keys. Polymorphic relationships are registered in `AppServiceProvider` via `Relation::enforceMorphMap()` — always add new morph-mapped models there before writing data.

### Invoice pipeline

1. A PDF, DOCX, XLSX, or CSV is dropped into the watched folder or uploaded manually
2. Magika detects the actual file type; unsupported formats are rejected
3. Claude (via a `laravel/ai` Agent, see `app/Ai/Agents/`) extracts supplier, dates, line items, and amounts — all amounts are stored ex-VAT. Extraction tries `ANTHROPIC_MODEL_FAST` (Haiku) first; falls back to `ANTHROPIC_MODEL` (Sonnet) on bad output, then `ANTHROPIC_MODEL_BACKUP` (Opus) if a model returns a 404 (retired)
4. Each line gets a suggested GL account code with a confidence score drawn from posting history and the current chart of accounts
5. Posting rules evaluate the document; invoices above the confidence threshold are auto-posted
6. Every extraction is logged — tokens used, confidence score, warnings, supplier match method

### Confidence thresholds

| Score | Treatment |
|---|---|
| ≥ 85 % | Auto-posted |
| 60 – 84 % | Queued for review |
| < 60 % | Queued, flagged as low confidence |

Thresholds are configurable per business via `PurchasingSettings`.

## Navigation

| Group | Pages |
|---|---|
| Expenses | Suppliers, Purchase Invoices, Payment Notifications, Posting Rules |
| Billing | Clients, Contacts, Sales Invoices, Payments, Quotes, Credit Notes, Recurring Invoices, Payment Terms |
| Accounting | Journals, Bank Statements, Bank Templates, Accounts, Account Groups |
| Reports | Income Statement, Trial Balance, Balance Sheet, Income by Client/Account, Expenses by Account, Expenses by Supplier, LLM Performance |
| Settings | General, Purchasing, Billing, Roles, Users, LLM Logs |
| Emails | NettMail templates, contacts, lists, segments, campaigns |

## Design

Visual decisions are documented in [`DESIGN.md`](DESIGN.md). The short version: warm amber accent (`#C8772E`), Inter font, flat surfaces, no gradients, confidence pills on every AI suggestion, tabular figures everywhere money appears.

## Key conventions

- **No `$user->hasRole()`** anywhere — always `$user->can('permission-name')`
- **`QUEUE_CONNECTION=sync`** in local `.env` — no worker needed in dev
- **Migrations have no `down()` methods**
- Auth routes are owned by Breeze — do not register conflicting routes
- `PurchaseInvoice` UI is always fully custom Livewire — never routed through shared CRUD helpers
- Party model uses class table inheritance — `Party` is the parent; `Person` and `Business` share its primary key
