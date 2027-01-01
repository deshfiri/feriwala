<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Exceptions\KycUploadRefused;
use App\Domain\Kyc\Models\StaffEnteredDetail;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The KYC numbers staff typed into one of a partner's Edit pop-ups, each
 * saved where it goes ({@see SubmittedKyc::typed()}): into their KYC while
 * the round that asks for it is open (D133), kept as typed in by staff
 * otherwise (D134, D164). Called inside the pop-up's own transaction.
 */
class SaveTypedKycNumbers
{
    public function __construct(
        protected UploadKycDocumentOnBehalf $onBehalf,
        protected SaveStaffEnteredDetails $entered,
    ) {}

    /**
     * @param  array{kyc: list<array{field: string, target: string, value: string}>, manual: array<string, string>, document: string|null}  $typed
     *
     * @throws ValidationException
     */
    public function handle(User $actor, BusinessAccount $account, array $typed, string $reason): void
    {
        $kyc = $typed['kyc'];

        if ($kyc !== []) {
            try {
                $this->onBehalf->forPartnerMany($account->refresh(), $actor, [], $reason, values: array_column($kyc, 'value', 'target'));
            } catch (InvalidArgumentException $refused) {
                // Told against the field the round refused, or the first one typed.
                $byTarget = array_column($kyc, 'field', 'target');
                $field = $refused instanceof KycUploadRefused ? ($byTarget[$refused->target] ?? $kyc[0]['field']) : $kyc[0]['field'];

                throw ValidationException::withMessages(['kyc.'.$field => $refused->getMessage()]);
            }

            // The number just saved into their KYC is the one that counts.
            StaffEnteredDetail::query()
                ->where('business_account_id', $account->id)
                ->whereIn('field', array_intersect(SubmittedKyc::CORRECTABLE, array_column($kyc, 'field')))
                ->delete();
        }

        $this->entered->handle($actor, $account, $typed['manual'], $typed['document'], $reason);
    }
}
