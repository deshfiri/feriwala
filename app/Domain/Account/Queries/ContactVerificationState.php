<?php

namespace App\Domain\Account\Queries;

use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Account\Models\StaffContactVerification;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Where an identity's email and mobile verification stand, for the staff
 * account workspace: verified by the person, verified by staff (who and why),
 * or not yet verified.
 *
 * Staff-only. The internal reason is shown to the staff who act on the
 * account; it never reaches the person, who is only told which channel was
 * confirmed.
 */
class ContactVerificationState
{
    public function __construct(protected ContactVerificationLog $log) {}

    /**
     * @param  User|Supplier  $identity
     * @return array{email: array<string, mixed>, mobile: array<string, mixed>}
     */
    public function for(Model $identity): array
    {
        $type = $identity instanceof Supplier ? 'supplier' : 'user';

        // Older staff verifications predate the history; the newest row per
        // channel is what counts for them.
        $byStaff = StaffContactVerification::query()
            ->with('verifiedBy:id,name')
            ->where('identity_type', $type)
            ->where('identity_id', $identity->getKey())
            ->orderBy('id')
            ->get()
            ->keyBy('channel');

        $channel = function (string $name, $verifiedAt) use ($byStaff, $identity): array {
            $event = $verifiedAt === null ? null : $this->log->latestVerification($identity, $name);
            $known = $event !== null && in_array($event->event, [ContactVerificationEvent::VERIFIED, ContactVerificationEvent::MANUALLY_VERIFIED], true);
            $staff = $known ? null : $byStaff->get($name);
            $byStaffNow = $known ? $event->event === ContactVerificationEvent::MANUALLY_VERIFIED : ($verifiedAt !== null && $staff !== null);
            $method = $known && $event->method !== null ? ContactMethod::from($event->method) : ($byStaffNow ? ContactMethod::Manual : null);

            return [
                // The address or number itself, so staff see what they verify (D163).
                'contact' => $identity->getAttribute($name),
                'verified' => $verifiedAt !== null,
                'verified_at' => $verifiedAt?->toIso8601String(),
                'by_staff' => $byStaffNow,
                'verified_by' => $known ? ($byStaffNow ? $event->actor?->name : null) : $staff?->verifiedBy?->name,
                'reason' => $known ? ($byStaffNow ? $event->reason : null) : $staff?->reason,
                'method' => $method?->value,
                'method_label' => $method?->label(),
                'check_method_label' => $known && $event->check_method !== null ? ManualCheckMethod::from($event->check_method)->label() : null,
                'remarks' => $known ? $event->remarks : null,
            ];
        };

        return [
            'email' => $channel('email', $identity->email_verified_at),
            'mobile' => $channel('mobile', $identity->mobile_verified_at),
        ];
    }
}
