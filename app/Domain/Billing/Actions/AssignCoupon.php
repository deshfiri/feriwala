<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\CouponHistory;
use App\Domain\Billing\Exceptions\CouponRefused;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Domain\Billing\Models\CouponEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Staff give a coupon to chosen partners, or take it back (D124).
 *
 * A partner given a coupon may use it even when the coupon is only for the
 * partners it was given to, with an end and a number of uses of its own when
 * staff set them. Giving it again to a partner who already has it changes
 * that partner's end and uses instead of adding a second one. Taking it back
 * keeps the row, revoked, so who was given what stays readable.
 */
class AssignCoupon
{
    public function __construct(
        protected DatabaseManager $database,
        protected CouponHistory $history,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<int>  $businessAccountIds
     * @return list<CouponAssignment>
     */
    public function handle(
        User $actor,
        Coupon $coupon,
        array $businessAccountIds,
        ?int $usesAllowed = null,
        ?CarbonImmutable $expiresAt = null,
        ?string $note = null,
    ): array {
        if ($coupon->isArchived()) {
            throw new CouponRefused('partners', __('billing.package_coupons.refused.archived'));
        }

        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw new CouponRefused('expires_at', __('billing.package_coupons.refused.assignment_end'));
        }

        $ids = array_values(array_unique($businessAccountIds));

        if ($ids === [] || BusinessAccount::query()->whereKey($ids)->count() !== count($ids)) {
            throw new CouponRefused('partners', __('billing.package_coupons.refused.partners'));
        }

        return $this->database->transaction(function () use ($actor, $coupon, $ids, $usesAllowed, $expiresAt, $note) {
            $given = [];

            foreach ($ids as $id) {
                $assignment = CouponAssignment::query()
                    ->lockForUpdate()
                    ->where('coupon_id', $coupon->id)
                    ->where('business_account_id', $id)
                    ->whereNull('revoked_at')
                    ->first();

                $terms = ['uses_allowed' => $usesAllowed, 'expires_at' => $expiresAt, 'note' => $note];

                if ($assignment === null) {
                    $assignment = CouponAssignment::create([
                        ...$terms,
                        'coupon_id' => $coupon->id,
                        'business_account_id' => $id,
                        'assigned_by' => $actor->id,
                    ]);
                } else {
                    $assignment->forceFill($terms)->save();
                }

                $this->history->record($coupon, CouponEvent::ASSIGNED, actorId: $actor->id, businessAccountId: $id, details: [
                    'assignment' => $assignment->public_id,
                    'uses_allowed' => $usesAllowed,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ]);

                $given[] = $assignment;
            }

            $this->audit->handle(new AuditEntry(
                action: 'billing.coupon_assigned',
                actorId: $actor->id,
                auditableType: Coupon::class,
                auditableId: $coupon->id,
                after: ['partners' => $ids, 'uses_allowed' => $usesAllowed, 'expires_at' => $expiresAt?->toIso8601String()],
                module: 'payment',
                isSensitive: true,
            ));

            return $given;
        });
    }

    public function revoke(User $actor, CouponAssignment $assignment): CouponAssignment
    {
        return $this->database->transaction(function () use ($actor, $assignment) {
            $locked = CouponAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if ($locked->revoked_at !== null) {
                return $locked;
            }

            $locked->forceFill(['revoked_at' => now(), 'revoked_by' => $actor->id])->save();

            $this->history->record($locked->coupon_id, CouponEvent::UNASSIGNED, actorId: $actor->id, businessAccountId: $locked->business_account_id, details: [
                'assignment' => $locked->public_id,
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'billing.coupon_unassigned',
                actorId: $actor->id,
                auditableType: Coupon::class,
                auditableId: $locked->coupon_id,
                after: ['partner' => $locked->business_account_id],
                module: 'payment',
                isSensitive: true,
            ));

            return $locked;
        });
    }
}
