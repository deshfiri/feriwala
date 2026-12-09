<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Notification\Enums\SmsStatus;
use App\Domain\Notification\Enums\WebsiteNotificationEvent;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Notification\Website\CollectSmsCharges;
use App\Domain\Notification\Website\SendWebsiteOrderNotification;
use App\Domain\Notification\Website\SmsPricing;
use App\Domain\Notification\Website\WebsiteNotificationSettings;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Customers\CustomerVerificationCodes;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\WebsiteAddresses;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Data\SmsResult;
use App\Notifications\Website\StorefrontPasswordReset;
use App\Support\Localization\Locale;
use App\Support\Localization\MobileNumber;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Website customer notifications (D42): email free, SMS charged to the shop
 * owner's wallet — waiting for a top-up when the balance cannot cover it.
 * The SMS provider is a spy here; no real SMS or email leaves the test.
 */
beforeEach(function () {
    $this->sent = collect();
    $this->providerAnswer = new ArrayObject(['ok' => true]);

    app()->instance(SmsProvider::class, new class($this->sent, $this->providerAnswer) implements SmsProvider
    {
        public function __construct(private Collection $sent, private ArrayObject $answer) {}

        public function send(SmsMessage $message): SmsResult
        {
            $this->sent->push($message);

            return $this->answer['ok'] ? SmsResult::accepted('test') : SmsResult::rejected('Number blocked by the operator');
        }

        public function balance(): ?string
        {
            return null;
        }

        public function name(): string
        {
            return 'spy';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function requiredConfiguration(): array
        {
            return [];
        }

        public function missingConfiguration(): array
        {
            return [];
        }
    });

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Nasrin Fashion']);
    $this->order = notifyWebsiteOrder('Ayesha Rahman', '+8801712345678', 'ayesha@example.test');

    $this->pricing = app(SmsPricing::class);
});

/** A website order, complete as the database requires one, for this test's shop. */
function notifyWebsiteOrder(string $name, string $mobile, ?string $email): Order
{
    $website = test()->website;
    $customer = WebsiteCustomer::query()->create(['website_id' => $website->id, 'mobile' => $mobile, 'name' => $name]);
    $payment = Payment::query()->create([
        'business_account_id' => $website->business_account_id,
        'purpose' => PaymentPurpose::WebsiteOrder,
        'status' => PaymentStatus::Draft,
        'amount' => Money::fromDecimal('1000.00', Currency::BDT),
    ]);
    $address = ['line1' => 'House 1', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD'];

    return Order::factory()->create([
        'source' => OrderSource::Website,
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'website_customer_id' => $customer->id,
        'storefront_order_reference' => 'SF-'.Str::upper(Str::random(8)),
        'payment_id' => $payment->id,
        'idempotency_key' => (string) Str::uuid(),
        'billing_address' => $address,
        'shipping_address' => $address,
        'cart_id' => null,
        'placed_by' => null,
        'customer' => array_filter(['name' => $name, 'mobile' => $mobile, 'email' => $email]),
    ]);
}

function notifySms(bool $on = true, ?array $events = null): void
{
    $all = array_map(fn (WebsiteNotificationEvent $event) => $event->value, WebsiteNotificationEvent::cases());
    test()->website->forceFill(['notification_settings' => [
        'email' => ['enabled' => true, 'events' => $all],
        'sms' => ['enabled' => $on, 'events' => $events ?? $all],
    ]])->save();
}

function notifyMoment(string $event = 'order_dispatched'): void
{
    (new SendWebsiteOrderNotification(test()->order->id, $event))->handle(
        app(WebsiteNotificationSettings::class),
        app(WebsiteAddresses::class),
        app(MobileNumber::class),
    );
}

function notifyBalance(): string
{
    return Wallet::query()->where('business_account_id', test()->account->id)->sole()->refresh()->total->toDecimal();
}

function sentMails(): array
{
    // Platform mail and storefront mail go through separate mailers.
    return [
        ...app('mail.manager')->mailer()->getSymfonyTransport()->messages()->all(),
        ...app('mail.manager')->mailer('storefront')->getSymfonyTransport()->messages()->all(),
    ];
}

it('emails the customer for free, and sends no SMS until the shop turns SMS on', function () {
    websiteTestWallet($this->account, '100.00');
    notifyMoment('order_dispatched');

    expect(sentMails())->toHaveCount(1)
        ->and(sentMails()[0]->getOriginalMessage()->getSubject())->toContain('is on its way')
        ->and(SmsMessageRecord::query()->count())->toBe(0)
        ->and(notifyBalance())->toBe('100.00');
});

it('sends the SMS, then charges the owner per SMS part from the wallet — once', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('0.50', Currency::BDT));
    websiteTestWallet($this->account, '10.00');
    notifySms();

    notifyMoment('order_dispatched');
    notifyMoment('order_dispatched');

    $sms = SmsMessageRecord::query()->sole();
    expect($sms->status)->toBe(SmsStatus::Sent)
        ->and($sms->website_id)->toBe($this->website->id)
        ->and($sms->business_account_id)->toBe($this->account->id)
        ->and($sms->charge_amount)->toBe('0.50')
        ->and($sms->charge_status)->toBe('collected')
        ->and($sms->wallet_transaction_id)->not->toBeNull()
        ->and($this->sent)->toHaveCount(1)
        ->and($this->sent[0]->body)->toContain('Nasrin Fashion')->toContain('on its way')
        ->and(notifyBalance())->toBe('9.50');

    $entry = LedgerEntry::query()->where('wallet_transaction_id', $sms->wallet_transaction_id)->sole();
    expect($entry->type)->toBe(LedgerTransactionType::SmsChargeDebit);
});

