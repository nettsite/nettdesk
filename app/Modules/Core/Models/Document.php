<?php

namespace App\Modules\Core\Models;

use App\Exceptions\PostedDocumentImmutableException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Settings\CurrencySettings;
use App\Traits\HasDocumentNumber;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property Carbon|CarbonImmutable|null $due_date
 * @property Carbon|CarbonImmutable $issue_date
 * @property-read bool $is_foreign_currency
 * @property-read bool $is_overdue
 * @property-read bool $is_paid
 * @property-read int $days_overdue
 */
class Document extends Model implements HasMedia
{
    use HasDocumentNumber, HasFactory, HasUuids, InteractsWithMedia, LogsActivity, SoftDeletes;

    /**
     * Statuses that mean "in the ledger" for purchase invoices: posted plus
     * the payment states reached after posting. Any query that means
     * "posted" in the accounting sense must use these, not just 'posted'.
     */
    public const POSTED_STATUSES = ['posted', 'partially_paid', 'paid'];

    /**
     * Statuses that mean "not recognised as revenue" for sales invoices.
     * Counterpart to POSTED_STATUSES. Any report filtering sales invoices
     * must use this rather than re-typing the list — a stale literal here is
     * what once let voided invoices count as revenue on the income statement
     * while the trial balance correctly excluded them. An issued sales
     * invoice can no longer be voided at all — see credit notes — so the
     * only unrecognised status left is one that was never sent.
     */
    public const UNRECOGNISED_SALES_STATUSES = ['draft'];

