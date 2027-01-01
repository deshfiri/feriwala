<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Concerns\ReopensWhenClosed;
use App\Concerns\SuspendsForAPeriod;
use App\Domain\Account\BusinessIds\BusinessIds;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Notifications\SupplierResetPassword;
use App\Domain\Supplier\Notifications\SupplierVerifyEmail;
use App\Models\User;
use App\Support\References\BusinessId;
use App\Support\References\ReferencePrefix;
use App\Support\References\VendorNumber;
use Carbon\CarbonImmutable;
use Database\Factories\SupplierFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use RuntimeException;

/**
 * A Supplier: a wholly separate account domain from Client/Partner (D25,
 * P13-1).
 *
 * Authenticated through its own guard (`config/auth.php` `supplier`), never
 * through `web`. This is **not** a role, a capability, or a status reachable
 * from `App\Models\User` or `BusinessAccount` — a person who is both a
 * business owner and runs a supplying business holds two entirely separate
 * logins, exactly as two unrelated people would.
 *
 * `reviewed_by`/decisions reference `App\Models\User` because that is the one
 * place a Supplier row legitimately points at the Client/Partner/staff
 * identity table: the **staff member** who decided, never the Supplier's own
 * identity.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property string $email
 * @property CarbonImmutable|null $email_verified_at
 * @property string $mobile
 * @property CarbonImmutable|null $mobile_verified_at
 * @property string $password
 * @property SupplierStatus $status
 * @property string $business_name
 * @property string $contact_person_name
 * @property string $business_address
 * @property string|null $trade_licence_number
 * @property string|null $tax_identification_number
 * @property string $country_code
 * @property string|null $business_type
 * @property string|null $business_registration_number
 * @property string|null $business_description
 * @property string|null $business_phone
 * @property string|null $business_email
 * @property string|null $website_url
 * @property string|null $warehouse_address
 * @property string|null $alternative_mobile
 * @property string|null $identity_document_type
 * @property string|null $identity_document_number
 * @property string|null $personal_address
 * @property bool $must_change_password
 * @property CarbonImmutable|null $password_changed_at
 * @property CarbonImmutable|null $kyc_verified_at
 * @property int|null $created_by
 * @property array<string, mixed>|null $payout_details
 * @property string $locale
 * @property string|null $review_note
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $withdrawal_minimum_override
 * @property string|null $withdrawal_maximum_override
 * @property-read User|null $reviewedBy
 * @property-read Collection<int, SupplierStatusChange> $statusHistory
 * @property-read Collection<int, SupplierWallet> $wallets
 * @property-read Collection<int, SupplierWithdrawal> $withdrawals
 */
