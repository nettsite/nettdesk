<?php

namespace App\Modules\Billing\Settings;

use App\Modules\Core\Settings\CompanySettings;
use Spatie\LaravelSettings\Settings;

class BillingSettings extends Settings
{
    /** Day of month on which billing periods begin (1–28). */
    public int $billing_period_day = 25;

    /** Default AR control account ID (UUID of an asset account). Null until configured. */
    public ?string $default_receivable_account_id = null;

    /** Default bank account ID used when recording payments. */
    public ?string $default_contra_account_id = null;

    /** Default payment term ID applied to new sales invoices when the client has none. */
    public ?string $default_payment_term_id = null;

    /** Tax liability account ID used on sales invoices. */
    public ?string $tax_liability_account_id = null;

    /** NettMail template used as the complete invoice email (subject + body). Null = built-in fallback text. */
    public ?string $invoice_email_template_id = null;

    /** NettMail template used as the complete payment receipt email (subject + body). Null = built-in fallback text. */
    public ?string $payment_email_template_id = null;

    /** Floor for the next payment/receipt number. Null = continue counting from the highest existing number. Auto-advances after each payment. */
    public ?int $next_receipt_number = null;

    /** Floor for the next sales invoice number. Null = continue counting from the highest existing number. Auto-advances after each invoice. */
    public ?int $next_invoice_number = null;

    /** VAT rate (%) a new document line starts with, when the company has a VAT number. */
    public float $default_tax_rate = 15.0;

    /** Printed under "Invoice Terms:" when an invoice has no terms of its own. */
    public string $default_invoice_terms = '';

    /** Printed at the foot of the invoice (e.g. bank details) when an invoice has no footer of its own. */
    public string $default_invoice_footer = '';

    /**
     * The VAT rate a new document line starts with. Only a registered vendor
     * can charge VAT, so without a VAT number in the General settings there is
     * no default rate.
     */
    public function defaultTaxRate(): string
    {
        if (trim(app(CompanySettings::class)->tax_number) === '') {
            return '';
        }

        return (string) $this->default_tax_rate;
    }

    public static function group(): string
    {
        return 'billing';
    }
}
