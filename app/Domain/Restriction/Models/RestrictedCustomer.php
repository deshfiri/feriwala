<?php

namespace App\Domain\Restriction\Models;

use App\Concerns\HasPublicId;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\RiskFingerprint;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's mobile number that staff restricted features of, Banij-wide
 * (D137, Release 3). Only the number: a customer has no Banij account, and
 * each website's customers stay its own (D53). Found again by the same keyed
 * hash the block list uses, so the number is never searched in the clear.
 *
 * @property int $id
 * @property string $public_id
 * @property string $mobile_hash
 * @property string $mobile
 * @property int|null $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class RestrictedCustomer extends Model
{
    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'mobile' => 'encrypted',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** The hash a normalised mobile number is kept and found by. */
    public static function hashOf(?string $mobile): ?string
    {
        return app(RiskFingerprint::class)->of(RiskListKind::Mobile, $mobile);
    }

    /** The number's row, if staff ever restricted it. */
    public static function findByMobile(?string $mobile): ?self
    {
        $hash = self::hashOf($mobile);

        return $hash === null ? null : self::query()->where('mobile_hash', $hash)->first();
    }

    /** The number's row, made the first time staff restrict it. */
    public static function forMobile(string $mobile, ?User $by = null): self
    {
        $hash = (string) self::hashOf($mobile);

        /** @var self $row */
        $row = self::query()->firstOrCreate(
            ['mobile_hash' => $hash],
            ['mobile' => $mobile, 'created_by' => $by?->id],
        );

        return $row;
    }

    /** @return HasMany<FeatureRestriction, $this> */
    public function restrictions(): HasMany
    {
        return $this->hasMany(FeatureRestriction::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
