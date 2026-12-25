<?php

namespace App\Domain\Notification\Enums;

/**
 * Every business event the platform sends a text message for (§30).
 *
 * The admin SMS screen lists these, one switch each. A value here is the same
 * string the sender stamps on its `SmsMessage::$event`, so the switch and the
 * message agree without a lookup table between them. A guard test fails when
 * code sends an SMS under an event that is not listed here, so a new message
 * cannot slip in without its switch.
 *
 * **One-time codes can be switched off too, with a warning** — an
 * administrator's explicit choice. A verification or confirmation code is the
 * only way someone finishes signing up or confirms a cash order, so switching
 * one off stops that flow rather than sparing anybody a message. The screen
 * says so and asks before doing it, and the change is audited.
 */
enum SmsEvent: string
{
    case AccountActivated = 'account.activated';
    case PaymentReceived = 'payment.received';
    case WalletBalanceLow = 'wallet.balance_low';
    case KycDeadlineMissed = 'kyc_deadline_missed';
    case MobileVerification = 'mobile_verification';
    case SupplierMobileVerification = 'supplier_mobile_verification';
    case CodConfirmation = 'cod_confirmation';
    case StorefrontPasswordReset = 'storefront_password_reset';

    /** A website's customer proving their number with a code — charged to the shop owner (D53). */
    case StorefrontCustomerVerification = 'storefront_customer_verification';

    /** A website telling its customer where their order stands — charged to the shop owner (D42). */
    case WebsiteOrderUpdate = 'website_order_update';

    /** A website's customer sent the link to pay an order the partner took for them (D68) — charged to the shop owner. */
    case WebsitePaymentLink = 'website_payment_link';

    /** A shopper who left a website's checkout without ordering (D99) — charged to the shop owner. */
    case UnfinishedOrderReminder = 'unfinished_order_reminder';

    /** A notification Banij sends its partners from Admin → Notifications → Partner Notifications. */
    case PartnerAnnouncement = 'partner_announcement';

    /** A notification Banij sends its vendors from Admin → Notifications → Vendor Notifications. */
    case VendorAnnouncement = 'vendor_announcement';

    /** A partner's support ticket was answered or changed — only while switched on under Admin → Support → Settings. */
    case SupportTicketUpdate = 'support_ticket_update';

    /** A vendor was given a new order line to supply (D131). */
    case SupplierOrderAllocated = 'supplier_order_allocated';

    /**
     * Whether this event carries a one-time code somebody has to type in —
     * switching it off blocks the flow that waits for the code.
     */
    public function isOneTimeCode(): bool
    {
        return match ($this) {
            self::MobileVerification,
            self::SupplierMobileVerification,
            self::CodConfirmation,
            self::StorefrontCustomerVerification => true,
            default => false,
        };
    }

    /**
     * The event's name and what triggers it, in the reader's language.
     *
     * The value contains dots, so the lang array is fetched whole and indexed
     * rather than pathed into — `__('sms.events.account.activated')` would be
     * read as nested keys and silently come back as the key itself.
     *
     * @return array{title: string, description: string}
     */
    public function describe(): array
    {
        /** @var array<string, array{title: string, description: string}> $lines */
        $lines = (array) __('sms.events');

        return $lines[$this->value] ?? ['title' => $this->value, 'description' => ''];
    }
}
