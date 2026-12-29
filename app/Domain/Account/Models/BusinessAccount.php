<?php

namespace App\Domain\Account\Models;

use App\Concerns\HasPartnerNumber;
use App\Concerns\HasPublicId;
use App\Concerns\HasSlug;
use App\Concerns\HasStateMachine;
use App\Concerns\ReopensWhenClosed;
use App\Concerns\SuspendsForAPeriod;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Referral\Models\AccountReferral;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\BusinessAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A commercial Banij workspace (§5, D1).
 *
 * The **business**, as distinct from the people who log into it. Everything
 * commercial hangs here — the activation funnel, KYC, packages, payments,
 * wallet, orders, websites — and the account's {@see AccountStatus} governs
 * whether the business may trade.
 *
 * It governs nothing about administration. A Banij staff member reviewing a
 * KYC queue needs no business account at all, and an invited staff member works
 * inside their owner's account without ever having their own. Both were
 * impossible while the commercial funnel lived on `users`: staff had to complete
 * KYC and pay an activation fee to open the admin panel.
 *
 * **One owner, one account.** D1 rules out conversion between account kinds and
 * rules out a user holding several; the database enforces both — `owner_id` is
 * unique, and a user appears at most once across all memberships.
 *
 * The UI calls this simply "Account". The class does not, because `Account`
 * alone reads as "the thing I log into" — which is precisely the confusion this
 * model exists to end.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $partner_number
 * @property string $name
 * @property string $slug
 * @property int $owner_id
 * @property AccountStatus $status
 * @property AccountType $account_type
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $approval_pending_at
 * @property string|null $activation_hold_reason
 * @property CarbonImmutable|null $activation_held_at
 * @property int|null $activation_held_by
 * @property CarbonImmutable|null $activation_payment_waived_at
 * @property int|null $activation_payment_waived_by
 * @property string|null $activation_payment_waiver_reason
 * @property string|null $withdrawal_minimum_override
 * @property string|null $withdrawal_maximum_override
 * @property CarbonImmutable|null $personal_details_completed_at onboarding step 5 done (D39)
 * @property CarbonImmutable|null $business_setup_completed_at onboarding step 6 done (D39)
 * @property CarbonImmutable|null $application_submitted_at the partner's "Submit application" (D39)
 * @property string|null $business_mobile E.164; null means the owner's own
 * @property CarbonImmutable|null $business_mobile_verified_at when its own mobile was proved by code (D113)
 * @property CarbonImmutable|null $business_email_verified_at when its own email was proved by link (D113)
 * @property string|null $business_email null means the owner's own
 * @property string|null $preferred_domain_name e.g. `rahim-traders`; checked and bought by staff by hand (D9)
 * @property string|null $preferred_domain_extension e.g. `.shop`
 * @property list<string>|null $correction_sections what a reviewer asked to be corrected, until resubmitted
 * @property array<string, string|null>|null $correction_fields the exact fields to fix, each with its note (D117)
 * @property string|null $correction_feedback what the partner is told about it
 * @property string|null $preferred_domain_check_result `available`|`unavailable`, staff's manual registrar check
 * @property CarbonImmutable|null $preferred_domain_checked_at
 * @property int|null $preferred_domain_checked_by
 * @property string|null $preferred_domain_check_note
 * @property string|null $kyc_selfie_mode no longer read: a KYC batch decides whether its rounds ask for a selfie
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $owner
 * @property-read Collection<int, User> $members
 * @property-read Collection<int, AccountMembership> $memberships
 * @property-read Collection<int, BusinessAccountStatusChange> $statusHistory
 * @property-read AccountReferral|null $referral
 * @property-read Collection<int, AccountReferral> $directReferrals
 */
#[Fillable(['name', 'slug', 'owner_id', 'status', 'account_type'])]
class BusinessAccount extends Model
{
    /** @use HasFactory<BusinessAccountFactory> */
    use HasFactory, HasPartnerNumber, HasStateMachine, ReopensWhenClosed, SoftDeletes, SuspendsForAPeriod;

    /*
     * Both traits offer a route key. The public id wins: it is opaque, stable,
     * and cannot be guessed from a business name, whereas a slug changes when
     * the account is renamed and would break links behind it. The slug is kept
     * for display and for the account's own storefront-facing paths (§34.2).
     */
    use HasPublicId, HasSlug {
        HasPublicId::getRouteKeyName insteadof HasSlug;
        HasSlug::getRouteKeyName as slugRouteKeyName;
    }