it('sends SMS even with an empty wallet, and takes every charge owed at once from the next money in', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('0.50', Currency::BDT));
    $wallet = websiteTestWallet($this->account, '0.00');
    notifySms();

    // Twenty orders, twenty SMS, no money: every SMS still goes.
    foreach (range(1, 20) as $n) {
        $this->order = notifyWebsiteOrder('Customer '.$n, '+88017123456'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), null);
        notifyMoment('order_confirmed');
    }

    expect($this->sent)->toHaveCount(20)
        ->and(SmsMessageRecord::query()->where('charge_status', 'pending')->count())->toBe(20)
        ->and(notifyBalance())->toBe('0.00');

    expect(app(WebsiteNotificationSettings::class)->present($this->website)['owed'])
        ->toBe(['count' => 20, 'amount' => Money::fromDecimal('10.00', Currency::BDT)->jsonSerialize()]);

    // ৳100 of profit arrives: the ৳10 owed is taken in one go, as one line on the statement.
    app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, Money::fromDecimal('100.00', Currency::BDT), new PostingContext(source: 'test', description: 'Storefront profit'));

    $debits = LedgerEntry::query()->where('type', LedgerTransactionType::SmsChargeDebit->value)->get();
    expect(SmsMessageRecord::query()->where('charge_status', 'collected')->count())->toBe(20)
        ->and(SmsMessageRecord::query()->distinct()->pluck('wallet_transaction_id')->count())->toBe(1)
        ->and($debits->pluck('wallet_transaction_id')->unique())->toHaveCount(1)
        ->and(WalletTransaction::query()->find($debits->first()->wallet_transaction_id)->description)->toBe('SMS notifications: 20 SMS')
        ->and(notifyBalance())->toBe('90.00');
});

it('takes as many of the oldest charges as the money covers, and leaves the rest owed', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('1.00', Currency::BDT));
    $wallet = websiteTestWallet($this->account, '0.00');
    notifySms();

    foreach (['order_confirmed', 'order_dispatched', 'order_delivered'] as $moment) {
        notifyMoment($moment);
    }

    app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal('2.00', Currency::BDT), new PostingContext(source: 'test', description: 'Top-up'));

    $statuses = SmsMessageRecord::query()->orderBy('id')->pluck('charge_status')->all();
    expect($statuses)->toBe(['collected', 'collected', 'pending'])
        ->and(notifyBalance())->toBe('0.00');

    // The next money takes the rest.
    app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal('5.00', Currency::BDT), new PostingContext(source: 'test', description: 'Top-up'));
    expect(SmsMessageRecord::query()->where('charge_status', 'pending')->count())->toBe(0)
        ->and(notifyBalance())->toBe('4.00');
});

