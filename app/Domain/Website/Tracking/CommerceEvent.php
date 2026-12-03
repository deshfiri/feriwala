<?php

namespace App\Domain\Website\Tracking;

/**
 * One e-commerce happening, named once, and what each platform officially
 * calls it.
 *
 * GA4 names follow Google's recommended e-commerce events; Meta's are its
 * standard events (custom ones only for order milestones, which Meta accepts as
 * custom events); TikTok's are its standard events. A null name means the
 * platform has no such event and nothing is sent to it.
 *
 * `purchase` is sent **once per order**: its event id is derived from the order,
 * so the storefront's browser tag and Banij's server event are deduplicated by
 * the platform, and a second attempt is the same row here.
 */
enum CommerceEvent: string
{
    case PageView = 'page_view';
    case ViewItemList = 'view_item_list';
    case SelectItem = 'select_item';
    case ViewItem = 'view_item';
    case Search = 'search';
    case AddToWishlist = 'add_to_wishlist';
    case AddToCart = 'add_to_cart';
    case RemoveFromCart = 'remove_from_cart';
    case ViewCart = 'view_cart';
    case BeginCheckout = 'begin_checkout';
    case AddShippingInfo = 'add_shipping_info';
    case AddPaymentInfo = 'add_payment_info';
    case PlaceOrder = 'place_order';
    case Purchase = 'purchase';
    case SignUp = 'sign_up';
    case Login = 'login';
    case Contact = 'contact';
    case GenerateLead = 'generate_lead';
    case Refund = 'refund';

    // Order milestones Banij reports from the order itself (server only).
    case OrderConfirmed = 'order_confirmed';
    case OrderDispatched = 'order_dispatched';
    case OrderDelivered = 'order_delivered';
    case OrderCancelled = 'order_cancelled';
    case OrderReturned = 'order_returned';
    case OrderProgress = 'order_progress';

    /** The event's name on a platform, or null when it has none. */
    public function nameOn(TrackingPlatform $platform): ?string
    {
        return match ($platform) {
            TrackingPlatform::Google => $this->value,
            TrackingPlatform::Meta => match ($this) {
                self::PageView => 'PageView',
                self::ViewItem => 'ViewContent',
                self::Search => 'Search',
                self::AddToWishlist => 'AddToWishlist',
                self::AddToCart => 'AddToCart',
                self::BeginCheckout => 'InitiateCheckout',
                self::AddPaymentInfo => 'AddPaymentInfo',
                self::Purchase => 'Purchase',
                self::SignUp => 'CompleteRegistration',
                self::Contact => 'Contact',
                self::GenerateLead => 'Lead',
                self::OrderConfirmed => 'OrderConfirmed',
                self::OrderDispatched => 'OrderDispatched',
                self::OrderDelivered => 'OrderDelivered',
                self::OrderCancelled => 'OrderCancelled',
                self::OrderReturned => 'OrderReturned',
                self::Refund => 'OrderRefunded',
                default => null,
            },
            TrackingPlatform::TikTok => match ($this) {
                self::PageView => 'Pageview',
                self::ViewItem => 'ViewContent',
                self::Search => 'Search',
                self::AddToWishlist => 'AddToWishlist',
                self::AddToCart => 'AddToCart',
                self::BeginCheckout => 'InitiateCheckout',
                self::AddPaymentInfo => 'AddPaymentInfo',
                // Renamed by TikTok in 2025 (CompletePayment, SubmitForm); its
                // ClickButton and PlaceAnOrder are deprecated and not used.
                self::Purchase => 'Purchase',
                self::SignUp => 'CompleteRegistration',
                self::Contact => 'Contact',
                self::GenerateLead => 'Lead',
                default => null,
            },
        };
    }

    /**
     * Whether a storefront may report this event for Banij to send server-side.
     * Order milestones and refunds come from the order itself, never a browser;
     * a page view is the browser tag's alone.
     */
    public function relayable(): bool
    {
        return in_array($this, [
            self::ViewItem, self::Search, self::AddToWishlist, self::AddToCart, self::BeginCheckout,
            self::AddPaymentInfo, self::SignUp, self::Contact, self::GenerateLead,
        ], true);
    }

    /** Whether this event carries products, a value and a currency. */
    public function carriesItems(): bool
    {
        return in_array($this, [
            self::ViewItemList, self::SelectItem, self::ViewItem, self::AddToWishlist, self::AddToCart,
            self::RemoveFromCart, self::ViewCart, self::BeginCheckout, self::AddShippingInfo,
            self::AddPaymentInfo, self::PlaceOrder, self::Purchase, self::Refund,
            self::OrderConfirmed, self::OrderDispatched, self::OrderDelivered, self::OrderCancelled, self::OrderReturned,
        ], true);
    }
}
