<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\PaymentReceipt;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Queries\InvoicePayload;
use App\Domain\Settings\CompanyProfile;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\App;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Premium invoices and receipts: issued under Banij's registered company,
 * addressed to the account, shown on screen and downloadable as a PDF — and,
 * like the pages they copy, only ever the account's own.
 */

function billingDocumentPayment(array $attributes = []): Payment
{
    $payment = Payment::create([
        'business_account_id' => test()->account->id,
        'purpose' => PaymentPurpose::WalletTopUp,
        'status' => PaymentStatus::Paid,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('2500.00', Currency::BDT),
        'gateway' => 'sslcommerz',
        'gateway_reference' => 'val-77',
        'gateway_mode' => 'live',
        'completed_at' => now(),
        ...$attributes,
    ]);

    PaymentAllocation::create([
        'payment_id' => $payment->id,
        'type' => AllocationType::WalletDeposit,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('2500.00', Currency::BDT),
        'description' => 'Wallet top-up',
        'sort_order' => 1,
    ]);

    return $payment;
}

function billingDocumentInvoice(): Invoice
{
    $payment = app(RecordPaymentFromQuote::class)->handle(
        account: test()->account,
        quote: new ActivationQuote([
            new QuoteLine(AllocationType::RenewalFee, Money::fromDecimal('4000.00', Currency::BDT), 'Growth package renewal'),
            new QuoteLine(AllocationType::Tax, Money::fromDecimal('600.00', Currency::BDT), 'VAT (15%)'),
        ], Currency::BDT),
        purpose: PaymentPurpose::PackageRenewal,
    );

    return Invoice::query()->where('payment_id', $payment->id)->firstOrFail();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->owner = $this->account->owner;

    app(CompanyProfile::class)->update([
        'legal_name' => 'Winter Technologies Limited',
        'trading_name' => 'Banij',
        'address' => 'House 12, Road 5, Dhanmondi, Dhaka 1205',
        'phone' => '+8809600000000',
        'email' => 'accounts@banij.test',
        'bin' => '004567891-0101',
        'tin' => '123456789012',
        'trade_licence' => 'TRAD/DNCC/012345/2026',
        'document_note' => 'Payment is due on receipt.',
    ], testPlatformStaff(PlatformRole::SuperAdmin));
});