#[Fillable([
    'business_name', 'contact_person_name', 'business_address',
    'trade_licence_number', 'tax_identification_number', 'locale',
    'email', 'mobile', 'password',
    'country_code', 'business_type', 'business_registration_number', 'business_description',
    'business_phone', 'business_email', 'website_url', 'warehouse_address',
    'alternative_mobile', 'identity_document_type', 'identity_document_number', 'personal_address',
])]
#[Hidden(['password', 'remember_token', 'payout_details', 'identity_document_number'])]
class Supplier extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<SupplierFactory> */
    use HasApiTokens, HasFactory, HasPublicId, HasReference, HasStateMachine, Notifiable, PasskeyAuthenticatable, RecordsStatusHistory, ReopensWhenClosed, SuspendsForAPeriod;

    protected $guarded = [];

    protected $attributes = [
        'status' => SupplierStatus::Draft->value,
        'locale' => 'en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SupplierStatus::class,
            'email_verified_at' => 'immutable_datetime',
            'mobile_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
            // Bank/payout detail is commercially sensitive in the way KYC
            // documents are (D25) — encrypted at rest, independent of the
            // application-layer confidentiality the policies also enforce.
            'payout_details' => 'encrypted:array',
            // A national ID or passport number: personal data, encrypted at rest.
            'identity_document_number' => 'encrypted',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'immutable_datetime',
            'kyc_verified_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::Supplier;
    }

    /**
     * A vendor's reference is its business ID, `BNJ-V-MMYY-000001` (D102), the
     * counterpart of a partner's `BNJ-P-…`. Until the IDs vendors had before
     * are replaced it is one of those, `BJV` and eight digits
     * ({@see VendorNumber}).
     */
    public function generateReference(): string
    {
        $businessId = app(BusinessIds::class)->next(BusinessId::VENDOR, now());

        if ($businessId !== null) {
            return $businessId;
        }

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $number = VendorNumber::generate();

            if (! static::query()->where('reference', $number)->exists()) {
                return $number;
            }
        }

        throw new RuntimeException('Could not generate a unique vendor number after 10 attempts.');
    }

    protected static function newFactory(): SupplierFactory
    {
        return SupplierFactory::new();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * The member of staff who opened this account, when staff did.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Their own, on their own table (D69): never a Partner's or staff's.
     *
     * @return HasMany<Passkey, Model>
     */
    public function passkeys(): HasMany
    {
        /** @var HasMany<Passkey, Model> $passkeys */
        $passkeys = $this->hasMany(SupplierPasskey::class);

        return $passkeys;
    }

    /**
     * The names a phone or a browser lists the passkey under. Somebody may keep
     * one for a Partner account with the same email on the same device, and a
     * sign-in page is offered both.
     */
    public function getPasskeyDisplayName(): string
    {
        return $this->business_name;
    }

    public function getPasskeyUsername(): string
    {
        return $this->email.' (Vendor)';
    }

    /**
     * Staff notes, newest first. Never shown to the Supplier.
     *
     * @return HasMany<SupplierNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(SupplierNote::class)->orderByDesc('id');
    }

    /**
     * Features staff stopped for this vendor, open and ended (D137).
     *
     * @return HasMany<FeatureRestriction, $this>
     */
    public function featureRestrictions(): HasMany
    {
        return $this->hasMany(FeatureRestriction::class);
    }

    /**
     * @return HasMany<SupplierKycSubmission, $this>
     */
    public function kycSubmissions(): HasMany
    {
        return $this->hasMany(SupplierKycSubmission::class)->orderByDesc('round');
    }

    /**
     * @return HasMany<SupplierProductListing, $this>
     */
    public function listings(): HasMany
    {
        return $this->hasMany(SupplierProductListing::class);
    }

    /**
     * @return HasMany<SupplierProductListingLot, $this>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(SupplierProductListingLot::class);
    }

    /**
     * @return HasMany<SupplierOffer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(SupplierOffer::class);
    }

    /**
     * @return HasMany<SupplierStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(SupplierStatusChange::class)->orderBy('id');
    }

    /**
     * @return HasMany<SupplierWallet, $this>
     */
    public function wallets(): HasMany
    {
        return $this->hasMany(SupplierWallet::class);
    }

    /**
     * @return HasMany<SupplierWithdrawal, $this>
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(SupplierWithdrawal::class);
    }

    /**
     * Where a text message goes (§30-equivalent). The verified mobile only —
     * an unverified number is one nobody confirmed belongs to this Supplier.
     */
    public function routeNotificationForSms(): ?string
    {
        return $this->mobile_verified_at === null ? null : $this->mobile;
    }

    /**
     * Whether both required verifications are complete.
     */
    public function isVerified(): bool
    {
        return $this->email_verified_at !== null && $this->mobile_verified_at !== null;
    }

    /**
     * Whether this Supplier may submit listing requests or reach operational
     * Supplier screens. The one question every server-side guard asks —
     * never the navigation, which only hides a link the guard would refuse
     * anyway.
     */
    public function isOperational(): bool
    {
        return $this->status->isOperational();
    }

    /**
     * Sent against `supplier.verification.verify`, never the Client/Partner
     * `verification.verify` route Fortify owns (D25).
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify((new SupplierVerifyEmail)->locale($this->locale ?? 'en'));
    }

    /**
     * Sent against `supplier.password.reset` and the `suppliers` broker,
     * never the Client/Partner `password.reset` route or `users` broker (D25).
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new SupplierResetPassword($token));
    }
}
