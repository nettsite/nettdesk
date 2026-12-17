<?php

use App\Exceptions\InvalidDocumentStateException;
use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Models\BillingEmailTemplate;
use App\Modules\Core\Models\PaymentTerm;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Core\Models\Party;
use App\Modules\Core\Settings\CurrencySettings;
use App\Modules\Core\Models\Document;
use App\Modules\Core\Models\DocumentLine;
use App\Modules\Core\Services\DocumentService;
use App\Modules\Purchasing\Services\ExchangeRateService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NettSite\NettMail\Models\Template;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('components.layout.app')] class extends Component
{
    use WithPagination;

    // List filters
    public string $search = '';

    // One of the tab values, or 'unpaid' / 'zero_total' (zero-value invoices: the clean-up view).
    public string $statusFilter = '';

    // Bulk selection
    /** @var array<int, string> */
    public array $selectedIds = [];

    public bool $selectAllFiltered = false;

    public bool $showCancelModal = false;

    // Shown in the cancel confirmation only; eligibility is re-checked on confirm.
    #[Locked]
    public int $cancelEligible = 0;

    #[Locked]
    public int $cancelSkipped = 0;

    // Send Email modal
    public bool $showSendEmailModal = false;

    // '' (none chosen), 'initial', 'custom', or a BillingEmailTemplate id.
    public string $selectedEmailType = '';

    public string $emailSubjectOverride = '';

    public string $emailBodyOverride = '';

    public string $sendEmailError = '';

    // Shown once a type is picked; eligibility is re-checked on confirm.
    #[Locked]
    public int $sendEligible = 0;

    #[Locked]
    public int $sendSkipped = 0;

    public string $sortBy = 'issue_date';

    public string $sortDir = 'desc';

    // Create modal
    public bool $showCreateModal = false;

    /** @var array<string, mixed> */
    public array $createForm = [
        'party_id' => '',
        'issue_date' => '',
        'payment_term_id' => '',
        'reference' => '',
        'notes' => '',
    ];

    // Detail flyout
    public bool $showDetail = false;

    #[Locked]
    public ?string $detailId = null;

    // Header editing
    public bool $editingHeader = false;

    /** @var array<string, mixed> */
    public array $headerForm = [];

    // Existing line editing
    /** @var array<string, mixed> */
    public array $editingLine = [];

    public ?string $editingLineId = null;

    // Add new line
    public bool $showAddLine = false;

    /** @var array<string, mixed> */
    public array $newLine = [];

    // Action confirms
    public bool $showSendModal = false;

    /** @var array<int, array{name: string, email: string, selected: bool}> */
    public array $sendRecipients = [];

    public string $sendError = '';

    public bool $showDeleteConfirm = false;

    public bool $showRefundModal = false;

    /** @var array<string, mixed> */
    public array $refundForm = [
        'amount' => '',
        'date' => '',
        'reference' => '',
    ];

    public bool $showPaymentModal = false;

    /** @var array<string, mixed> */
    public array $paymentForm = [
        'amount' => '',
        'date' => '',
        'reference' => '',
        'contra_account_id' => '',
    ];

    public function mount(): void
    {
        $this->authorize('viewAny', Document::class);
        $this->createForm['issue_date'] = now()->toDateString();
        $this->sortBy = session('si.sortBy', 'issue_date');
        $this->sortDir = session('si.sortDir', 'desc');
        // A link (e.g. the dashboard's "View all") can open a specific tab with ?status=;
        // only known tab names are honoured and the choice is remembered like a click.
        $requested = request()->query('status');

        $this->statusFilter = is_string($requested) && in_array($requested, ['unpaid', 'draft', 'sent', 'partially_paid', 'paid', 'cancelled', 'zero_total'], true)
            ? $requested
            : session('si.statusFilter', '');

        session(['si.statusFilter' => $this->statusFilter]);
        $this->search = session('si.search', '');
    }

    public function sort(string $column): void
    {
        if ($this->sortBy === $column) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDir = 'asc';
        }

        session(['si.sortBy' => $this->sortBy, 'si.sortDir' => $this->sortDir]);
        $this->resetPage();
    }

    // Changing what is listed clears the selection, so "all matching" can never
    // silently mean a different set than the one the user selected.

    public function updatedSearch(): void
    {
        session(['si.search' => $this->search]);
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedStatusFilter(): void
    {
        session(['si.statusFilter' => $this->statusFilter]);
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedSelectedIds(): void
    {
        $this->selectAllFiltered = false;
    }

    // -------------------------------------------------------------------------
    // Bulk selection and bulk cancel
    // -------------------------------------------------------------------------

    /**
     * @param  array<int, string>  $pageIds
     */
    public function toggleSelectPage(array $pageIds): void
    {
        $allSelected = count($pageIds) > 0
            && count(array_intersect($this->selectedIds, $pageIds)) === count($pageIds);

        $this->selectedIds = $allSelected
            ? array_values(array_diff($this->selectedIds, $pageIds))
            : array_values(array_unique(array_merge($this->selectedIds, $pageIds)));

        $this->selectAllFiltered = false;
    }

    public function markSelectAllFiltered(): void
    {
        $this->selectAllFiltered = true;
    }

    public function clearSelection(): void
    {
        $this->selectedIds = [];
        $this->selectAllFiltered = false;
    }

    public function openCancelModal(): void
    {
        $this->authorize('update', new Document);

        $documents = $this->targetInvoices();

        if ($documents->isEmpty()) {
            return;
        }

        $this->cancelEligible = $documents->filter->canBeCancelled()->count();
        $this->cancelSkipped = $documents->count() - $this->cancelEligible;
        $this->showCancelModal = true;
    }

    public function confirmCancel(): void
    {
        $this->authorize('update', new Document);

        $documents = $this->targetInvoices();

        foreach ($documents as $document) {
            $this->authorize('update', $document);
        }

        // Re-checked here, not trusted from the modal: only invoices that carry no
        // value are cancelled, the rest are skipped and reported.
        $eligible = $documents->filter->canBeCancelled();

        DB::transaction(function () use ($eligible): void {
            foreach ($eligible as $document) {
                app(DocumentService::class)->cancelInvoice($document, Auth::user());
            }
        });

        $skipped = $documents->count() - $eligible->count();

        session()->flash('success', "Cancelled {$eligible->count()} ".Str::plural('invoice', $eligible->count()).'.'
            .($skipped > 0 ? " Skipped {$skipped} that are not zero-value sent invoices; use a credit note for those." : ''));

        $this->showCancelModal = false;
        $this->clearSelection();
    }

    // -------------------------------------------------------------------------
    // Bulk "Send Email"
    // -------------------------------------------------------------------------

    public function openSendEmailModal(): void
    {
        $this->authorize('can-send-sales-invoices');

        $documents = $this->targetInvoices();

        if ($documents->isEmpty()) {
            return;
        }

        $this->selectedEmailType = '';
        $this->emailSubjectOverride = '';
        $this->emailBodyOverride = '';
        $this->sendEmailError = '';
        $this->sendEligible = 0;
        $this->sendSkipped = 0;
        $this->showSendEmailModal = true;
    }

    /**
     * Livewire lifecycle hook: fires when $selectedEmailType changes (the type
     * dropdown uses wire:model.live). Recomputes eligibility for the chosen type
     * and pre-fills the editable subject/body with that type's current content.
     */
    public function updatedSelectedEmailType(string $value): void
    {
        $this->sendEmailError = '';

        if ($value === '') {
            $this->sendEligible = 0;
            $this->sendSkipped = 0;
            $this->emailSubjectOverride = '';
            $this->emailBodyOverride = '';
            $this->dispatch('email-body-loaded', body: $this->emailBodyOverride);

            return;
        }

        $documents = $this->targetInvoices();
        $eligible = $this->eligibleForEmailType($documents, $value);
        $this->sendEligible = $eligible->count();
        $this->sendSkipped = $documents->count() - $eligible->count();

        if ($value === 'initial' || $value === 'custom') {
            $this->emailSubjectOverride = '';
            $this->emailBodyOverride = '';
            $this->dispatch('email-body-loaded', body: $this->emailBodyOverride);

            return;
        }

        $reminder = BillingEmailTemplate::find($value);

        if ($reminder === null) {
            return;
        }

        $nettMailTemplate = $reminder->nettmail_template_id ? Template::find($reminder->nettmail_template_id) : null;
        $this->emailSubjectOverride = $nettMailTemplate?->subject ?? $reminder->subject;
        $this->emailBodyOverride = $nettMailTemplate?->html ?? $reminder->body;
        $this->dispatch('email-body-loaded', body: $this->emailBodyOverride);
    }

    public function confirmSendEmail(): void
    {
        $this->authorize('can-send-sales-invoices');

        if ($this->selectedEmailType === '') {
            return;
        }

        $documents = $this->targetInvoices();
        $eligible = $this->eligibleForEmailType($documents, $this->selectedEmailType);
        $skipped = $documents->count() - $eligible->count();

        $reminder = in_array($this->selectedEmailType, ['initial', 'custom'], true)
            ? null
            : BillingEmailTemplate::find($this->selectedEmailType);

        $billingService = app(BillingService::class);
        $sent = 0;
        $errors = 0;

        foreach ($eligible as $document) {
            try {
                match (true) {
                    $this->selectedEmailType === 'initial' => $billingService->sendInvoice($document, Auth::user()),
                    $this->selectedEmailType === 'custom' => $billingService->sendCustomEmail(
                        $document, $this->emailSubjectOverride, $this->emailBodyOverride, Auth::user(),
                    ),
                    default => $billingService->sendReminder(
                        $document, $reminder, Auth::user(), $this->emailSubjectOverride, $this->emailBodyOverride,
                    ),
                };
                $sent++;
            } catch (\Throwable $e) {
                $errors++;
                Log::error('Failed to send invoice email.', [
                    'document_id' => $document->id,
                    'email_type' => $this->selectedEmailType,
                    'exception' => $e,
                ]);
            }
        }

        $label = match (true) {
            $this->selectedEmailType === 'initial' => 'initial email',
            $this->selectedEmailType === 'custom' => 'custom email',
            default => $reminder?->name ?? 'email',
        };

        session()->flash('success', "Sent {$sent} ".Str::plural($label, $sent).'.'
            .($skipped > 0 ? " Skipped {$skipped}." : '')
            .($errors > 0 ? " {$errors} failed to send — check the log." : ''));

        $this->showSendEmailModal = false;
        $this->selectedEmailType = '';
        $this->clearSelection();
    }

    /**
     * Draft and cancelled invoices are never eligible for any email type. The 4
     * reminder types additionally exclude fully paid invoices (balance_due <= 0),
     * matching billing:send-reminders. Initial Email and Custom Email are not
     * balance-gated. An invoice with no resolvable recipient is always excluded.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Document>  $documents
     * @return \Illuminate\Database\Eloquent\Collection<int, Document>
     */
    private function eligibleForEmailType(\Illuminate\Database\Eloquent\Collection $documents, string $emailType): \Illuminate\Database\Eloquent\Collection
    {
        $isReminder = ! in_array($emailType, ['initial', 'custom'], true);
        $billingService = app(BillingService::class);

        return $documents->filter(function (Document $document) use ($isReminder, $billingService) {
            if (in_array($document->status, ['draft', 'cancelled'], true)) {
                return false;
            }

            if ($isReminder && (float) $document->balance_due <= 0) {
                return false;
            }

            return $billingService->resolveRecipients($document) !== [];
        });
    }

    /**
     * The selected sales invoices (or every invoice matching the active filters).
     * Ids come from the browser: only well-formed ones are looked up, and only
     * sales invoices can ever be returned.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Document>
     */
    private function targetInvoices(): \Illuminate\Database\Eloquent\Collection
    {
        $query = $this->selectAllFiltered
            ? $this->filteredQuery()
            : Document::salesInvoices()->joinBalance()
                ->whereIn('documents.id', array_values(array_filter($this->selectedIds, fn ($id) => Str::isUuid($id))));

        return $query->get();
    }

    /**
     * The filtered set shown in the table, without relations, sorting or paging.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Document>
     */
    private function filteredQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Document::salesInvoices()
            ->joinBalance()
            ->when($this->search, fn ($q) => $q->where(function ($q): void {
                $q->where('document_number', 'like', "%{$this->search}%")
                    ->orWhere('reference', 'like', "%{$this->search}%")
                    ->orWhereHas('party.business', fn ($b) => $b->where('trading_name', 'like', "%{$this->search}%")
                        ->orWhere('legal_name', 'like', "%{$this->search}%")
                    );
            }))
            ->when($this->statusFilter === 'unpaid', fn ($q) => $q->whereIn('document_balances.status', ['sent', 'partially_paid']))
            ->when($this->statusFilter === 'zero_total', fn ($q) => $q->where('documents.total', 0))
            ->when($this->statusFilter && ! in_array($this->statusFilter, ['unpaid', 'zero_total'], true), fn ($q) => $q->where('document_balances.status', $this->statusFilter));
    }

    // -------------------------------------------------------------------------
    // Create
    // -------------------------------------------------------------------------

    public function openCreate(): void
    {
        $this->authorize('create', Document::class);
        $this->createForm = [
            'party_id' => '',
            'issue_date' => now()->toDateString(),
            'payment_term_id' => '',
            'reference' => '',
            'notes' => '',
        ];
        $this->showCreateModal = true;
    }

    public function createInvoice(): void
    {
        $this->authorize('create', Document::class);

        $this->validate([
            'createForm.party_id' => 'required|exists:parties,id',
            'createForm.issue_date' => 'required|date',
            'createForm.payment_term_id' => 'nullable|exists:payment_terms,id',
            'createForm.reference' => 'nullable|string|max:255',
            'createForm.notes' => 'nullable|string|max:2000',
        ]);

        $client = Party::findOrFail($this->createForm['party_id']);

        $doc = app(BillingService::class)->createDraft($client, [
            'issue_date' => $this->createForm['issue_date'],
            'payment_term_id' => $this->createForm['payment_term_id'] ?: null,
            'reference' => $this->createForm['reference'] ?: null,
            'notes' => $this->createForm['notes'] ?: null,
        ]);

        $this->showCreateModal = false;
        $this->openDetail($doc->id);
    }

    // -------------------------------------------------------------------------
    // Detail
    // -------------------------------------------------------------------------

    public function openDetail(string $id): void
    {
        $this->authorize('view', Document::findOrFail($id));
        $this->detailId = $id;
        $this->editingLineId = null;
        $this->editingLine = [];
        $this->showAddLine = false;
        $this->newLine = [];
        $this->editingHeader = false;
        $this->headerForm = [];
        $this->showDetail = true;
    }

    public function closeDetail(): void
    {
        $this->showDetail = false;
        $this->detailId = null;
        $this->editingLineId = null;
        $this->editingLine = [];
        $this->showAddLine = false;
        $this->newLine = [];
        $this->editingHeader = false;
        $this->headerForm = [];
    }

    // -------------------------------------------------------------------------
    // Header editing
    // -------------------------------------------------------------------------

    public function openEditHeader(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('update', $doc);

        $this->headerForm = [
            'party_id' => $doc->party_id ?? '',
            'reference' => $doc->reference ?? '',
            'issue_date' => $doc->issue_date?->format('Y-m-d') ?? '',
            'due_date' => $doc->due_date?->format('Y-m-d') ?? '',
            'payment_term_id' => $doc->payment_term_id ?? '',
            'notes' => $doc->notes ?? '',
        ];
        $this->editingHeader = true;
    }

    public function saveHeader(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('update', $doc);

        $this->validate([
            'headerForm.party_id' => 'required|exists:parties,id',
            'headerForm.reference' => 'nullable|string|max:255',
            'headerForm.issue_date' => 'required|date',
            'headerForm.due_date' => 'nullable|date',
            'headerForm.payment_term_id' => 'nullable|exists:payment_terms,id',
            'headerForm.notes' => 'nullable|string|max:2000',
        ]);

        $doc->update([
            'party_id' => $this->headerForm['party_id'],
            'reference' => $this->headerForm['reference'] ?: null,
            'issue_date' => $this->headerForm['issue_date'],
            'due_date' => $this->headerForm['due_date'] ?: null,
            'payment_term_id' => $this->headerForm['payment_term_id'] ?: null,
            'notes' => $this->headerForm['notes'] ?: null,
        ]);

        $this->editingHeader = false;
        $this->headerForm = [];
    }

    public function cancelEditHeader(): void
    {
        $this->editingHeader = false;
        $this->headerForm = [];
    }

    // -------------------------------------------------------------------------
    // Line editing (existing lines)
    // -------------------------------------------------------------------------

    public function editLine(string $lineId): void
    {
        $line = DocumentLine::findOrFail($lineId);
        $this->showAddLine = false;
        $this->editingLineId = $lineId;
        $this->editingLine = [
            'description' => $line->description ?? '',
            'account_id' => $line->account_id ?? '',
            'quantity' => (string) $line->quantity,
            'unit_price' => \App\Modules\Core\Models\DocumentLine::formatPrice($line->unit_price),
            'tax_rate' => (string) ($line->tax_rate ?? ''),
        ];
    }

    public function saveLine(): void
    {
        $this->validate([
            'editingLine.description' => 'nullable|string|max:1000',
            'editingLine.account_id' => 'nullable|exists:accounts,id',
            'editingLine.quantity' => 'required|numeric|min:0',
            'editingLine.unit_price' => 'required|numeric',
            'editingLine.tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $line = DocumentLine::findOrFail($this->editingLineId);
        $this->authorize('update', $line->document);

        $line->update([
            'description' => $this->editingLine['description'] ?: null,
            'account_id' => $this->editingLine['account_id'] ?: null,
            'quantity' => (float) $this->editingLine['quantity'],
            'unit_price' => (float) $this->editingLine['unit_price'],
            'tax_rate' => $this->editingLine['tax_rate'] !== '' ? (float) $this->editingLine['tax_rate'] : null,
        ]);

        $this->editingLineId = null;
        $this->editingLine = [];
    }

    public function cancelLine(): void
    {
        $this->editingLineId = null;
        $this->editingLine = [];
    }

    // -------------------------------------------------------------------------
    // Add new line
    // -------------------------------------------------------------------------

    public function openAddLine(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('update', $doc);
        $this->editingLineId = null;
        $this->editingLine = [];
        $this->showAddLine = true;
        $this->newLine = [
            'description' => '',
            'account_id' => '',
            'quantity' => '1',
            'unit_price' => '',
            'tax_rate' => app(\App\Modules\Billing\Settings\BillingSettings::class)->defaultTaxRate(),
        ];
    }

    public function saveNewLine(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('update', $doc);

        $this->validate([
            'newLine.description' => 'nullable|string|max:1000',
            'newLine.account_id' => 'nullable|exists:accounts,id',
            'newLine.quantity' => 'required|numeric|min:0',
            'newLine.unit_price' => 'required|numeric',
            'newLine.tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $nextNumber = $doc->lines()->max('line_number') + 1;

        $doc->lines()->create([
            'line_number' => $nextNumber,
            'type' => 'service',
            'description' => $this->newLine['description'] ?: null,
            'account_id' => $this->newLine['account_id'] ?: null,
            'quantity' => (float) $this->newLine['quantity'],
            'unit_price' => (float) $this->newLine['unit_price'],
            'discount_percent' => 0,
            'discount_amount' => 0,
            'tax_rate' => $this->newLine['tax_rate'] !== '' ? (float) $this->newLine['tax_rate'] : null,
        ]);

        $this->showAddLine = false;
        $this->newLine = [];
    }

    public function cancelAddLine(): void
    {
        $this->showAddLine = false;
        $this->newLine = [];
    }

    public function deleteLine(string $lineId): void
    {
        $line = DocumentLine::findOrFail($lineId);
        $this->authorize('update', $line->document);
        $line->delete();
    }

    // -------------------------------------------------------------------------
    // Status actions
    // -------------------------------------------------------------------------

    public function openSendModal(): void
    {
        $this->authorize('can-send-sales-invoices');
        $doc = Document::findOrFail($this->detailId);

        $recipients = app(BillingService::class)->resolveRecipients($doc);

        $this->sendRecipients = array_map(
            fn ($r) => ['name' => $r['name'], 'email' => $r['email'], 'selected' => true],
            $recipients,
        );
        $this->sendError = '';
        $this->showSendModal = true;
    }

    public function confirmSend(): void
    {
        $this->authorize('can-send-sales-invoices');

        // A double click queues a second call that runs after the first closed the
        // modal and cleared the list; it must not send again.
        if (! $this->showSendModal) {
            return;
        }

        $doc = Document::findOrFail($this->detailId);

        $emails = array_column(
            array_filter($this->sendRecipients, fn ($r) => $r['selected']),
            'email',
        );

        // An empty list would make sendInvoice() fall back to every flagged contact.
        if ($emails === []) {
            $this->sendError = 'Select at least one recipient.';

            return;
        }

        try {
            app(BillingService::class)->sendInvoice($doc, Auth::user(), $emails);
        } catch (\RuntimeException $e) {
            $this->sendError = $e->getMessage();

            return;
        }

        $this->showSendModal = false;
        $this->sendRecipients = [];
    }

    public function downloadPdf(): mixed
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('view', $doc);

        app(BillingService::class)->generatePdf($doc);
        $doc->refresh();

        $media = $doc->getFirstMedia('invoice_pdf');

        if ($media === null) {
            session()->flash('error', 'Could not generate PDF.');

            return null;
        }

        return response()->download($media->getPath(), 'invoice-'.$doc->document_number.'.pdf');
    }

    public function createCreditNoteForInvoice(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('view', $doc);
        $this->authorize('create', Document::class);

        $creditNote = app(DocumentService::class)->createCreditNoteFromInvoice($doc, Auth::user());

        $this->redirect(route('credit-notes.index', ['open' => $creditNote->id]));
    }

    // -------------------------------------------------------------------------
    // Record Payment
    // -------------------------------------------------------------------------

    public function openPaymentModal(): void
    {
        $this->authorize('can-record-payments');

        $doc = Document::findOrFail($this->detailId);

        $this->paymentForm = [
            'amount' => number_format((float) $doc->balance_due, 2, '.', ''),
            'date' => now()->toDateString(),
            'reference' => '',
            'contra_account_id' => app(\App\Modules\Billing\Settings\BillingSettings::class)->default_contra_account_id ?? '',
        ];
        $this->showPaymentModal = true;
    }

    public function submitPayment(): void
    {
        $this->authorize('can-record-payments');

        $this->validate([
            'paymentForm.amount' => 'required|numeric|min:0.01',
            'paymentForm.date' => 'required|date',
            'paymentForm.reference' => 'nullable|string|max:255',
            'paymentForm.contra_account_id' => 'nullable|uuid|exists:accounts,id',
        ]);

        $doc = Document::findOrFail($this->detailId);

        try {
            app(BillingService::class)->recordPayment($doc, [
                'amount' => (float) $this->paymentForm['amount'],
                'date' => $this->paymentForm['date'],
                'reference' => $this->paymentForm['reference'] ?: null,
                'contra_account_id' => $this->paymentForm['contra_account_id'] ?: null,
            ], Auth::user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->addError('paymentForm.amount', $e->getMessage());

            return;
        }

        $this->showPaymentModal = false;
        $this->openDetail($doc->id);
    }

    public function openRefundModal(): void
    {
        $this->authorize('can-record-payments');

        $doc = Document::findOrFail($this->detailId);

        $this->refundForm = [
            'amount' => number_format(app(BillingService::class)->clientCreditBalance($doc->party_id, $doc->currency), 2, '.', ''),
            'date' => now()->toDateString(),
            'reference' => '',
        ];
        $this->resetErrorBag();
        $this->showRefundModal = true;
    }

    public function submitRefund(): void
    {
        $this->authorize('can-record-payments');

        $this->validate([
            'refundForm.amount' => 'required|numeric|min:0.01',
            'refundForm.date' => 'required|date',
            'refundForm.reference' => 'nullable|string|max:255',
        ]);

        $doc = Document::findOrFail($this->detailId);

        try {
            app(BillingService::class)->refundClientCredit($doc->party_id, (float) $this->refundForm['amount'], [
                'date' => $this->refundForm['date'],
                'reference' => $this->refundForm['reference'] ?: null,
                'currency' => $doc->currency,
            ], Auth::user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->addError('refundForm.amount', $e->getMessage());

            return;
        }

        $this->showRefundModal = false;
        $this->openDetail($doc->id);
    }

    public function amend(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('update', $doc);

        try {
            app(DocumentService::class)->amend($doc, Auth::user());
        } catch (InvalidDocumentStateException $e) {
            $this->addError('amend', $e->getMessage());

            return;
        }

        $this->openDetail($doc->id);
    }

    public function applyClientCredit(): void
    {
        $this->authorize('can-record-payments');

        $doc = Document::findOrFail($this->detailId);

        try {
            app(BillingService::class)->applyClientCredit($doc, Auth::user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->addError('applyCredit', $e->getMessage());

            return;
        }

        $this->openDetail($doc->id);
    }

    // -------------------------------------------------------------------------
    // Delete
    // -------------------------------------------------------------------------

    public function openDeleteConfirm(): void
    {
        $this->authorize('delete', Document::findOrFail($this->detailId));
        $this->showDeleteConfirm = true;
    }

    public function confirmDelete(): void
    {
        $doc = Document::findOrFail($this->detailId);
        $this->authorize('delete', $doc);

        // A sent invoice is never deleted, only credited — deleting it would
        // erase the period it was issued in, exactly what credit notes exist
        // to avoid. Only a never-issued draft can go.
        if ($doc->status !== 'draft') {
            throw new InvalidDocumentStateException("Invoice {$doc->document_number} has been sent and can only be reversed with a credit note.");
        }

        $doc->lines()->delete();
        $doc->delete();
        $this->showDeleteConfirm = false;
        $this->closeDetail();
        session()->flash('success', 'Invoice deleted.');
    }

    public function with(): array
    {
        // status and balance_due are both sortable/filterable columns here,
        // so document_balances is always joined rather than only when a
        // filter happens to need it.
        $sortColumn = in_array($this->sortBy, ['status', 'balance_due'], true)
            ? "document_balances.{$this->sortBy}"
            : "documents.{$this->sortBy}";

        $rows = $this->filteredQuery()
            ->with('party.business')
            ->when(
                $this->sortBy === 'client',
                fn ($q) => $q
                    ->join('businesses', 'businesses.id', '=', 'documents.party_id')
                    ->orderBy('businesses.trading_name', $this->sortDir)
                    ->select('documents.*'),
                fn ($q) => $q->orderBy($sortColumn, $this->sortDir)->orderBy('documents.created_at', 'desc')
            )
            ->paginate(25);

        $pageIds = collect($rows->items())->pluck('id')->all();
        $allPageSelected = count($pageIds) > 0
            && count(array_intersect($this->selectedIds, $pageIds)) === count($pageIds);

        $detail = null;
        $lines = collect();
        $accounts = collect();
        $paymentTerms = collect();
        $clientCredit = 0.0;

        if ($this->showDetail && $this->detailId) {
            $detail = Document::with(['party.business', 'paymentTerm'])->findOrFail($this->detailId);

            if (in_array($detail->status, ['sent', 'partially_paid', 'paid'], true) && $detail->party_id !== null) {
                $clientCredit = app(BillingService::class)->clientCreditBalance($detail->party_id, $detail->currency);
            }

            $lines = $detail->lines()->with('account')->get();
            $accounts = Account::postable()->income()->active()->orderBy('code')->get(['id', 'code', 'name']);
            $paymentTerms = PaymentTerm::orderBy('name')->get(['id', 'name']);
        }

        $currencySymbol = ExchangeRateService::currencySymbol(
            app(CurrencySettings::class)->base_currency
        );

        return [
            'rows' => $rows,
            'pageIds' => $pageIds,
            'totalFiltered' => $rows->total(),
            'allPageSelected' => $allPageSelected,
            'selectedCount' => $this->selectAllFiltered ? $rows->total() : count($this->selectedIds),
            // Zero-value invoices still sent, i.e. waiting to be cancelled.
            'zeroTotalCount' => Document::salesInvoices()->joinBalance()
                ->where('documents.total', 0)
                ->where('document_balances.status', 'sent')
                ->count(),
            'statusCounts' => Document::salesInvoices()
                ->join('document_balances', 'document_balances.document_id', '=', 'documents.id')
                ->selectRaw('document_balances.status, COUNT(*) as count')
                ->groupBy('document_balances.status')
                ->pluck('count', 'status'),
            // Client dropdown only renders inside the create modal and the
            // header edit form — skip the query on every other interaction.
            'clients' => ($this->showCreateModal || ($this->showDetail && $this->editingHeader))
                ? Party::clients()->with('business')->get()
                : collect(),
            'paymentTerms' => PaymentTerm::orderBy('name')->get(['id', 'name']),
            'detail' => $detail,
            'clientCredit' => $clientCredit,
            'lines' => $lines,
            'accounts' => $accounts,
            'flyoutPaymentTerms' => $paymentTerms,
            'currencySymbol' => $currencySymbol,
            'reminderTemplates' => $this->showSendEmailModal
                ? BillingEmailTemplate::reminder()->orderBy('offset_days')->get()
                : collect(),
        ];
    }
}; ?>

@assets
{{-- Pinned with SRI; the CSP allows only this versioned folder (SecurityHeaders). Bump all three together. --}}
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css" integrity="sha384-ecIckRi4QlKYya/FQUbBUjS4qp65jF/J87Guw5uzTbO1C1Jfa/6kYmd6dXUF6D7i" crossorigin="anonymous">
<script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js" integrity="sha384-utBUCeG4SYaCm4m7GQZYr8Hy8Fpy3V4KGjBZaf4WTKOcwhCYpt/0PfeEe3HNlwx8" crossorigin="anonymous"></script>
@endassets

<div>
{{-- Flash messages --}}
@if(session('success'))
    <div class="mx-6 mt-4 px-4 py-3 rounded-sm bg-green-50 border border-green-200 text-sm text-success">
        {{ session('success') }}
    </div>
@endif

{{-- Page header --}}
<div class="flex items-start justify-between px-6 py-5 border-b border-line">
    <div>
        <h1 class="text-[17px] font-semibold tracking-tight text-ink">Sales Invoices</h1>
        <p class="mt-0.5 text-sm text-ink-muted">Client invoices and payment status</p>
    </div>
    @can('create', \App\Modules\Core\Models\Document::class)
        <flux:button wire:click="openCreate" icon="plus" size="sm" variant="primary">
            New Invoice
        </flux:button>
    @endcan
</div>

{{-- Toolbar --}}
<div class="flex items-center gap-3 px-6 py-3 border-b border-line bg-surface-alt">
    <flux:input wire:model.live.debounce.300ms="search" placeholder="Search invoices…" icon="magnifying-glass" size="sm" class="max-w-xs" />
    <div class="flex gap-1">
        @php
            $tabCounts = $statusCounts->toArray();
            $tabCounts['unpaid'] = ($statusCounts['sent'] ?? 0) + ($statusCounts['partially_paid'] ?? 0);
            $tabCounts['zero_total'] = $zeroTotalCount;
        @endphp
        @foreach(['' => 'All', 'unpaid' => 'Unpaid', 'draft' => 'Draft', 'sent' => 'Sent', 'partially_paid' => 'Partially Paid', 'paid' => 'Paid', 'cancelled' => 'Cancelled', 'zero_total' => 'Zero total'] as $status => $label)
            <button
                wire:click="$set('statusFilter', '{{ $status }}')"
                @class([
                    'px-3 py-1.5 text-sm rounded-md font-medium transition-colors whitespace-nowrap',
                    'bg-white text-ink shadow-xs ring-1 ring-inset ring-line' => $statusFilter === $status,
                    'text-ink-soft hover:text-ink' => $statusFilter !== $status,
                ])
            >
                {{ $label }}
                @if($status !== '' && ($tabCounts[$status] ?? 0) > 0)
                    <span class="ml-1 text-xs opacity-60">{{ $tabCounts[$status] }}</span>
                @endif
            </button>
        @endforeach
    </div>
</div>

{{-- Bulk action bar --}}
@if($selectedCount > 0 || $selectAllFiltered)
    <div class="flex items-center gap-3 border-b border-line bg-blue-50 px-6 py-2 text-sm">
        <span class="font-medium text-ink">
            @if($selectAllFiltered)
                All {{ $totalFiltered }} {{ \Illuminate\Support\Str::plural('invoice', $totalFiltered) }} selected
            @else
                {{ $selectedCount }} selected
            @endif
        </span>

        @if(! $selectAllFiltered && $selectedCount < $totalFiltered)
            <button wire:click="markSelectAllFiltered" class="text-accent-600 hover:underline">
                Select all {{ $totalFiltered }} matching
            </button>
        @endif

        @can('can-send-sales-invoices')
            <flux:button wire:click="openSendEmailModal" size="sm" variant="ghost" icon="envelope">Send email</flux:button>
        @endcan

        @can('update', new \App\Modules\Core\Models\Document)
            <flux:button wire:click="openCancelModal" size="sm" variant="ghost" icon="x-circle">Cancel invoices</flux:button>
        @endcan

        <button wire:click="clearSelection" class="ml-auto text-ink-muted hover:text-ink">Clear</button>
    </div>
@endif

{{-- Table --}}
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr>
                <th class="w-10 px-4 py-3">
                    <input
                        type="checkbox"
                        wire:click="toggleSelectPage({{ json_encode($pageIds) }})"
                        @checked($selectAllFiltered || $allPageSelected)
                        class="rounded-sm border-line"
                        @if($selectAllFiltered) disabled @endif
                    />
                </th>
                <x-crud.th column="document_number" :sort-by="$sortBy" :sort-dir="$sortDir">Number</x-crud.th>
                <x-crud.th column="client" :sort-by="$sortBy" :sort-dir="$sortDir">Client</x-crud.th>
                <x-crud.th column="issue_date" :sort-by="$sortBy" :sort-dir="$sortDir">Issue Date</x-crud.th>
                <x-crud.th column="due_date" :sort-by="$sortBy" :sort-dir="$sortDir">Due Date</x-crud.th>
                <x-crud.th column="total" :sort-by="$sortBy" :sort-dir="$sortDir" :right="true">Total</x-crud.th>
                <x-crud.th column="balance_due" :sort-by="$sortBy" :sort-dir="$sortDir" :right="true">Balance</x-crud.th>
                <x-crud.th column="status" :sort-by="$sortBy" :sort-dir="$sortDir">Status</x-crud.th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $invoice)
                <tr
                    wire:click="openDetail('{{ $invoice->id }}')"
                    class="border-t border-line hover:bg-surface-alt cursor-pointer"
                >
                    {{-- The row opens the detail flyout; the checkbox must not. --}}
                    <td class="px-4 py-3" x-on:click.stop>
                        @if($selectAllFiltered)
                            <input type="checkbox" checked disabled class="rounded-sm border-line opacity-60" />
                        @else
                            <input
                                type="checkbox"
                                wire:model.live="selectedIds"
                                value="{{ $invoice->id }}"
                                class="rounded-sm border-line"
                            />
                        @endif
                    </td>
                    <td class="px-4 py-3 font-mono text-xs text-ink">
                        {{ $invoice->document_number ?? '—' }}
                        @if($invoice->reference)
                            <span class="text-ink-muted block text-xs">{{ $invoice->reference }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-3 font-medium text-ink">
                        {{ $invoice->party?->business?->display_name ?? '—' }}
                    </td>
                    <td class="px-4 py-3 text-ink-soft text-xs">
                        {{ $invoice->issue_date?->format('d M Y') ?? '—' }}
                    </td>
                    <td class="px-4 py-3 text-ink-soft text-xs">
                        @if($invoice->due_date)
                            <span @class([
                                'text-danger font-medium' => $invoice->due_date->isPast() && $invoice->status === 'sent',
                            ])>
                                {{ $invoice->due_date->format('d M Y') }}
                            </span>
                        @else
                            —
                        @endif
                    </td>
                    <td class="px-4 py-3 text-right font-medium text-ink tabular-nums">
                        {{ $currencySymbol }}{{ number_format((float) $invoice->total, 2) }}
                    </td>
                    <td @class([
                        'px-4 py-3 text-right tabular-nums',
                        'font-medium text-warning' => (float) $invoice->balance_due > 0,
                        'text-ink-soft' => (float) $invoice->balance_due <= 0,
                    ])>
                        {{ $currencySymbol }}{{ number_format((float) $invoice->balance_due, 2) }}
                    </td>
                    <td class="px-4 py-3">
                        @php
                            $badgeClass = $invoice->is_fully_credited ? 'bg-purple-50 text-purple-700' : match($invoice->status) {
                                'draft' => 'bg-surface-alt text-ink-muted',
                                'sent' => 'bg-blue-50 text-blue-700',
                                'partially_paid' => 'bg-amber-50 text-warning',
                                'paid' => 'bg-green-50 text-success',
                                default => 'bg-surface-alt text-ink-muted',
                            };
                        @endphp
                        <span class="inline-flex items-center px-2 py-0.5 rounded-sm text-xs font-medium {{ $badgeClass }}">
                            {{ $invoice->is_fully_credited ? 'Credited' : ucwords(str_replace('_', ' ', $invoice->status)) }}
                        </span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="px-4 py-12 text-center">
                        <p class="font-medium text-ink">No sales invoices yet.</p>
                        @can('create', \App\Modules\Core\Models\Document::class)
                            <p class="mt-1 text-sm text-ink-muted">Create your first invoice to get started.</p>
                        @endcan
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="px-6 py-4 border-t border-line">
    {{ $rows->links() }}
</div>

{{-- ===== Cancel invoices ===== --}}
<flux:modal name="cancel-invoices" wire:model.self="showCancelModal" class="w-[480px]">
    <div class="p-6 space-y-5">
        <div>
            <flux:heading size="lg" class="font-semibold">Cancel invoices</flux:heading>
            <p class="mt-1 text-sm text-ink-muted">
                Only sent invoices with a total of zero, and no payments or credit notes, can be cancelled. Nothing is posted or reversed.
                Anything with money on it needs a credit note.
            </p>
        </div>

        <div class="rounded-md border border-line bg-surface-alt px-4 py-3 text-sm">
            <p>
                <span class="font-medium text-ink">{{ $cancelEligible }}</span>
                {{ \Illuminate\Support\Str::plural('invoice', $cancelEligible) }} will be cancelled.
            </p>
            @if($cancelSkipped > 0)
                <p class="mt-1 text-warning">
                    {{ $cancelSkipped }} selected {{ \Illuminate\Support\Str::plural('invoice', $cancelSkipped) }} can't be cancelled and will be left as they are.
                </p>
            @endif
        </div>

        <div class="flex justify-end gap-3 pt-2">
            <flux:button variant="ghost" wire:click="$set('showCancelModal', false)">Back</flux:button>
            <flux:button
                variant="danger"
                wire:click="confirmCancel"
                wire:loading.attr="disabled"
                wire:target="confirmCancel"
                :disabled="$cancelEligible === 0"
            >
                Cancel {{ $cancelEligible }} {{ \Illuminate\Support\Str::plural('invoice', $cancelEligible) }}
            </flux:button>
        </div>
    </div>
</flux:modal>

{{-- ===== Send Email ===== --}}
<flux:modal name="send-email" wire:model.self="showSendEmailModal" class="w-[560px]">
    <div class="p-6 space-y-5">
        <div>
            <flux:heading size="lg" class="font-semibold">Send email</flux:heading>
            <p class="mt-1 text-sm text-ink-muted">Send one of the billing emails to the selected invoices now, outside the normal reminder schedule.</p>
        </div>

        @if($sendEmailError)
            <div class="px-3 py-2 rounded-sm bg-red-50 border border-red-200 text-sm text-danger">{{ $sendEmailError }}</div>
        @endif

        <flux:field>
            <flux:label>Email</flux:label>
            <x-select wire:model.live="selectedEmailType">
                <option value="">— Choose an email —</option>
                <option value="initial">Initial Email (resend original invoice email)</option>
                @foreach($reminderTemplates as $reminder)
                    <option value="{{ $reminder->id }}">{{ $reminder->name }}{{ ! $reminder->enabled ? ' (not in automatic schedule)' : '' }}</option>
                @endforeach
                <option value="custom">Custom Email (write your own)</option>
            </x-select>
        </flux:field>

        @if($selectedEmailType !== '')
            <div class="rounded-md border border-line bg-surface-alt px-4 py-3 text-sm">
                <p>
                    <span class="font-medium text-ink">{{ $sendEligible }}</span>
                    {{ \Illuminate\Support\Str::plural('invoice', $sendEligible) }} will be emailed.
                </p>
                @if($sendSkipped > 0)
                    <p class="mt-1 text-warning">
                        {{ $sendSkipped }} selected {{ \Illuminate\Support\Str::plural('invoice', $sendSkipped) }} will be skipped — draft, cancelled, fully paid (reminders only), or with no recipient contact.
                    </p>
                @endif
            </div>
        @endif

        @if($selectedEmailType === 'custom' || ($selectedEmailType !== '' && $selectedEmailType !== 'initial'))
            <div class="space-y-3"
                x-data="{
                    init() {
                        // Alpine can re-run init on the same element; a second Quill
                        // on it would stack a second toolbar.
                        if (this.$refs.editorEl.__quill) return;

                        // Store raw Quill instance on the DOM element, not in Alpine's
                        // reactive data — wrapping a Quill instance in Alpine's Proxy
                        // corrupts Quill's internal this.selection / savedRange access.
                        const quill = new Quill(this.$refs.editorEl, {
                            theme: 'snow',
                            modules: {
                                toolbar: [
                                    ['bold', 'italic', 'underline'],
                                    ['link'],
                                    [{ list: 'bullet' }, { list: 'ordered' }],
                                    ['clean'],
                                ],
                            },
                        });
                        quill.root.style.fontFamily = 'Inter, ui-sans-serif, system-ui, sans-serif';
                        quill.root.style.fontSize = '14px';
                        // Use the clipboard API, not quill.root.innerHTML — assigning
                        // innerHTML directly desyncs Quill's internal Delta model from
                        // the DOM, breaking typing and index-based inserts.
                        // Seeded from a data attribute inside wire:ignore, not interpolated
                        // here: a changing x-data expression makes Livewire's morph re-init
                        // this component after every save.
                        quill.clipboard.dangerouslyPasteHTML(this.$refs.editorEl.dataset.initialBody ?? '');
                        quill.on('text-change', () => {
                            $wire.set('emailBodyOverride', quill.root.innerHTML, false);
                        });

                        // Stash on the editor element (stable via $refs) — not in
                        // Alpine reactive data (Proxy corrupts Quill) and not on
                        // $el (contextual: resolves to the clicked button in handlers).
                        this.$refs.editorEl.__quill = quill;
                    },
                    loadBody(body) {
                        // May fire before init() (server dispatches while the modal is
                        // still being morphed in); init seeds the first body, so a
                        // no-op here is safe.
                        const quill = this.$refs.editorEl?.__quill;
                        if (!quill) return;
                        quill.clipboard.dangerouslyPasteHTML(body ?? '');
                    },
                }"
                x-on:email-body-loaded.window="loadBody($event.detail.body)"
            >
                <p class="text-xs text-ink-muted">
                    Editing here only changes the email(s) sent now — it does not change the saved template. Merge tags like <code>@{{client_name}}</code> are still replaced per invoice.
                </p>
                <flux:field>
                    <flux:label>Subject</flux:label>
                    <flux:input wire:model="emailSubjectOverride" />
                </flux:field>
                <flux:field>
                    <flux:label>Body</flux:label>
                    <div wire:ignore class="border border-line rounded-md overflow-hidden [&_.ql-toolbar]:border-0 [&_.ql-toolbar]:border-b [&_.ql-toolbar]:border-line [&_.ql-container]:border-0">
                        <div x-ref="editorEl" data-initial-body="{{ $emailBodyOverride }}" class="min-h-48 text-sm"></div>
                    </div>
                </flux:field>
            </div>
        @elseif($selectedEmailType === 'initial')
            <p class="text-xs text-ink-muted">Initial Email resends the original invoice email as configured in Settings — wording can't be edited for this type yet.</p>
        @endif

        <div class="flex justify-end gap-3 pt-2">
            <flux:button variant="ghost" wire:click="$set('showSendEmailModal', false)">Back</flux:button>
            <flux:button
                variant="primary"
                wire:click="confirmSendEmail"
                wire:loading.attr="disabled"
                wire:target="confirmSendEmail"
                :disabled="$selectedEmailType === '' || $sendEligible === 0"
            >
                Send {{ $sendEligible }} {{ \Illuminate\Support\Str::plural('email', $sendEligible) }}
            </flux:button>
        </div>
    </div>
</flux:modal>

{{-- ===== Create Modal ===== --}}
<flux:modal name="create-modal" wire:model.self="showCreateModal" class="w-[480px]">
    <form wire:submit="createInvoice" class="flex flex-col">
        <div class="p-6 border-b border-line">
            <flux:heading size="lg" class="font-semibold">New Sales Invoice</flux:heading>
        </div>
        <div class="p-6 space-y-4">
            <flux:field>
                <flux:label>Client <span class="text-danger">*</span></flux:label>
                <x-select wire:model="createForm.party_id">
                    <option value="">— Select client —</option>
                    @foreach($clients as $client)
                        <option value="{{ $client->id }}">{{ $client->business?->display_name }}</option>
                    @endforeach
                </x-select>
                <flux:error name="createForm.party_id" />
            </flux:field>

            <div class="grid grid-cols-2 gap-4">
                <flux:field>
                    <flux:label>Issue Date <span class="text-danger">*</span></flux:label>
                    <flux:input type="date" wire:model="createForm.issue_date" />
                    <flux:error name="createForm.issue_date" />
                </flux:field>

                <flux:field>
                    <flux:label>Payment Terms</flux:label>
                    <x-select wire:model="createForm.payment_term_id">
                        <option value="">— Use client default —</option>
                        @foreach($paymentTerms as $term)
                            <option value="{{ $term->id }}">{{ $term->name }}</option>
                        @endforeach
                    </x-select>
                    <flux:error name="createForm.payment_term_id" />
                </flux:field>
            </div>

            <flux:field>
                <flux:label>Reference</flux:label>
                <flux:input wire:model="createForm.reference" placeholder="Your reference number" />
                <flux:error name="createForm.reference" />
            </flux:field>

            <flux:field>
                <flux:label>Notes</flux:label>
                <flux:textarea wire:model="createForm.notes" rows="2" placeholder="Internal notes…" />
                <flux:error name="createForm.notes" />
            </flux:field>
        </div>
        <div class="flex items-center justify-end gap-3 px-6 py-4 border-t border-line bg-surface-alt">
            <flux:button type="button" variant="ghost" wire:click="$set('showCreateModal', false)">Cancel</flux:button>
            <flux:button type="submit" variant="primary">Create Invoice</flux:button>
        </div>
    </form>
</flux:modal>

{{-- ===== Detail Flyout ===== --}}
<flux:modal name="detail-flyout" flyout wire:model.self="showDetail" class="w-[760px]" @close="closeDetail">
    @if($detail)
    <div class="flex flex-col h-full">
        {{-- Header --}}
        <div class="p-6 border-b border-line">
            <div class="flex items-start justify-between">
                <div>
                    <div class="flex items-center gap-3">
                        <flux:heading size="lg" class="font-semibold">
                            {{ $detail->document_number ?? 'Draft Invoice' }}
                        </flux:heading>
                        @php
                            $badgeClass = $detail->is_fully_credited ? 'bg-purple-50 text-purple-700' : match($detail->status) {
                                'draft' => 'bg-surface-alt text-ink-muted',
                                'sent' => 'bg-blue-50 text-blue-700',
                                'partially_paid' => 'bg-amber-50 text-amber-700',
                                'paid' => 'bg-green-50 text-green-700',
                                default => 'bg-surface-alt text-ink-muted',
                            };
                        @endphp
                        <span class="inline-flex items-center px-2 py-0.5 rounded-sm text-xs font-medium {{ $badgeClass }}">
                            {{ $detail->is_fully_credited ? 'Credited' : ucfirst($detail->status) }}
                        </span>
                        @if($detail->amended_at)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-sm text-xs font-medium bg-amber-50 text-amber-700">
                                Amended {{ $detail->amended_at->format('d M Y') }}
                            </span>
                        @endif
                    </div>
                    <p class="text-sm text-ink-soft mt-1">
                        {{ $detail->party?->business?->display_name ?? 'No client' }}
                        @if($detail->issue_date)
                            · {{ $detail->issue_date->format('d M Y') }}
                        @endif
                        @if($detail->reference)
                            · Ref: {{ $detail->reference }}
                        @endif
                    </p>
                    @error('amend')
                        <p class="text-xs text-danger mt-1">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex items-center gap-2">
                    {{-- Edit header (draft only) --}}
                    @if(!$editingHeader && $detail->status === 'draft')
                        @can('update', $detail)
                            <flux:button wire:click="openEditHeader" size="xs" variant="ghost" icon="pencil">Edit</flux:button>
                        @endcan
                    @endif

                    {{-- PDF Download --}}
                    <flux:button wire:click="downloadPdf" size="xs" variant="ghost" icon="arrow-down-tray">PDF</flux:button>

                    {{-- Send --}}
                    @if($detail->status === 'draft')
                        @can('can-send-sales-invoices')
                            <flux:button wire:click="openSendModal" size="xs" variant="ghost" icon="paper-airplane">Send</flux:button>
                        @endcan
                    @endif

                    {{-- Amend: reopen a sent, unpaid invoice as a draft --}}
                    @if($detail->canBeAmended())
                        @can('update', $detail)
                            <flux:button
                                wire:click="amend"
                                wire:confirm="Reopen this invoice for editing? It leaves the ledger until you send it again, and the client is emailed the amended invoice when you do."
                                size="xs" variant="ghost" icon="pencil-square"
                            >Amend</flux:button>
                        @endcan
                    @endif

                    {{-- Resend --}}
                    @if(in_array($detail->status, ['sent', 'partially_paid', 'paid']))
                        @can('can-send-sales-invoices')
                            <flux:button wire:click="openSendModal" size="xs" variant="ghost" icon="paper-airplane">Resend</flux:button>
                        @endcan
                    @endif

                    {{-- Record Payment --}}
                    @if(in_array($detail->status, ['sent', 'partially_paid']))
                        @can('can-record-payments')
                            <flux:button wire:click="openPaymentModal" size="xs" variant="ghost" icon="banknotes">Record Payment</flux:button>
                        @endcan
                    @endif

                    {{-- Apply the client's held credit to this invoice --}}
                    @if($clientCredit > 0 && (float) $detail->balance_due > 0)
                        @can('can-record-payments')
                            <flux:button wire:click="applyClientCredit" wire:confirm="Apply the client's held credit to this invoice?" size="xs" variant="ghost" icon="receipt-percent">
                                Apply Credit ({{ $detail->currency }} {{ number_format($clientCredit, 2) }})
                            </flux:button>
                        @endcan
                    @endif

                    {{-- Refund the client's held credit --}}
                    @if($clientCredit > 0)
                        @can('can-record-payments')
                            <flux:button wire:click="openRefundModal" size="xs" variant="ghost" icon="arrow-uturn-left">Refund Credit</flux:button>
                        @endcan
                    @endif

                    {{-- Issue Credit Note --}}
                    @if(in_array($detail->status, ['sent', 'partially_paid', 'paid']))
                        @can('create', \App\Modules\Core\Models\Document::class)
                            <flux:button wire:click="createCreditNoteForInvoice" size="xs" variant="ghost">Issue Credit Note</flux:button>
                        @endcan
                    @endif

                    {{-- Delete (draft only) --}}
                    @if($detail->status === 'draft')
                        @can('delete', $detail)
                            <flux:button wire:click="openDeleteConfirm" size="xs" variant="ghost" class="text-danger">Delete</flux:button>
                        @endcan
                    @endif

                    <button wire:click="closeDetail" class="ml-2 text-ink-muted hover:text-ink">
                        <svg class="w-5 h-5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                    </button>
                </div>
            </div>

            {{-- Inline header edit form --}}
            @if($editingHeader)
                <div class="mt-4 pt-4 border-t border-line space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <flux:field>
                            <flux:label>Client <span class="text-danger">*</span></flux:label>
                            <x-select wire:model="headerForm.party_id">
                                <option value="">— None —</option>
                                @foreach($clients as $client)
                                    <option value="{{ $client->id }}">{{ $client->business?->display_name }}</option>
                                @endforeach
                            </x-select>
                        </flux:field>
                        <flux:field>
                            <flux:label>Reference</flux:label>
                            <flux:input wire:model="headerForm.reference" placeholder="Reference number" />
                        </flux:field>
                        <flux:field>
                            <flux:label>Issue Date <span class="text-danger">*</span></flux:label>
                            <flux:input type="date" wire:model="headerForm.issue_date" />
                        </flux:field>
                        <flux:field>
                            <flux:label>Due Date</flux:label>
                            <flux:input type="date" wire:model="headerForm.due_date" />
                        </flux:field>
                        <flux:field>
                            <flux:label>Payment Terms</flux:label>
                            <x-select wire:model="headerForm.payment_term_id">
                                <option value="">— None —</option>
                                @foreach($flyoutPaymentTerms as $term)
                                    <option value="{{ $term->id }}">{{ $term->name }}</option>
                                @endforeach
                            </x-select>
                        </flux:field>
                    </div>
                    <flux:field>
                        <flux:label>Notes</flux:label>
                        <flux:textarea wire:model="headerForm.notes" rows="2" />
                    </flux:field>
                    <div class="flex gap-2">
                        <flux:button wire:click="saveHeader" size="sm" variant="primary">Save</flux:button>
                        <flux:button wire:click="cancelEditHeader" size="sm" variant="ghost">Cancel</flux:button>
                    </div>
                </div>
            @endif
        </div>

        <div class="flex-1 overflow-y-auto">
            {{-- Totals --}}
            <div class="grid grid-cols-3 divide-x divide-line border-b border-line">
                <div class="px-6 py-4">
                    <p class="text-xs text-ink-muted uppercase tracking-wide">Subtotal</p>
                    <p class="text-lg font-semibold text-ink mt-1">{{ $currencySymbol }}{{ number_format((float) $detail->subtotal, 2) }}</p>
                </div>
                <div class="px-6 py-4">
                    <p class="text-xs text-ink-muted uppercase tracking-wide">Tax</p>
                    <p class="text-lg font-semibold text-ink mt-1">{{ $currencySymbol }}{{ number_format((float) $detail->tax_total, 2) }}</p>
                </div>
                <div class="px-6 py-4">
                    <p class="text-xs text-ink-muted uppercase tracking-wide">Total</p>
                    <p class="text-lg font-semibold text-ink mt-1">{{ $currencySymbol }}{{ number_format((float) $detail->total, 2) }}</p>
                </div>
            </div>

            {{-- Due date info --}}
            @if($detail->due_date)
                <div class="px-6 py-3 border-b border-line bg-surface-alt flex items-center gap-2 text-xs text-ink-muted">
                    <span>Due:</span>
                    <span @class([
                        'font-medium',
                        'text-danger' => $detail->due_date->isPast() && $detail->status === 'sent',
                        'text-ink' => !($detail->due_date->isPast() && $detail->status === 'sent'),
                    ])>
                        {{ $detail->due_date->format('d M Y') }}
                    </span>
                    @if($detail->due_date->isPast() && $detail->status === 'sent')
                        <span class="px-1.5 py-0.5 rounded-sm bg-red-100 text-danger font-medium">overdue</span>
                    @endif
                </div>
            @endif

            {{-- Lines --}}
            <div class="px-6 py-4 border-b border-line">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-semibold text-ink">Lines</h3>
                    @if($detail->status === 'draft' && !$showAddLine)
                        @can('update', $detail)
                            <flux:button wire:click="openAddLine" size="xs" variant="ghost" icon="plus">Add Line</flux:button>
                        @endcan
                    @endif
                </div>
                @php
                    // Tax is only levied with a VAT number; keep the column if an existing line already carries a rate.
                    $showTax = trim(app(\App\Modules\Core\Settings\CompanySettings::class)->tax_number) !== ''
                        || $lines->contains(fn ($l) => (float) $l->tax_rate > 0);
                @endphp
                <div class="overflow-x-auto">
                    <table class="w-full text-xs border-separate border-spacing-0">
                        <thead>
                            <tr class="text-ink-muted uppercase tracking-wide">
                                <th class="text-left py-2 pr-4 w-[38%]">Description</th>
                                <th class="text-left py-2 px-4">Account</th>
                                <th class="text-right py-2 px-4 whitespace-nowrap">Qty</th>
                                <th class="text-right py-2 px-4 whitespace-nowrap">Rate</th>
                                @if($showTax)
                                    <th class="text-right py-2 px-4 whitespace-nowrap">Tax%</th>
                                @endif
                                <th class="text-right py-2 pl-4 whitespace-nowrap">Total</th>
                                @if($detail->status === 'draft')
                                    <th class="w-12"></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lines as $line)
                                @if($editingLineId === $line->id)
                                    <tr class="border-t border-line">
                                        <td colspan="{{ $showTax ? 7 : 6 }}" class="pt-2 pb-1">
                                            <x-line-description wire:model="editingLine.description" placeholder="Description" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <td colspan="2" class="py-2 pr-2">
                                            <x-select wire:model="editingLine.account_id" size="sm" class="w-full">
                                                <option value="">—</option>
                                                @foreach($accounts as $account)
                                                    <option value="{{ $account->id }}">{{ $account->code }} {{ $account->name }}</option>
                                                @endforeach
                                            </x-select>
                                        </td>
                                        <td class="py-2 px-2">
                                            <input type="number" wire:model="editingLine.quantity" step="0.0001" class="w-24 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                        </td>
                                        <td class="py-2 px-2">
                                            <input type="number" wire:model="editingLine.unit_price" step="0.0001" class="w-32 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                        </td>
                                        @if($showTax)
                                        <td class="py-2 px-2">
                                            <input type="number" wire:model="editingLine.tax_rate" step="0.01" min="0" max="100" class="w-24 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                        </td>
                                        @endif
                                        <td class="py-2 pl-2 text-right font-medium text-ink tabular-nums whitespace-nowrap">
                                            {{ number_format((float) $line->line_total + (float) $line->tax_amount, 2) }}
                                        </td>
                                        @if($detail->status === 'draft')
                                            <td class="py-2">
                                                <div class="flex gap-1">
                                                    <button wire:click="saveLine" class="text-success hover:text-green-700">
                                                        <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                                                    </button>
                                                    <button wire:click="cancelLine" class="text-ink-muted hover:text-ink">
                                                        <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                                    </button>
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @else
                                    <tr class="border-t border-line group">
                                        <td class="py-2.5 pr-4 text-ink whitespace-pre-line">{{ $line->description ?? '—' }}</td>
                                        <td class="py-2.5 px-4 text-ink-soft">{{ $line->account?->display_name ?? '—' }}</td>
                                        <td class="py-2.5 px-4 text-right text-ink-soft tabular-nums whitespace-nowrap">{{ $line->quantity }}</td>
                                        <td class="py-2.5 px-4 text-right text-ink-soft tabular-nums whitespace-nowrap">{{ $currencySymbol }}{{ \App\Modules\Core\Models\DocumentLine::formatPrice($line->unit_price, true) }}</td>
                                        @if($showTax)
                                        <td class="py-2.5 px-4 text-right text-ink-soft tabular-nums whitespace-nowrap">
                                            {{ $line->tax_rate !== null ? number_format((float) $line->tax_rate, 2).'%' : '—' }}
                                        </td>
                                        @endif
                                        <td class="py-2.5 pl-4 text-right font-medium text-ink tabular-nums whitespace-nowrap">
                                            {{ number_format((float) $line->line_total + (float) $line->tax_amount, 2) }}
                                        </td>
                                        @if($detail->status === 'draft')
                                            <td class="py-2">
                                                <div class="flex gap-1 opacity-0 group-hover:opacity-100 transition-opacity">
                                                    <button wire:click="editLine('{{ $line->id }}')" class="text-ink-muted hover:text-ink">
                                                        <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path d="M13.586 3.586a2 2 0 112.828 2.828l-.793.793-2.828-2.828.793-.793zM11.379 5.793L3 14.172V17h2.828l8.38-8.379-2.83-2.828z"/></svg>
                                                    </button>
                                                    <button
                                                        wire:click="deleteLine('{{ $line->id }}')"
                                                        wire:confirm="Delete this line?"
                                                        class="text-ink-muted hover:text-danger"
                                                    >
                                                        <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v6a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                                    </button>
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @endif
                            @endforeach

                            {{-- Add line form --}}
                            @if($showAddLine)
                                <tr class="border-t border-line bg-surface-alt">
                                    <td colspan="{{ $showTax ? 7 : 6 }}" class="pt-2 pb-1">
                                        <x-line-description wire:model="newLine.description" placeholder="Description" autofocus />
                                    </td>
                                </tr>
                                <tr class="bg-surface-alt">
                                    <td colspan="2" class="py-2 pr-2">
                                        <x-select wire:model="newLine.account_id" size="sm" class="w-full">
                                            <option value="">—</option>
                                            @foreach($accounts as $account)
                                                <option value="{{ $account->id }}">{{ $account->code }} {{ $account->name }}</option>
                                            @endforeach
                                        </x-select>
                                    </td>
                                    <td class="py-2 px-2">
                                        <input type="number" wire:model="newLine.quantity" step="0.0001" class="w-24 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                    </td>
                                    <td class="py-2 px-2">
                                        <input type="number" wire:model="newLine.unit_price" step="0.0001" placeholder="0.00" class="w-32 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                    </td>
                                    @if($showTax)
                                    <td class="py-2 px-2">
                                        <input type="number" wire:model="newLine.tax_rate" step="0.01" min="0" max="100" class="w-24 border border-line rounded-sm px-2 py-1.5 text-sm text-right" />
                                    </td>
                                    @endif
                                    <td class="py-2 pl-2 text-right text-ink-muted text-xs whitespace-nowrap">—</td>
                                    <td class="py-2">
                                        <div class="flex gap-1">
                                            <button wire:click="saveNewLine" class="text-success hover:text-green-700">
                                                <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                                            </button>
                                            <button wire:click="cancelAddLine" class="text-ink-muted hover:text-ink">
                                                <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endif

                            @if($lines->isEmpty() && !$showAddLine)
                                <tr>
                                    <td colspan="7" class="py-6 text-center text-xs text-ink-muted">No lines yet.</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Notes --}}
            @if($detail->notes)
                <div class="px-6 py-4 border-b border-line">
                    <p class="text-xs font-medium text-ink-muted uppercase tracking-wide mb-1">Notes</p>
                    <p class="text-sm text-ink">{{ $detail->notes }}</p>
                </div>
            @endif

            {{-- Payments --}}
            @php
                $payments = $detail->childDocuments()
                    ->wherePivot('relationship_type', 'payment_for')
                    ->orderBy('issue_date')
                    ->get();
            @endphp
            @if($payments->isNotEmpty() || in_array($detail->status, ['partially_paid', 'paid']))
                <div class="px-6 py-4">
                    <p class="text-xs font-medium text-ink-muted uppercase tracking-wide mb-3">Payments</p>
                    @if($payments->isEmpty())
                        <p class="text-sm text-ink-muted">No payments recorded.</p>
                    @else
                        <div class="space-y-2">
                            @foreach($payments as $payment)
                                <div class="flex items-center justify-between text-sm">
                                    <div class="flex items-center gap-3">
                                        <span class="text-ink-muted">{{ $payment->issue_date?->format('d M Y') }}</span>
                                        @if($payment->reference)
                                            <span class="text-ink-soft">{{ $payment->reference }}</span>
                                        @endif
                                    </div>
                                    <span class="font-medium tabular-nums">{{ $detail->currency }} {{ number_format((float) $payment->total, 2) }}</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-3 pt-3 border-t border-line flex justify-between text-sm">
                            <span class="text-ink-muted">Balance due</span>
                            <span class="font-semibold tabular-nums {{ (float) $detail->balance_due <= 0 ? 'text-success' : 'text-ink' }}">
                                {{ $detail->currency }} {{ number_format((float) $detail->balance_due, 2) }}
                            </span>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
    @endif
</flux:modal>

{{-- ===== Send Invoice Modal ===== --}}
<flux:modal name="send-invoice" wire:model.self="showSendModal" class="w-[480px]">
    <div class="p-6">
        <flux:heading size="lg" class="font-semibold mb-1">{{ $detail?->status === 'draft' ? 'Send Invoice' : 'Resend Invoice' }}</flux:heading>
        <p class="text-sm text-ink-soft mb-5">
            @if($detail?->status === 'draft')
                A PDF will be generated and emailed to the selected recipients. The invoice will be marked as sent.
            @else
                A new PDF will be generated and emailed to the selected recipients.
            @endif
        </p>

        @if($sendError)
            <div class="mb-4 px-4 py-3 rounded-sm bg-red-50 border border-red-200 text-sm text-danger">
                {{ $sendError }}
            </div>
        @endif

        @if(count($sendRecipients) > 0)
            <div class="mb-5">
                <p class="text-xs font-semibold text-ink-muted uppercase tracking-wide mb-2">Recipients</p>
                <div class="space-y-2">
                    @foreach($sendRecipients as $i => $recipient)
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input
                                type="checkbox"
                                wire:model="sendRecipients.{{ $i }}.selected"
                                class="rounded-sm border-line text-primary focus:ring-primary"
                            />
                            <span class="text-sm">
                                <span class="font-medium">{{ $recipient['name'] }}</span>
                                <span class="text-ink-muted ml-1">{{ $recipient['email'] }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </div>
        @else
            <div class="mb-5 px-4 py-3 rounded-sm bg-surface-alt border border-line text-sm text-ink-muted">
                No contacts with "receives invoices" enabled found. Add contacts to the client with that flag set.
            </div>
        @endif

        <div class="flex gap-3 justify-end">
            <flux:button variant="ghost" wire:click="$set('showSendModal', false)">Cancel</flux:button>
            <flux:button
                variant="primary"
                wire:click="confirmSend"
                wire:loading.attr="disabled"
                wire:target="confirmSend"
                :disabled="count(array_filter($sendRecipients, fn($r) => $r['selected'])) === 0"
            >
                {{ $detail?->status === 'draft' ? 'Send Invoice' : 'Resend Invoice' }}
            </flux:button>
        </div>
    </div>
</flux:modal>

{{-- ===== Refund Credit Modal ===== --}}
<flux:modal name="refund-credit" wire:model.self="showRefundModal" class="w-[440px]">
    <div class="p-6">
        <flux:heading size="lg" class="font-semibold mb-1">Refund Credit</flux:heading>
        <p class="text-sm text-ink-soft mb-5">Pay back some or all of the credit held for this client. The refund goes out of the default bank account.</p>

        <div class="space-y-4">
            <flux:field>
                <flux:label>Amount <span class="text-danger">*</span></flux:label>
                <flux:input type="number" wire:model="refundForm.amount" step="0.01" min="0.01" placeholder="0.00" />
                @error('refundForm.amount') <flux:error>{{ $message }}</flux:error> @enderror
            </flux:field>

            <flux:field>
                <flux:label>Date <span class="text-danger">*</span></flux:label>
                <flux:input type="date" wire:model="refundForm.date" />
                @error('refundForm.date') <flux:error>{{ $message }}</flux:error> @enderror
            </flux:field>

            <flux:field>
                <flux:label>Reference</flux:label>
                <flux:input wire:model="refundForm.reference" placeholder="Bank reference, etc." />
                @error('refundForm.reference') <flux:error>{{ $message }}</flux:error> @enderror
            </flux:field>
        </div>

        <div class="flex gap-3 justify-end mt-6">
            <flux:button variant="ghost" wire:click="$set('showRefundModal', false)">Cancel</flux:button>
            <flux:button variant="primary" wire:click="submitRefund">Refund</flux:button>
        </div>
    </div>
</flux:modal>

{{-- ===== Record Payment Modal ===== --}}
<flux:modal name="record-payment" wire:model.self="showPaymentModal" class="w-[440px]">
    <div class="p-6">
        <flux:heading size="lg" class="font-semibold mb-1">Record Payment</flux:heading>
        <p class="text-sm text-ink-soft mb-5">Record a payment received against this invoice. Anything above the balance due is held as credit for the client.</p>

        <div class="space-y-4">
            <flux:field>
                <flux:label>Amount <span class="text-danger">*</span></flux:label>
                <flux:input type="number" wire:model.live.debounce.400ms="paymentForm.amount" step="0.01" min="0.01" placeholder="0.00" />
                @error('paymentForm.amount') <flux:error>{{ $message }}</flux:error> @enderror
                @php
                    $paymentDoc = $showPaymentModal && $detailId ? Document::find($detailId) : null;
                    $paymentBalance = $paymentDoc ? (float) $paymentDoc->balance_due : 0.0;
                    $paymentExcess = round((float) ($paymentForm['amount'] ?? 0) - $paymentBalance, 2);
                @endphp
                @if($paymentDoc && $paymentExcess > 0.01)
                    <p class="text-sm text-ink-soft mt-1">
                        {{ $paymentDoc->currency }} {{ number_format($paymentBalance, 2) }} is applied to this invoice and
                        {{ $paymentDoc->currency }} {{ number_format($paymentExcess, 2) }} is held as credit for the client.
                    </p>
                @endif
            </flux:field>

            <flux:field>
                <flux:label>Date <span class="text-danger">*</span></flux:label>
                <flux:input type="date" wire:model="paymentForm.date" />
                @error('paymentForm.date') <flux:error>{{ $message }}</flux:error> @enderror
            </flux:field>

            <flux:field>
                <flux:label>Reference</flux:label>
                <flux:input wire:model="paymentForm.reference" placeholder="Bank reference, cheque number, etc." />
                @error('paymentForm.reference') <flux:error>{{ $message }}</flux:error> @enderror
            </flux:field>
        </div>

        <div class="flex gap-3 justify-end mt-6">
            <flux:button variant="ghost" wire:click="$set('showPaymentModal', false)">Cancel</flux:button>
            <flux:button variant="primary" wire:click="submitPayment">Record Payment</flux:button>
        </div>
    </div>
</flux:modal>

{{-- ===== Delete Confirm ===== --}}
<flux:modal name="delete-confirm" wire:model.self="showDeleteConfirm" class="w-[400px]">
    <div class="p-6">
        <flux:heading size="lg" class="font-semibold mb-2">Delete Invoice?</flux:heading>
        <p class="text-sm text-ink-soft mb-6">This will permanently delete the draft invoice and all its lines.</p>
        <div class="flex gap-3 justify-end">
            <flux:button variant="ghost" wire:click="$set('showDeleteConfirm', false)">Cancel</flux:button>
            <flux:button variant="danger" wire:click="confirmDelete">Delete</flux:button>
        </div>
    </div>
</flux:modal>

</div>