describe('the invoice', function () {
    it('shows the document on screen, issued by the registered company', function () {
        $invoice = billingDocumentInvoice();

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.show', $invoice->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/invoice')
                ->where('document.kind', 'invoice')
                ->where('document.number', $invoice->number)
                ->where('document.issuer.legal_name', 'Winter Technologies Limited')
                ->where('document.issuer.trading_as', 'Banij')
                ->where('document.issuer.bin', '004567891-0101')
                ->where('document.customer.name', $this->account->name)
                ->has('document.lines', 2));
    });

    it('downloads as a PDF named after the invoice', function () {
        $invoice = billingDocumentInvoice();

        $response = $this->actingAs($this->owner)
            ->get(route('subscription.invoices.pdf', $invoice->public_id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        expect($response->headers->get('content-disposition'))->toContain($invoice->number.'.pdf')
            ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
    });

    it('is a real PDF on US Letter paper', function () {
        $invoice = billingDocumentInvoice();

        $bytes = (string) $this->actingAs($this->owner)
            ->get(route('subscription.invoices.pdf', $invoice->public_id))
            ->getContent();

        expect($bytes)->toStartWith('%PDF-')
            ->toMatch('#/MediaBox \[0\.0+ 0\.0+ 612\.0+ 792\.0+\]#');
    });

    it('is always a file to keep: printing has its own page', function () {
        $invoice = billingDocumentInvoice();

        $response = $this->actingAs($this->owner)
            ->get(route('subscription.invoices.pdf', ['invoice' => $invoice->public_id, 'inline' => 1]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        expect($response->headers->get('content-disposition'))->toStartWith('attachment;');
    });

    it('is a download, never kept by a shared cache', function () {
        $invoice = billingDocumentInvoice();

        $response = $this->actingAs($this->owner)
            ->get(route('subscription.invoices.pdf', $invoice->public_id));

        expect($response->headers->get('content-disposition'))->toStartWith('attachment;')
            ->and($response->headers->get('cache-control'))->toContain('no-store')
            ->and($response->headers->get('x-content-type-options'))->toBe('nosniff');
    });

    it('runs onto more pages, numbered, when it has many lines', function () {
        $invoice = billingDocumentInvoice()->load(['lines', 'payment.taxLines', 'payment.payable']);
        $detail = app(InvoicePayload::class)->detail($invoice, $this->account);
        $detail['lines'] = array_fill(0, 80, $detail['lines'][0]);

        $bytes = app(BillingPdf::class)->render(fn () => app(BillingDocument::class)->invoice($detail, $this->account));

        expect(preg_match_all('#/Type /Page\b#', $bytes))->toBeGreaterThan(1);
    });

    it('fits thirty lines on a single page', function () {
        $invoice = billingDocumentInvoice()->load(['lines', 'payment.taxLines', 'payment.payable']);
        $detail = app(InvoicePayload::class)->detail($invoice, $this->account);
        $detail['lines'] = array_fill(0, 30, $detail['lines'][0]);

        $bytes = app(BillingPdf::class)->render(fn () => app(BillingDocument::class)->invoice($detail, $this->account, embedLogo: true));

        expect(preg_match_all('#/Type /Page\b#', $bytes))->toBe(1);
    });

    it('prints and downloads on a server without PHP\'s GD extension', function () {
        // The PDF engine needs GD for a PNG logo; without it the logo comes from a JPEG.
        app()->instance(BillingPdf::class, new class extends BillingPdf
        {
            protected function hasGd(): bool
            {
                return false;
            }
        });
        $invoice = billingDocumentInvoice();

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.pdf', $invoice->public_id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $html = app(BillingPdf::class)->html(fn () => app(BillingDocument::class)->invoice(
            app(InvoicePayload::class)->detail($invoice->load(['lines', 'payment.taxLines', 'payment.payable']), $this->account),
            $this->account,
            embedLogo: true,
        ));

        expect($html)->toContain('src="data:image/jpeg;base64,')
            ->not->toContain('data:image/png');
    });

    it('prints the company, the customer, the lines and the totals', function () {
        $invoice = billingDocumentInvoice()->load(['lines', 'payment.taxLines', 'payment.payable']);

        $html = app(BillingPdf::class)->html(fn () => app(BillingDocument::class)->invoice(
            app(InvoicePayload::class)->detail($invoice, $this->account),
            $this->account,
        ));

        expect($html)
            ->toContain('Winter Technologies Limited')
            ->toContain('Trading as Banij')
            ->toContain('VAT BIN 004567891-0101')
            ->toContain('TRAD/DNCC/012345/2026')
            ->toContain(e($this->account->name))
            ->toContain('Growth package renewal')
            ->toContain('4,600.00')
            ->toContain('Four Thousand Six Hundred Taka Only')
            ->toContain('Amount (BDT)')
            ->toContain('Payment is due on receipt.')
            ->toContain('computer-generated');
    });

    it('is never another account\'s to download', function () {
        $invoice = billingDocumentInvoice();
        $stranger = testBusinessAccount(AccountStatus::Active)->owner;

        $this->actingAs($stranger)
            ->get(route('subscription.invoices.pdf', $invoice->public_id))
            ->assertNotFound();
    });
});