it('always sends a customer\'s code, even with an empty wallet and the shop\'s SMS off, charges the shop and lists it', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('0.50', Currency::BDT));
    $wallet = websiteTestWallet($this->account, '0.00');
    notifySms(false);

    $codes = app(CustomerVerificationCodes::class);
    $codes->send($this->website, 'mobile', '+8801712345678', Locale::English);
    $this->travel(2)->minutes();
    $codes->send($this->website, 'mobile', '+8801712345678', Locale::English);

    // Both went, nothing could be taken yet: owed, one line each.
    $sms = SmsMessageRecord::query()->orderBy('id')->get();
    expect($this->sent)->toHaveCount(2)
        ->and($this->sent[0]->body)->toContain('Nasrin Fashion')
        ->and($sms->pluck('event')->unique()->all())->toBe(['storefront_customer_verification'])
        ->and($sms->pluck('charge_status')->all())->toBe(['pending', 'pending'])
        ->and(notifyBalance())->toBe('0.00');

    $shown = app(WebsiteNotificationSettings::class)->present($this->website);
    expect($shown['owed'])->toBe(['count' => 2, 'amount' => Money::fromDecimal('1.00', Currency::BDT)->jsonSerialize()])
        ->and($shown['history'])->toHaveCount(2)
        ->and($shown['history'][0]['kind'])->toBe('customer_code')
        ->and($shown['history'][0]['status'])->toBe('pending');

    // Money arrives: both are taken together, once, and the list says so.
    app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal('10.00', Currency::BDT), new PostingContext(source: 'test', description: 'Top-up'));
    app(CollectSmsCharges::class)->sweep();

    expect(notifyBalance())->toBe('9.00')
        ->and(LedgerEntry::query()->where('type', LedgerTransactionType::SmsChargeDebit->value)->distinct()->count('wallet_transaction_id'))->toBe(1)
        ->and(collect(app(WebsiteNotificationSettings::class)->present($this->website)['history'])->pluck('status')->all())->toBe(['paid', 'paid']);

    // With money in the wallet, the next code is paid for at once.
    $this->travel(2)->minutes();
    $codes->send($this->website, 'mobile', '+8801712345678', Locale::English);
    expect(SmsMessageRecord::query()->latest('id')->first()->charge_status)->toBe('collected')
        ->and(notifyBalance())->toBe('8.50');
});

it('charges the shop for a password-reset SMS from an older storefront too', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('0.50', Currency::BDT));
    websiteTestWallet($this->account, '5.00');

    Notification::route('sms', '+8801712345678')->notify(new StorefrontPasswordReset(
        channel: 'sms', shop: 'Nasrin Fashion', url: 'https://shop.test/reset', minutes: 60, name: null,
        language: Locale::English, requestId: (string) Str::uuid(),
        businessAccountId: $this->account->id, websiteId: $this->website->id,
    ));

    $sms = SmsMessageRecord::query()->sole();
    expect($sms->website_id)->toBe($this->website->id)
        ->and($sms->charge_status)->toBe('collected')
        ->and(notifyBalance())->toBe('4.50');
});

it('writes every email to a website\'s customer in the shop\'s name, never Banij\'s', function () {
    config(['app.name' => 'Banij']);
    websiteTestWallet($this->account, '100.00');

    notifyMoment('order_dispatched');
    $codes = app(CustomerVerificationCodes::class);
    $codes->send($this->website, 'email', 'ayesha@example.test', Locale::English);
    Notification::route('mail', 'ayesha@example.test')->notify(new StorefrontPasswordReset(
        channel: 'mail', shop: 'Nasrin Fashion', url: 'https://shop.test/reset', minutes: 60, name: null,
        language: Locale::English, requestId: (string) Str::uuid(),
    ));

    expect(sentMails())->toHaveCount(3);

    foreach (sentMails() as $mail) {
        $message = $mail->getOriginalMessage();
        expect($message->getFrom()[0]->getName())->toBe('Nasrin Fashion')
            ->and($message->getHtmlBody())->toContain('Nasrin Fashion')->not->toContain('Banij')
            ->and($message->getTextBody())->toContain('© '.date('Y').' Nasrin Fashion')->not->toContain('Banij');
    }
});

it('charges nothing for an SMS the provider refused', function () {
    $this->pricing->set($this->account->owner, Money::fromDecimal('0.50', Currency::BDT));
    websiteTestWallet($this->account, '10.00');
    $this->providerAnswer['ok'] = false;
    notifySms();

    notifyMoment('order_delivered');

    $sms = SmsMessageRecord::query()->sole();
    expect($sms->status)->toBe(SmsStatus::Failed)
        ->and($sms->charge_status)->toBeNull()
        ->and($sms->charge_amount)->toBeNull()
        ->and(notifyBalance())->toBe('10.00');
});