    protected $fillable = [
        'document_type',
        'direction',
        'document_number',
        'reference',
        'party_id',
        'contact_id',
        'billing_address_id',
        'status',
        'issue_date',
        'due_date',
        'currency',
        'exchange_rate',
        'exchange_rate_date',
        'exchange_rate_provisional',
        'subtotal',
        'tax_total',
        'total',
        'amount_paid',
        'balance_due',
        'credits_applied',
        'foreign_subtotal',
        'foreign_tax_total',
        'foreign_total',
        'foreign_amount_paid',
        'foreign_balance_due',
        'notes',
        'terms',
        'footer',
        'payable_account_id',
        'receivable_account_id',
        'contra_account_id',
        'tax_account_id',
        'payment_term_id',
        'source',
        'llm_confidence',
        'metadata',
        'bank_template_id',
        'requires_review',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'due_date' => 'date',
            'amended_at' => 'date',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'exchange_rate_provisional' => 'boolean',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'foreign_subtotal' => 'decimal:2',
            'foreign_tax_total' => 'decimal:2',
            'foreign_total' => 'decimal:2',
            'llm_confidence' => 'decimal:4',
            'metadata' => 'array',
            'requires_review' => 'boolean',
        ];
    }

    /**
     * status/amount_paid/balance_due/foreign_amount_paid/foreign_balance_due/
     * credits_applied aren't real columns on `documents` any more — see
     * DocumentBalance. A plain array here (not the `attributes` bag) so
     * they never reach the INSERT/UPDATE this model itself builds; save()
     * below flushes them into document_balances instead.
     *
     * @var array<string, mixed>
     */
    private array $pendingBalance = [];

    /**
     * Commercial columns frozen once a document is issued (see isIssued())
     * — everything a credit note exists to reverse instead of an edit.
     * Deliberately narrower than "every column": the account-id columns
     * and currency/exchange-rate fields are stamped once by design but
     * aren't guarded here, matching the plan this phase came from.
     *
     * @var array<int, string>
     */
    private const IMMUTABLE_ONCE_ISSUED = ['total', 'subtotal', 'tax_total', 'issue_date', 'party_id', 'document_number'];

    protected static function booted(): void
    {
        static::saving(function (Document $document): void {
            $document->guardAgainstIssuedMutation();
        });
    }

    /**
     * Checked against the status as persisted before this save (read from
     * the balance relation directly, bypassing pendingBalance) rather than
     * $this->is_issued — a save that both sets status to an issued value
     * and fills in these columns for the first time (e.g. issuing a draft
     * credit note and confirming its issue_date in the same call) must not
     * trip the guard; only a save touching them on a document that was
     * *already* issued before this save started should. Bypassed by
     * saveQuietly() (this is an event hook, not part of the save()
     * override below), same as DocumentLine's — the trusted system paths
     * that legitimately rewrite these columns after issuance (FX-rate
     * finalisation in recordPayment()) already use it.
     */
    private function guardAgainstIssuedMutation(): void
    {
        if (! $this->exists || ! self::statusCountsAsIssued($this->document_type, $this->balance?->status)) {
            return;
        }

        $dirtyGuarded = array_intersect(self::IMMUTABLE_ONCE_ISSUED, array_keys($this->getDirty()));

        if ($dirtyGuarded !== []) {
            throw PostedDocumentImmutableException::forDocument($this->id, implode(', ', $dirtyGuarded));
        }
    }

    /**
     * Flushes pendingBalance into document_balances after every save —
     * overridden here rather than hooked on the `saved` event because
     * saveQuietly() (used throughout DocumentService for every status
     * transition) suppresses model events entirely but still calls this
     * method, so an event-based hook would silently never fire for the
     * single most common way this app changes a document's status.
     */
    public function save(array $options = [])
    {
        $result = parent::save($options);

        if ($this->pendingBalance !== []) {
            $balance = DocumentBalance::updateOrCreate(
                ['document_id' => $this->id],
                $this->pendingBalance,
            );
            $this->pendingBalance = [];
            $this->setRelation('balance', $balance);
        }

        return $result;
    }

    private function balanceValue(string $key): mixed
    {
        return array_key_exists($key, $this->pendingBalance)
            ? $this->pendingBalance[$key]
            : $this->balance?->{$key};
    }

    /** @return array<string, mixed> */
    private function setBalanceValue(string $key, mixed $value): array
    {
        $this->pendingBalance[$key] = $value;

        return [];
    }

    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('status'),
            set: fn ($value) => $this->setBalanceValue('status', $value),
        );
    }

    protected function amountPaid(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('amount_paid'),
            set: fn ($value) => $this->setBalanceValue('amount_paid', $value),
        );
    }

    protected function balanceDue(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('balance_due'),
            set: fn ($value) => $this->setBalanceValue('balance_due', $value),
        );
    }

    protected function foreignAmountPaid(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('foreign_amount_paid'),
            set: fn ($value) => $this->setBalanceValue('foreign_amount_paid', $value),
        );
    }

    protected function foreignBalanceDue(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('foreign_balance_due'),
            set: fn ($value) => $this->setBalanceValue('foreign_balance_due', $value),
        );
    }

    protected function creditsApplied(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->balanceValue('credits_applied'),
            set: fn ($value) => $this->setBalanceValue('credits_applied', $value),
        );
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('source_document')->singleFile();
        $this->addMediaCollection('invoice_pdf')->singleFile();
        $this->addMediaCollection('payment_receipt')->singleFile();
        $this->addMediaCollection('attachments');
    }

    // Relations

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'contact_id');
    }

    /** @return BelongsTo<BankTemplate, $this> */
    public function bankTemplate(): BelongsTo
    {
        return $this->belongsTo(BankTemplate::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function contraAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'contra_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function payableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payable_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function receivableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'receivable_account_id');
    }

    /**
     * The VAT liability account in force when this document was issued —
     * stamped at that moment from BillingSettings::tax_liability_account_id
     * rather than read live, so changing the setting later can't
     * retroactively re-post a historical invoice's VAT leg.
     *
     * @return BelongsTo<Account, $this>
     */
    public function taxAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'tax_account_id');
    }

    /** @return BelongsTo<PaymentTerm, $this> */
    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class);
    }

    /** @return HasOne<DocumentBalance, $this> */
    public function balance(): HasOne
    {
        return $this->hasOne(DocumentBalance::class);
    }

    /** @return HasMany<DocumentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('line_number');
    }

    /** @return HasMany<DocumentActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(DocumentActivity::class)->latest();
    }

    /** @return BelongsToMany<Document, $this> */
    public function parentDocuments(): BelongsToMany
    {
        return $this->belongsToMany(
            Document::class,
            'document_relationships',
            'child_document_id',
            'parent_document_id',
        )->withPivot('relationship_type', 'amount')->withTimestamps();
    }

    /**
     * The part of an inbound payment or applied credit note not allocated to
     * any invoice, which is held as credit for the client. Zero for a payment recorded before
     * allocation amounts were stored (null amounts): those were always fully
     * allocated. Credit already refunded to the client is no longer held.
     */
    public function heldCreditAmount(): float
    {
        // A payment is allocated to invoices with `payment_for` links; an applied
        // credit note with `credited_by` links, which record the part that
        // actually reduced an invoice's balance. Only manually recorded
        // payments can hold credit: imported payments and bank-reconciliation
        // entries can have no invoice links at all without being credit.
        $linkType = match (true) {
            $this->document_type === 'payment' && $this->direction === 'inbound' && $this->source === 'manual' => 'payment_for',
            $this->document_type === 'credit_note' && $this->status === 'applied' => 'credited_by',
            default => null,
        };

        if ($linkType === null) {
            return 0.0;
        }

        $links = $this->parentDocuments()->wherePivot('relationship_type', $linkType)->get();

        // An applied credit note always has at least one link; none means it
        // was not applied through applyCreditNote().
        if ($linkType === 'credited_by' && $links->isEmpty()) {
            return 0.0;
        }

        if ($links->contains(fn (Document $invoice): bool => $invoice->pivot->amount === null)) {
            return 0.0;
        }

        $allocated = $links->sum(fn (Document $invoice): float => (float) $invoice->pivot->amount);

        // Refunds hang off this payment as children, one `refund_for` link each.
        $refunded = (float) DocumentRelationship::query()
            ->where('parent_document_id', $this->id)
            ->where('relationship_type', 'refund_for')
            ->sum('amount');

        return max(0.0, round((float) $this->total - $allocated - $refunded, 2));
    }

    /** @return BelongsToMany<Document, $this> */
    public function childDocuments(): BelongsToMany
    {
        return $this->belongsToMany(
            Document::class,
            'document_relationships',
            'parent_document_id',
            'child_document_id',
        )->withPivot('relationship_type')->withTimestamps();
    }

    // Scopes

    public function scopePurchaseInvoices(Builder $query): Builder
    {
        return $query->where('document_type', 'purchase_invoice');
    }

    /**
     * A sent sales invoice that carries no value: nothing posted, nothing paid or
     * credited. Only these may be cancelled; anything with money on it is reversed
     * with a credit note.
     */
    public function canBeCancelled(): bool
    {
        return $this->document_type === 'sales_invoice'
            && $this->status === 'sent'
            && abs((float) $this->total) < 0.005
            && abs((float) $this->amount_paid) < 0.005
            && abs((float) $this->balance_due) < 0.005
            && ! $this->childDocuments()->exists();
    }

    /**
     * A sent invoice nothing has been paid or credited against can be reopened as
     * a draft to change its lines. Once money or a credit note touches it, a
     * credit note is the only correction.
     */
    public function canBeAmended(): bool
    {
        return $this->document_type === 'sales_invoice'
            && $this->status === 'sent'
            && abs((float) $this->amount_paid) < 0.005
            && abs((float) $this->credits_applied) < 0.005;
    }

    public function scopeSalesInvoices(Builder $query): Builder
    {
        return $query->where('document_type', 'sales_invoice');
    }

    public function scopeQuotes(Builder $query): Builder
    {
        return $query->where('document_type', 'quote');
    }

    public function scopeCreditNotes(Builder $query): Builder
    {
        return $query->where('document_type', 'credit_note');
    }

    public function scopeJournals(Builder $query): Builder
    {
        return $query->where('document_type', 'journal');
    }

    public function scopeBankStatements(Builder $query): Builder
    {
        return $query->where('document_type', 'bank_statement');
    }

    public function scopeCreditCardStatements(Builder $query): Builder
    {
        return $query->where('document_type', 'credit_card_statement');
    }

    public function scopeInbound(Builder $query): Builder
    {
        return $query->where('direction', 'inbound');
    }

    /**
     * status/balance_due live on document_balances now — every scope that
     * filters on either needs this joined first. Idempotent: safe to call
     * from scopes that might be chained together in the same query.
     */
    public function scopeJoinBalance(Builder $query): Builder
    {
        $alreadyJoined = collect($query->getQuery()->joins)
            ->contains(fn ($join) => $join->table === 'document_balances');

        if ($alreadyJoined) {
            return $query;
        }

        $query->join('document_balances', 'document_balances.document_id', '=', 'documents.id');

        // Both tables have created_at/updated_at — an unqualified select *
        // would let document_balances' columns silently clobber documents'
        // own timestamps when hydrating the model. Only when nothing more
        // specific has been selected yet, so a report building its own
        // selectRaw() isn't overridden.
        if ($query->getQuery()->columns === null) {
            $query->select('documents.*');
        }

        return $query;
    }

    /** @param string|array<int, string> $status */
    public function scopeWithStatus(Builder $query, string|array $status): Builder
    {
        $query->joinBalance();

        return is_array($status)
            ? $query->whereIn('document_balances.status', $status)
            : $query->where('document_balances.status', $status);
    }

    public function scopePostedOnwards(Builder $query): Builder
    {
        return $query->joinBalance()->whereIn('document_balances.status', self::POSTED_STATUSES);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        // Overdue = past due with money still owing. Posted purchase
        // invoices are awaiting payment, so they count; settled, rejected,
        // and unsent drafts do not.
        return $query->joinBalance()
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->toDateString())
            ->where('document_balances.balance_due', '>', 0)
            ->whereNotIn('document_balances.status', ['draft', 'rejected']);
    }

    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->joinBalance()
            ->where('document_balances.balance_due', '>', 0)
            ->whereNotIn('document_balances.status', ['rejected']);
    }

    public function scopeForParty(Builder $query, Party $party): Builder
    {
        return $query->where('party_id', $party->id);
    }

    // Accessors

    protected function isOverdue(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->due_date !== null
                && $this->due_date->isPast()
                && (float) $this->balance_due > 0
                && ! in_array($this->status, ['draft', 'rejected']),
        );
    }

    protected function isPaid(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => (float) $this->balance_due <= 0,
        );
    }

    /**
     * True once a sales invoice's balance was zeroed entirely by credit
     * notes rather than cash — status alone reads "paid" either way, so the
     * UI needs this to show "Credited" instead of implying money changed
     * hands. Presentation only; the status column and every report keep
     * reading 'paid'.
     */
    protected function isFullyCredited(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->status === 'paid'
                && (float) $this->credits_applied > 0
                && (float) $this->credits_applied >= (float) $this->total,
        );
    }

    /**
     * True once a document carries real accounting weight — its lines are
     * what the postings view reads, so they can no longer change without
     * silently rewriting a report that already showed them. Per document
     * type because "issued" means something different for each: a sales
     * invoice the moment it's sent, a purchase invoice once posted (draft
     * through disputed are all still pre-posting review states), a credit
     * note the moment it's issued — not only once applied, matching "a
     * document is immutable once issued" rather than waiting for its GL
     * effect. Quotes, POs, and statements never carry accounting weight, so
     * they're never locked here.
     */
    protected function isIssued(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => self::statusCountsAsIssued($this->document_type, $this->status),
        );
    }

    private static function statusCountsAsIssued(string $documentType, ?string $status): bool
    {
        return match ($documentType) {
            'sales_invoice' => ! in_array($status, self::UNRECOGNISED_SALES_STATUSES, true),
            'purchase_invoice' => in_array($status, self::POSTED_STATUSES, true),
            'credit_note' => in_array($status, ['issued', 'applied'], true),
            'journal' => $status === 'posted',
            default => false,
        };
    }

    protected function daysOverdue(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                if ($this->due_date === null || ! $this->due_date->isPast()) {
                    return 0;
                }

                if ((float) $this->balance_due <= 0 || in_array($this->status, ['draft', 'rejected'])) {
                    return 0;
                }

                return (int) $this->due_date->diffInDays(now());
            },
        );
    }

    protected function isForeignCurrency(): Attribute
    {
        // shouldCache: computed once per model instance — Blade row loops
        // access this several times per row and each call resolves settings.
        return Attribute::make(
            get: fn (): bool => strtoupper((string) $this->currency)
                !== strtoupper(app(CurrencySettings::class)->base_currency),
        )->shouldCache();
    }

    // Methods

    /**
     * The single formula for what is still owed. Every writer of balance_due
     * must go through here — three independent writers computing it three
     * different ways is what let an applied credit be silently reversed by
     * the next payment or line edit.
     */
    public function recalculateBalance(): void
    {
        $this->balance_due = max(0, (float) $this->total
            - (float) $this->amount_paid
            - (float) $this->credits_applied);
    }

    /**
     * A journal's lines are signed (positive = debit, negative = credit) and
     * always net to zero when balanced — summing them the way every other
     * document type does would make `total` always show 0, useless for a
     * list view. Instead `total` is the sum of the debit legs only (equal to
     * the credit legs, once balanced), and there is no tax or balance_due
     * concept for a journal at all.
     */
    private function recalculateJournalTotals(): void
    {
        $this->subtotal = (float) $this->lines()->where('line_total', '>', 0)->sum('line_total');
        $this->tax_total = 0;
        $this->total = $this->subtotal;
        $this->saveQuietly();
    }

    public function recalculateTotals(): void
    {
        if ($this->document_type === 'journal') {
            $this->recalculateJournalTotals();

            return;
        }

        $subtotal = (float) $this->lines()->sum('line_total');
        $taxTotal = (float) $this->lines()->sum('tax_amount');
        $total = $subtotal + $taxTotal;

        $this->subtotal = $subtotal;
        $this->tax_total = $taxTotal;
        $this->total = $total;
        $this->recalculateBalance();

        if ($this->is_foreign_currency) {
            $this->foreign_subtotal = (float) $this->lines()->sum('foreign_line_total');
            $this->foreign_tax_total = (float) $this->lines()->sum('foreign_tax_amount');
            $this->foreign_total = (float) $this->foreign_subtotal + (float) $this->foreign_tax_total;
            $this->foreign_balance_due = (float) $this->foreign_total - (float) $this->foreign_amount_paid;
        } else {
            $this->foreign_subtotal = null;
            $this->foreign_tax_total = null;
            $this->foreign_total = null;
            $this->foreign_balance_due = null;
        }

        $this->saveQuietly();
    }
}
