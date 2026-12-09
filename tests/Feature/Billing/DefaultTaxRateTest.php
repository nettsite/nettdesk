<?php

use App\Modules\Accounting\Models\Account;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Settings\BillingSettings;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\PartyService;
use App\Modules\Core\Settings\CompanySettings;
use Livewire\Livewire;
use Nettsite\NettMail\Core\Domain\Templates\TemplateType;
use NettSite\NettMail\Models\Template;

function dtrSetVatNumber(string $number): void
{
    $company = app(CompanySettings::class);
    $company->tax_number = $number;
    $company->save();
}

function dtrSettingsAdmin(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo('access-panel');

    return $user;
}

function dtrEmailTemplate(string $name): Template
{
    return Template::create([
        'name' => $name,
        'type' => TemplateType::Transactional,
        'subject' => 'Subject',
        'html' => '<p>Body</p>',
    ]);
}

/** Sets the billing-tab fields that are required before the page will save at all. */
function dtrFillRequiredBillingFields(mixed $component): mixed
{
    return $component
        ->set('invoiceEmailTemplateId', dtrEmailTemplate('Invoice Email')->id)
        ->set('paymentEmailTemplateId', dtrEmailTemplate('Payment Receipt Email')->id);
}

it('has no default VAT rate when the company has no VAT number', function (): void {
    dtrSetVatNumber('');

    expect(app(BillingSettings::class)->defaultTaxRate())->toBe('');

    dtrSetVatNumber('   ');

    expect(app(BillingSettings::class)->defaultTaxRate())->toBe('');
});

it('uses the configured default VAT rate once the company has a VAT number', function (): void {
    dtrSetVatNumber('4123456789');

    expect(app(BillingSettings::class)->defaultTaxRate())->toBe('15');

    $settings = app(BillingSettings::class);
    $settings->default_tax_rate = 17.5;
    $settings->save();

    expect(app(BillingSettings::class)->defaultTaxRate())->toBe('17.5');
});

it('starts a new invoice line with no VAT when there is no VAT number', function (): void {
    dtrSetVatNumber('');

    $client = app(PartyService::class)->createBusiness([
        'business_type' => 'company',
        'legal_name' => 'Tax Test Ltd',
        'trading_name' => 'Tax Test',
        'status' => 'active',
    ], ['client']);
    $invoice = app(BillingService::class)->createDraft($client, ['issue_date' => now()->toDateString()]);

    $user = User::factory()->create();
    $user->givePermissionTo(['documents-view-any', 'documents-view', 'documents-update']);
    $this->actingAs($user);

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openAddLine')
        ->assertSet('newLine.tax_rate', '');

    dtrSetVatNumber('4123456789');
    $settings = app(BillingSettings::class);
    $settings->default_tax_rate = 16.0;
    $settings->save();

    Livewire::test('pages.sales-invoices.index')
        ->call('openDetail', $invoice->id)
        ->call('openAddLine')
        ->assertSet('newLine.tax_rate', '16');
});

it('saves the default VAT rate from the billing settings', function (): void {
    $this->actingAs(dtrSettingsAdmin());

    $component = Livewire::test('pages.settings.index', ['tab' => 'billing'])
        ->set('tab', 'billing')
        ->assertSet('defaultTaxRate', 15.0)
        ->set('defaultTaxRate', '16.5');

    dtrFillRequiredBillingFields($component)->call('save')->assertHasNoErrors();

    expect(app(BillingSettings::class)->default_tax_rate)->toBe(16.5);
});

it('rejects a default VAT rate outside 0 to 100', function (): void {
    $this->actingAs(dtrSettingsAdmin());

    $component = Livewire::test('pages.settings.index', ['tab' => 'billing'])
        ->set('tab', 'billing')
        ->set('defaultTaxRate', '150');

    dtrFillRequiredBillingFields($component)->call('save')->assertHasErrors(['defaultTaxRate']);
});

it('offers the AR control account in the default receivable select but not its client sub-accounts', function (): void {
    $control = Account::factory()->asset()->create([
        'code' => '1100',
        'name' => 'Accounts Receivable Control',
        'allow_direct_posting' => false,
    ]);
    Account::factory()->asset()->create([
        'account_group_id' => $control->account_group_id,
        'parent_id' => $control->id,
        'code' => '1100-0001',
        'name' => 'Accounts Receivable Control — Some Client',
        'allow_direct_posting' => false,
    ]);

    $this->actingAs(dtrSettingsAdmin());

    Livewire::test('pages.settings.index')
        ->set('tab', 'billing')
        ->assertSeeHtml('value="'.$control->id.'"')
        ->assertDontSee('1100-0001 — Accounts Receivable Control — Some Client');
});

it('lets the AR control account be saved as the default receivable account', function (): void {
    $control = Account::factory()->asset()->create(['code' => '1100', 'allow_direct_posting' => false]);
    Account::factory()->asset()->create([
        'account_group_id' => $control->account_group_id,
        'parent_id' => $control->id,
        'allow_direct_posting' => false,
    ]);

    $this->actingAs(dtrSettingsAdmin());

    $component = Livewire::test('pages.settings.index', ['tab' => 'billing'])
        ->set('tab', 'billing')
        ->set('defaultReceivableAccountId', $control->id);

    dtrFillRequiredBillingFields($component)->call('save')->assertHasNoErrors();

    expect(app(BillingSettings::class)->default_receivable_account_id)->toBe($control->id);
});