it('sends nothing for a moment the shop switched off, and charges nothing while the price is zero', function () {
    websiteTestWallet($this->account, '10.00');
    notifySms(true, ['order_delivered']);

    notifyMoment('order_dispatched');
    expect(SmsMessageRecord::query()->count())->toBe(0);

    notifyMoment('order_delivered');
    $sms = SmsMessageRecord::query()->sole();
    expect($sms->status)->toBe(SmsStatus::Sent)
        ->and($sms->charge_amount)->toBe('0.00')
        ->and($sms->charge_status)->toBeNull()
        ->and($sms->wallet_transaction_id)->toBeNull()
        ->and(notifyBalance())->toBe('10.00');
});

it('tells the customer when their order moves, through the order\'s own status change', function () {
    websiteTestWallet($this->account, '10.00');
    notifySms();

    // Paid: the move every online order makes once its money arrives.
    $this->order->moveTo(OrderStatus::Paid, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);

    $sms = SmsMessageRecord::query()->where('event', 'website_order_update')->sole();
    expect($sms->status)->toBe(SmsStatus::Sent)
        ->and($this->sent[0]->body)->toContain('payment received')
        ->and(sentMails())->toHaveCount(1)
        ->and(sentMails()[0]->getOriginalMessage()->getSubject())->toContain('Payment received');
});

it('lets the partner, and staff for them, choose the channels and moments', function () {
    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.notifications.update', $this->website->public_id), [
            'email' => ['enabled' => '1', 'events' => ['order_dispatched', 'nonsense']],
            'sms' => ['enabled' => '1', 'events' => ['order_delivered']],
        ])
        ->assertRedirect(route('websites.settings.edit', $this->website->public_id));

    expect($this->website->refresh()->notification_settings)->toBe([
        'email' => ['enabled' => true, 'events' => ['order_dispatched']],
        'sms' => ['enabled' => true, 'events' => ['order_delivered']],
    ]);

    $this->actingAs($this->account->owner)->get(route('websites.settings.edit', $this->website->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('customer_notifications.sms.enabled', true)
            ->where('customer_notifications.sms_price.amount', '0.00')
            ->where('customer_notifications.owed.count', 0));
});

it('lets staff set the SMS price and the SMTP server, keeps the password secret, and refuses a partner', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $saved = $this->actingAs($staff)->put(route('admin.sms.website-price.update'), ['price' => '0.45']);
    $saved->assertSessionHasNoErrors();
    expect($this->pricing->perSms()->toDecimal())->toBe('0.45');

    $this->actingAs($staff)->put(route('admin.sms.mail.update'), [
        'enabled' => '1', 'host' => 'smtp.mail.test', 'port' => 587, 'encryption' => 'tls',
        'username' => 'banij', 'password' => 'super-secret-password', 'from_address' => 'no-reply@banij.test', 'from_name' => 'Banij',
    ])->assertSessionHasNoErrors();

    $settings = app(MailSettings::class);
    expect($settings->summary())->toMatchArray(['enabled' => true, 'host' => 'smtp.mail.test', 'password_set' => true])
        ->and(json_encode($settings->summary()))->not->toContain('super-secret-password');

    $settings->apply();
    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.mail.test')
        ->and(config('mail.from.address'))->toBe('no-reply@banij.test');

    $this->actingAs($staff)->get(route('admin.sms.index'))
        ->assertInertia(fn ($page) => $page
            ->where('mail.host', 'smtp.mail.test')
            ->where('mail.password_set', true)
            ->missing('mail.password')
            ->where('website_sms_price.amount', '0.45'));

    $this->actingAs($this->account->owner)->put(route('admin.sms.website-price.update'), ['price' => '0.01'])->assertForbidden();
    expect($this->pricing->perSms()->toDecimal())->toBe('0.45');
});

it('lets the partner app switch notifications too', function () {
    $token = $this->account->owner->createToken('test')->plainTextToken;

    $this->withToken($token)
        ->putJson('/api/mobile/v1/websites/'.$this->website->public_id.'/notifications', [
            'email' => ['enabled' => false, 'events' => []],
            'sms' => ['enabled' => true, 'events' => ['order_dispatched', 'order_delivered']],
        ])
        ->assertOk()
        ->assertJsonPath('data.sms.enabled', true)
        ->assertJsonPath('data.sms.events', ['order_dispatched', 'order_delivered'])
        ->assertJsonPath('data.email.enabled', false);
});