describe('the receipt', function () {
    it('downloads as a PDF named after the receipt', function () {
        $payment = billingDocumentPayment();

        $response = $this->actingAs($this->owner)
            ->get(route('subscription.receipts.pdf', $payment->public_id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        expect($response->headers->get('content-disposition'))
            ->toContain(BillingPdf::filename(PaymentReceipt::numberFor($payment)));
    });

    it('has no PDF for money that never arrived', function () {
        $payment = billingDocumentPayment(['status' => PaymentStatus::Pending, 'completed_at' => null]);

        $this->actingAs($this->owner)
            ->get(route('subscription.receipts.pdf', $payment->public_id))
            ->assertNotFound();
    });

    it('is never another account\'s to download', function () {
        $payment = billingDocumentPayment();
        $stranger = testBusinessAccount(AccountStatus::Active)->owner;

        $this->actingAs($stranger)
            ->get(route('subscription.receipts.pdf', $payment->public_id))
            ->assertNotFound();
    });

    it('lists the payment itself when it was recorded without any lines', function () {
        $payment = billingDocumentPayment();
        $payment->allocations()->delete();

        $document = app(BillingDocument::class)->receipt(
            PaymentReceipt::forPayment($payment->load('allocations')),
            $this->account,
        );

        expect($document['lines'])->toHaveCount(1)
            ->and($document['lines'][0]['label'])->toBe(PaymentPurpose::WalletTopUp->label())
            ->and($document['lines'][0]['value'])->toBe('2,500.00');
    });

    it('marks a sandbox payment as a test on every page', function () {
        $payment = billingDocumentPayment(['gateway_mode' => 'sandbox'])->load('allocations');

        $html = app(BillingPdf::class)->html(fn () => app(BillingDocument::class)->receipt(
            PaymentReceipt::forPayment($payment),
            $this->account,
        ));

        expect($html)->toContain('TEST PAYMENT')
            ->toContain('not proof of payment');
    });

    it('is drawn in English whatever language the screen is in', function () {
        $payment = billingDocumentPayment()->load('allocations');
        App::setLocale('bn');

        $html = app(BillingPdf::class)->html(fn () => app(BillingDocument::class)->receipt(
            PaymentReceipt::forPayment($payment),
            $this->account,
        ));

        expect($html)->toContain('Payment receipt')
            ->toContain('Amount received')
            ->toContain('SSLCommerz')
            ->and(App::getLocale())->toBe('bn');
    });
});

describe('printing', function () {
    it('opens the invoice on a print page, as an order\'s invoice prints', function () {
        $invoice = billingDocumentInvoice();

        $response = $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', $invoice->public_id))
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('data-print-panel', false)
            ->assertSee($invoice->number)
            ->assertSee('Four Thousand Six Hundred Taka Only')
            ->assertSee(route('subscription.invoices.pdf', $invoice->public_id), false)
            // Only when asked: the panel's own Print button prints otherwise.
            ->assertDontSee('window.print(); });', false);

        expect($response->headers->get('cache-control'))->toContain('no-store')
            ->and($response->headers->get('content-security-policy'))->toContain("default-src 'none'");
    });

    it('opens the print dialog at once when asked to', function () {
        $invoice = billingDocumentInvoice();

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', [$invoice->public_id, 'autoprint' => 1]))
            ->assertOk()
            ->assertSee('window.print(); });', false);
    });

    it('prints on US Letter, or on A4 when chosen', function () {
        $invoice = billingDocumentInvoice();

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', $invoice->public_id))
            ->assertSee('@page { size: letter;', false);

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', [$invoice->public_id, 'size' => 'a4']))
            ->assertSee('@page { size: A4;', false);

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', [$invoice->public_id, 'size' => 'tabloid']))
            ->assertSee('@page { size: letter;', false);
    });

    it('opens the receipt on a print page too', function () {
        $payment = billingDocumentPayment();

        $this->actingAs($this->owner)
            ->get(route('subscription.receipts.print', [$payment->public_id, 'autoprint' => 1]))
            ->assertOk()
            ->assertSee('data-print-panel', false)
            ->assertSee(PaymentReceipt::numberFor($payment))
            ->assertSee(route('subscription.receipts.pdf', $payment->public_id), false);
    });

    it('keeps the paper in English when the reader uses Bangla, as the PDF does', function () {
        $this->owner->forceFill(['locale' => 'bn'])->save();
        $invoice = billingDocumentInvoice();

        $this->actingAs($this->owner)
            ->get(route('subscription.invoices.print', $invoice->public_id))
            ->assertOk()
            ->assertSee('Amount in words')
            ->assertSee('বন্ধ করুন');
    });

    it('is never another account\'s to print', function () {
        $invoice = billingDocumentInvoice();
        $payment = billingDocumentPayment();
        $stranger = testBusinessAccount(AccountStatus::Active)->owner;

        $this->actingAs($stranger)->get(route('subscription.invoices.print', $invoice->public_id))->assertNotFound();
        $this->actingAs($stranger)->get(route('subscription.receipts.print', $payment->public_id))->assertNotFound();
    });
});
