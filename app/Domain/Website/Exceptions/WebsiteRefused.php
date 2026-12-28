<?php

namespace App\Domain\Website\Exceptions;

use App\Domain\Website\Data\WebsitePricingTerms;
use App\Support\Money\Money;
use RuntimeException;

/**
 * A website step the rules do not allow, refused before anything is kept (§16).
 *
 * Each refusal says what to do about it, in the reader's language, and names
 * the field it belongs to so a form can put it where the person is looking.
 */
class WebsiteRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    /** The package does not include a dedicated website (§8.1, §16). */
    public static function notEntitled(): self
    {
        return new self(__('website.refused.not_entitled'), 'package');
    }

    /**
     * The domain and hosting period of the package's website has run out, so
     * it entitles nothing new until a renewal opens the next one (§16.2).
     */
    public static function entitlementExpired(): self
    {
        return new self(__('website.refused.entitlement_expired'), 'package');
    }

    /** The package's website limit is already used up (§8.1). */
    public static function limitReached(int $limit): self
    {
        return new self(__('website.refused.limit_reached', ['limit' => $limit]), 'package');
    }

    /** Somebody else's storefront already answers on this address. */
    public static function subdomainTaken(): self
    {
        return new self(__('website.refused.subdomain_taken'), 'subdomain');
    }

    /** The store already has a live connection: rotate its token instead. */
    public static function alreadyConnected(): self
    {
        return new self(__('website.refused.already_connected'), 'address');
    }

    /** There is no live store connection to rotate or end. */
    public static function notConnected(): self
    {
        return new self(__('website.refused.not_connected'), 'address');
    }

    /** The address is neither a domain nor a local address. */
    /** A website with no domain yet has no address to send anything to (D125). */
    public static function noAddress(): self
    {
        return new self(__('website.refused.no_address'), 'website');
    }

    public static function addressInvalid(): self
    {
        return new self(__('website.refused.address_invalid'), 'address');
    }

    public static function domainTaken(): self
    {
        return new self(__('website.refused.domain_taken'), 'domain');
    }

    /** No verification token has been issued for this domain yet (D30 §3). */
    public static function domainVerificationNotIssued(): self
    {
        return new self(__('website.refused.domain_verification_not_issued'), 'domain');
    }

    /** Another website has already proven this name (D30 §3). */
    public static function domainHeldElsewhere(): self
    {
        return new self(__('website.refused.domain_held_elsewhere'), 'domain');
    }

    /** Only a verified or suspended domain can be put on the storefront. */
    public static function domainNotVerified(): self
    {
        return new self(__('website.refused.domain_not_verified'), 'domain');
    }

    /** The domain's registration is not running, so it cannot serve. */
    public static function domainNotRegistered(): self
    {
        return new self(__('website.refused.domain_not_registered'), 'domain');
    }

    /** Only an active domain can be suspended. */
    public static function domainNotActive(): self
    {
        return new self(__('website.refused.domain_not_active'), 'domain');
    }

    /** The wallet does not hold enough to pay this charge (§24). */
    public static function insufficientBalance(): self
    {
        return new self(__('website.refused.insufficient_balance'), 'wallet');
    }

    /** The charge has already been settled, waived or cancelled. */
    public static function chargeNotOutstanding(): self
    {
        return new self(__('website.refused.charge_not_outstanding'), 'charge');
    }

    /** The website is not in a state this move is allowed from (§16.4). */
    /**
     * An outstanding KYC re-verification blocks new publishing (§7.4).
     *
     * Only *new* publishing. Products already on the storefront stay up —
     * unpublishing an account's live catalogue because we asked it a question
     * would take down a shop over a document.
     */
    public static function kycReverificationOutstanding(string $message): self
    {
        return new self($message, 'kyc');
    }

    public static function statusDoesNotAllow(): self
    {
        return new self(__('website.refused.status_does_not_allow'), 'status');
    }

    /** A closed website is finished with, and nothing reopens it. */
    public static function closed(): self
    {
        return new self(__('website.refused.closed'), 'status');
    }

    /** Somebody else is already working on this website; trying again works. */
    public static function busy(): self
    {
        return new self(__('website.refused.busy'), 'website');
    }

    /** Not a picture a browser renders without a plugin (§16.3, P5-12). */
    public static function imageTypeNotAccepted(): self
    {
        return new self(__('website.refused.image_type'), 'image');
    }

    public static function imageTooLarge(): self
    {
        return new self(__('website.refused.image_too_large'), 'image');
    }

    /** The home page slider holds a fixed number of pictures. */
    public static function tooManySlides(int $limit): self
    {
        return new self(__('website.refused.too_many_slides', ['limit' => $limit]), 'image');
    }

    /** This shop already has a coupon with that code. */
    public static function couponCodeTaken(): self
    {
        return new self(__('website.refused.coupon_code_taken'), 'code');
    }

    /** The slides to arrange are not exactly this shop's slides. */
    public static function slidesMismatch(): self
    {
        return new self(__('website.refused.slides_mismatch'), 'slides');
    }

    /** A closed storefront is not edited; it is finished with. */
    public static function notEditable(): self
    {
        return new self(__('website.refused.not_editable'), 'website');
    }

    /** The account may not sell this product on this channel (§12, §15). */
    public static function productNotEligible(): self
    {
        return new self(__('website.refused.product_not_eligible'), 'product');
    }

    /** A website sells what the account has bought: a paid wholesale order first. */
    public static function productNotPurchased(): self
    {
        return new self(__('website.refused.product_not_purchased'), 'product');
    }

    /** Choosing the same product twice is the same choice. */
    public static function nothingToSell(): self
    {
        return new self(__('website.refused.nothing_to_sell'), 'product');
    }

    public static function smsVerificationRequiredByPlatform(): self
    {
        return new self(__('website.refused.sms_verification_required_by_platform'), 'sms_verification_enabled');
    }

    public static function smsVerificationDisabledByPlatform(): self
    {
        return new self(__('website.refused.sms_verification_disabled_by_platform'), 'sms_verification_enabled');
    }

    public static function bannerLinkInvalid(): self
    {
        return new self(__('website.refused.banner_link_invalid'), 'banner_link_url');
    }

    public static function alreadySelected(): self
    {
        return new self(__('website.refused.already_selected'), 'product');
    }

    /** Nothing goes on sale at a price nobody set (§15.1). */
    public static function priceRequired(): self
    {
        return new self(__('website.refused.price_required'), 'price');
    }

    /** The package's published-product limit is used up (§8.1). */
    public static function publishLimitReached(int $limit): self
    {
        return new self(__('website.refused.publish_limit', ['limit' => $limit]), 'product');
    }

    /**
     * The price is outside what the administrator allows (§15.1).
     *
     * The reason names which bound was crossed, and the message carries the
     * bound itself: "too low" without the floor is not something a partner can
     * act on.
     */
    public static function priceRefused(string $reason, WebsitePricingTerms $terms): self
    {
        return new self(__('website.refused.price.'.$reason, [
            'minimum' => $terms->minimum?->toDecimal() ?? '—',
            'maximum' => $terms->maximum?->toDecimal() ?? '—',
            'ceiling' => $terms->marginCeiling()?->toDecimal() ?? '—',
        ]), 'price');
    }

    /** A promotion that is not a reduction is a price rise wearing a badge. */
    public static function promotionNotAReduction(): self
    {
        return new self(__('website.refused.promotion_not_a_reduction'), 'promotional_price');
    }

    /** The discount is more than the partner's profit on the product (D144). */
    public static function promotionBelowWholesale(Money $wholesale): self
    {
        return new self(__('website.refused.promotion_below_wholesale', ['wholesale' => $wholesale->format()]), 'promotional_price');
    }

    /** The administrator holds this setting for this product (§15.1). */
    public static function promotionWindowOutOfOrder(): self
    {
        return new self(__('website.refused.promotion_window_out_of_order'), 'promotion_ends_at');
    }

    public static function promotionWindowNeedsAPromotion(): self
    {
        return new self(__('website.refused.promotion_window_needs_a_promotion'), 'promotion_starts_at');
    }

    public static function fieldLocked(string $field): self
    {
        return new self(__('website.refused.field_locked', [
            'field' => __('website.fields.'.$field),
        ]), $field);
    }

    /**
     * A webhook must go to a public HTTPS address (contract §3.3, §7.2).
     *
     * @param  'scheme'|'credentials'|'port'|'local'|'unresolved'|'private'|null  $reason  which rule the address broke, so the operator is told what to change
     */
    public static function webhookAddressRefused(?string $reason = null): self
    {
        $key = $reason === null ? 'webhook_address' : 'webhook_address_'.$reason;

        return new self(__('website.refused.'.$key), 'url');
    }

    /** A delivery that is not in the failed queue has nothing to retry. */
    public static function nothingToRetry(): self
    {
        return new self(__('website.refused.nothing_to_retry'), 'delivery');
    }

    /** A revoked credential is finished with; issue a new one. */
    public static function credentialRevoked(): self
    {
        return new self(__('website.refused.credential_revoked'), 'credential');
    }
}
