<?php

namespace App\Domain\Website\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\ManualSalesChannel;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteTheme;
use App\Domain\Website\LocalAddress;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\WebsiteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One dedicated partner storefront (§16, P5-8).
 *
 * Owned by exactly one business account, which is what makes it the tenancy
 * boundary the API contract relies on (D11 §3.5): a credential belongs to a
 * website, a website belongs to an account, and there is no third way to reach
 * either. The owning account cannot be changed — the database refuses it.
 *
 * Status moves only through `transitionTo()` along {@see WebsiteStatus}, and
 * every move writes its history row.
 *
 * @property int $id
 * @property string $public_id
 * @property int $business_account_id
 * @property int|null $user_package_id
 * @property string $name
 * @property string $slug
 * @property string $subdomain
 * @property string|null $domain
 * @property WebsiteStatus $status
 * @property string $currency_code
 * @property Money $setup_fee
 * @property Money $domain_fee
 * @property Money $hosting_fee
 * @property Money $required_deposit
 * @property Money $minimum_balance
 * @property string|null $tagline
 * @property string|null $about
 * @property string|null $logo_path
 * @property string|null $banner_path
 * @property string|null $banner_link_url
 * @property bool $sms_verification_enabled
 * @property bool $store_auto_update whether new storefront versions are installed once released (D51)
 * @property bool $keeps_unfinished_orders
 * @property bool $reminds_unfinished_orders
 * @property bool $lists_whole_catalogue legacy: the retired whole-catalogue listing's switch. Unused by the application
 *                                       and always false after 2026_11_19_100000_retire_whole_catalogue_listing;
 *                                       kept for one deployment for migration/history compatibility, to be dropped by a later cleanup migration
 * @property bool $is_manual_channel not a website: the sales channel a Partner's manual orders go through, under the
 *                                   business's own name, when it has no storefront (D144, {@see ManualSalesChannel})
 * @property string $primary_color
 * @property string $secondary_color
 * @property WebsiteTheme $theme
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string|null $contact_address
 * @property array<string, string>|null $social_links network => address
 * @property string|null $favicon_path
 * @property array<string, mixed>|null $tracking_options purchase trigger, consent mode, milestone reporting
 * @property array<string, mixed> $payment_config
 * @property array<string, mixed>|null $notification_settings what the shop tells its customers, by email and SMS (D42)
 * @property array<string, mixed> $shipping_config
 * @property CarbonImmutable|null $api_connected_at
 * @property CarbonImmutable|null $webhook_connected_at
 * @property CarbonImmutable|null $last_api_seen_at the store's last call the API answered
 * @property CarbonImmutable|null $last_delivery_at the last update the store took
 * @property string|null $connection_problem what is wrong with its webhook, in one word (WebsiteConnectionProblem)
 * @property CarbonImmutable|null $connection_problem_since
 * @property string|null $connection_problem_detail what the store answered, or where it moved to
 * @property CarbonImmutable|null $last_synced_at
 * @property WebsiteConnectionHealth $connection_health
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $grace_ends_at
 * @property CarbonImmutable|null $suspended_at
 * @property string|null $suspension_reason
 * @property string|null $maintenance_message
 * @property CarbonImmutable|null $closed_at
 * @property int|null $replaces_website_id the closed website this one took the place of
 * @property int|null $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read BusinessAccount $businessAccount
 * @property-read UserPackage|null $userPackage
 * @property-read User|null $createdBy
 * @property-read Collection<int, WebsiteStatusChange> $statusHistory
 * @property-read Collection<int, WebsiteDomain> $domains
 * @property-read Collection<int, WebsiteSlide> $slides
 * @property-read Collection<int, WebsiteCoupon> $coupons
 * @property-read Collection<int, WebsiteHosting> $hostings
 * @property-read Collection<int, WebsiteCharge> $charges
 */
class Website extends Model
{
    /** @use HasFactory<WebsiteFactory> */
    use HasFactory, HasPublicId, HasStateMachine, RecordsStatusHistory;

    /** Keeps the manual sales channel out of every list, count and lookup of websites. */
    public const string WITHOUT_MANUAL_CHANNEL = 'without_manual_channel';

    protected $guarded = [];