    /**
     * Laravel guesses `Database\Factories\Domain\Account\Models\...` from the
     * model's namespace. Domain models live deeper than the convention expects,
     * so the binding is stated rather than guessed.
     */
    protected static function newFactory(): BusinessAccountFactory
    {
        return BusinessAccountFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AccountStatus::class,
            'account_type' => AccountType::class,
            'activated_at' => 'immutable_datetime',
            'approval_pending_at' => 'immutable_datetime',
            'activation_held_at' => 'immutable_datetime',
            'activation_payment_waived_at' => 'immutable_datetime',
            'personal_details_completed_at' => 'immutable_datetime',
            'business_setup_completed_at' => 'immutable_datetime',
            'business_mobile_verified_at' => 'immutable_datetime',
            'business_email_verified_at' => 'immutable_datetime',
            'application_submitted_at' => 'immutable_datetime',
            'correction_sections' => 'array',
            'correction_fields' => 'array',
            'preferred_domain_checked_at' => 'immutable_datetime',
        ];
    }

    /** Whether the partner has submitted their application for review (D39). */
    public function hasSubmittedApplication(): bool
    {
        return $this->application_submitted_at !== null;
    }

    /** The preferred domain as one address, e.g. `rahim-traders.shop`, or null. */
    public function preferredDomain(): ?string
    {
        return $this->preferred_domain_name === null || $this->preferred_domain_extension === null
            ? null
            : $this->preferred_domain_name.$this->preferred_domain_extension;
    }

    /**
     * Mirrors the column default so a model that has not been read back still
     * has a status — the access gates ask for it on every request.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => AccountStatus::Registered->value,
        'account_type' => AccountType::Conditional->value,
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Everyone who may work inside this account — the owner included.
     *
     * @return BelongsToMany<User, $this, AccountMembership, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'business_account_members', 'business_account_id', 'user_id')
            ->using(AccountMembership::class)
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<AccountMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(AccountMembership::class);
    }

    /**
     * Features staff stopped for this account, open and ended (D137).
     *
     * @return HasMany<FeatureRestriction, $this>
     */
    public function featureRestrictions(): HasMany
    {
        return $this->hasMany(FeatureRestriction::class);
    }

    /**
     * @return HasMany<BusinessAccountStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        // `id` breaks the tie: a single decision can write two changes in the
        // same second, and ordering on the timestamp alone leaves their order
        // undefined.
        return $this->hasMany(BusinessAccountStatusChange::class)
            ->latest('created_at')
            ->latest('id');
    }

    /**
     * The account's live subscription.
     *
     * Read entitlements through {@see Entitlements} rather
     * than from here — a raw relation tempts callers into their own feature
     * checks, which is how limits drift apart across the codebase.
     *
     * @return BelongsTo<UserPackage, $this>
     */
    public function currentPackage(): BelongsTo
    {
        return $this->belongsTo(UserPackage::class, 'current_user_package_id');
    }

    /**
     * @return HasMany<UserPackage, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(UserPackage::class);
    }

    /**
     * Forget the subscription {@see Entitlements::activePackage()} remembered
     * before reloading. It is kept as a relation with no method behind it, so
     * Eloquent's reload of loaded relations would fail on it, and a refreshed
     * account must read its subscription afresh anyway.
     *
     * @param  Builder<static>  $query
     * @return $this
     */
    protected function refreshUsingQuery(Builder $query)
    {
        $this->unsetRelation('resolvedActivePackage');

        return parent::refreshUsingQuery($query);
    }

    /**
     * @return HasMany<KycSubmission, $this>
     */
    public function kycSubmissions(): HasMany
    {
        return $this->hasMany(KycSubmission::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Staff other than the owner. What a package's staff limit counts (§8.1).
     *
     * @return BelongsToMany<User, $this, AccountMembership, 'pivot'>
     */
    public function staff(): BelongsToMany
    {
        return $this->members()->wherePivot('role', '!=', AccountRole::Owner->value);
    }

    /**
     * This account's direct referrer, if it has one (D24).
     *
     * @return HasOne<AccountReferral, $this>
     */
    public function referral(): HasOne
    {
        return $this->hasOne(AccountReferral::class, 'referred_account_id');
    }

    /**
     * The accounts this one referred directly — never further down (D24).
     *
     * @return HasMany<AccountReferral, $this>
     */
    public function directReferrals(): HasMany
    {
        return $this->hasMany(AccountReferral::class, 'referrer_account_id');
    }

    /** Closed by staff (D18, D148): every service to it stops until they reopen it. */
    public function isClosed(): bool
    {
        return $this->status === AccountStatus::Closed;
    }

    public function isActivated(): bool
    {
        return $this->status->isActivated();
    }

    /**
     * Whether this account funds a wholesale order's product cost upfront
     * (Conditional) or only after delivery, from the collected COD amount
     * (Non-Conditional).
     */
    public function isNonConditional(): bool
    {
        return $this->account_type === AccountType::NonConditional;
    }

    /**
     * The member of staff who held this account's activation, if it is held
     * (D27).
     *
     * @return BelongsTo<User, $this>
     */
    public function activationHeldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activation_held_by');
    }

    /**
     * Whether a member of staff has deliberately taken this account off the
     * automatic activation path (D27).
     *
     * Stops only the automatic route. A reviewer with the authority can still
     * activate a held account by hand, which is the point of holding it.
     */
    /**
     * Whether an administrator waived the activation payment by recorded
     * decision, rather than the account paying it.
     */
    public function activationPaymentIsWaived(): bool
    {
        return $this->activation_payment_waived_at !== null;
    }

    public function activationIsHeld(): bool
    {
        return $this->activation_held_at !== null;
    }

    public function canTransact(): bool
    {
        return $this->status->canTransact();
    }

    /**
     * Whether this account is one person working alone.
     *
     * D1 requires the staff concept to be entirely invisible to such an account
     * — no switcher, no members list, no "team" anywhere.
     */
    public function isSolo(): bool
    {
        return $this->memberships()->count() <= 1;
    }

    /**
     * The business's own logo, if it set one.
     *
     * @return BelongsTo<StoredFile, $this>
     */
    public function logoFile(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'logo_stored_file_id');
    }

    /**
     * The address of the business's logo, or null to show the plain mark.
     */
    public function logoUrl(): ?string
    {
        if ($this->logo_stored_file_id === null) {
            return null;
        }

        $file = $this->logoFile;

        return $file === null ? null : app(ManagedStorage::class)->url($file);
    }
}