    /**
     * The manual sales channel (D144) is no website: it has no address, no
     * products and no charges, so every query about websites leaves it out
     * unless it says otherwise ({@see scopeWithManualChannel()}). Only what
     * starts from an order may need it.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(
            self::WITHOUT_MANUAL_CHANNEL,
            fn (Builder $query) => $query->where($query->qualifyColumn('is_manual_channel'), false),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebsiteStatus::class,
            'theme' => WebsiteTheme::class,
            'connection_health' => WebsiteConnectionHealth::class,
            'setup_fee' => MoneyCast::class,
            'domain_fee' => MoneyCast::class,
            'hosting_fee' => MoneyCast::class,
            'required_deposit' => MoneyCast::class,
            'minimum_balance' => MoneyCast::class,
            'sms_verification_enabled' => 'boolean',
            'store_auto_update' => 'boolean',
            'keeps_unfinished_orders' => 'boolean',
            'reminds_unfinished_orders' => 'boolean',
            'lists_whole_catalogue' => 'boolean',
            'is_manual_channel' => 'boolean',
            'social_links' => 'array',
            'tracking_options' => 'array',
            'payment_config' => 'array',
            'notification_settings' => 'array',
            'shipping_config' => 'array',
            'api_connected_at' => 'immutable_datetime',
            'webhook_connected_at' => 'immutable_datetime',
            'last_api_seen_at' => 'immutable_datetime',
            'last_delivery_at' => 'immutable_datetime',
            'connection_problem_since' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'grace_ends_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return BelongsTo<UserPackage, $this>
     */
    public function userPackage(): BelongsTo
    {
        return $this->belongsTo(UserPackage::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<WebsiteStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(WebsiteStatusChange::class)->orderBy('id');
    }

    /**
     * @return HasMany<WebsiteTrackingIntegration, $this>
     */
    public function trackingIntegrations(): HasMany
    {
        return $this->hasMany(WebsiteTrackingIntegration::class);
    }

    /**
     * @return HasMany<WebsiteContactMessage, $this>
     */
    public function contactMessages(): HasMany
    {
        return $this->hasMany(WebsiteContactMessage::class);
    }

    /**
     * The home page slider's pictures, in any order (see WebsiteSlide::scopeArranged).
     *
     * @return HasMany<WebsiteSlide, $this>
     */
    public function slides(): HasMany
    {
        return $this->hasMany(WebsiteSlide::class);
    }

    /**
     * How the partner arranged the home page's sections (D52).
     *
     * @return HasMany<WebsiteHomeSection, $this>
     */
    public function homeSections(): HasMany
    {
        return $this->hasMany(WebsiteHomeSection::class);
    }

    /**
     * The labels the partner can put on products, in their order (D52).
     *
     * @return HasMany<WebsiteLabel, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(WebsiteLabel::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The coupons the partner made for this website (D44).
     *
     * @return HasMany<WebsiteCoupon, $this>
     */
    public function coupons(): HasMany
    {
        return $this->hasMany(WebsiteCoupon::class);
    }

    /**
     * @return HasMany<WebsiteDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(WebsiteDomain::class);
    }

    /**
     * @return HasMany<WebsiteHosting, $this>
     */
    public function hostings(): HasMany
    {
        return $this->hasMany(WebsiteHosting::class);
    }

    /**
     * @return HasMany<WebsiteCharge, $this>
     */
    public function charges(): HasMany
    {
        return $this->hasMany(WebsiteCharge::class);
    }

    /**
     * Domain models live deeper than the factory naming convention expects, so
     * the binding is stated rather than guessed.
     */
    protected static function newFactory(): WebsiteFactory
    {
        return WebsiteFactory::new();
    }

    /**
     * When its store was last heard from, either way: the last call the API
     * answered, or the last update it took. Either is proof it is connected.
     */
    public function lastHeardFrom(): ?CarbonImmutable
    {
        return collect([$this->last_api_seen_at, $this->last_delivery_at])->filter()->max();
    }

    /**
     * The address customers reach this storefront at.
     *
     * Its own domain, which Banij sets up, and nothing until then: there is no
     * Banij-provided fallback address any more (D125). The `subdomain` column
     * stays as the website's unique internal label, never an address.
     */
    public function host(): ?string
    {
        return $this->domain;
    }

    /**
     * The address customers type, with its scheme: https, or the plain-http
     * origin of a local address a developer set.
     */
    public function origin(): ?string
    {
        return LocalAddress::originOf($this) ?? ($this->domain === null ? null : 'https://'.$this->domain);
    }

    /**
     * Whether the storefront is being served right now.
     */
    public function isLive(): bool
    {
        return $this->status->isLive();
    }

    /**
     * Whether changes are pushed out to it: its status takes them, and the
     * partner's account is not closed (D148).
     */
    public function acceptsSync(): bool
    {
        return $this->status->acceptsSync() && ! $this->businessAccount->isClosed();
    }

    /**
     * Websites of partners whose account is not closed (D148). What works on
     * websites by itself leaves the others as they are until it is reopened.
     *
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function scopeOfOpenAccounts(Builder $query): Builder
    {
        return $query->whereNotIn('business_account_id', BusinessAccount::query()
            ->withTrashed()
            ->where('status', AccountStatus::Closed->value)
            ->select('id'));
    }

    /**
     * Websites belonging to one account.
     *
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function scopeForAccount(Builder $query, BusinessAccount $account): Builder
    {
        return $query->where('business_account_id', $account->id);
    }

    /**
     * Websites and the manual sales channel both: for reading the store an
     * order was taken through, whichever it was (D144).
     *
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function scopeWithManualChannel(Builder $query): Builder
    {
        return $query->withoutGlobalScope(self::WITHOUT_MANUAL_CHANNEL);
    }

    /**
     * Websites that are not finished with.
     *
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', WebsiteStatus::Closed->value);
    }

    /**
     * Whether an account has a website that is not closed, asked once per
     * request: the menu and the dashboard both need it.
     */
    public static function accountHasOpen(int $accountId): bool
    {
        return once(fn (): bool => self::query()->where('business_account_id', $accountId)->open()->exists());
    }
}
