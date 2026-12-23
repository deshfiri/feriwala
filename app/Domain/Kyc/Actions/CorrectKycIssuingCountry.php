<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Queries\IssuingCountries;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Banij correcting which country issued a partner's identity document (D120),
 * on their latest verification round, approved or not. The country only
 * describes the document: no approval depends on it, so correcting it moves
 * no status and asks for no new review (agreed with the KYC owner). It needs a
 * reason and is audited as sensitive, with what it was. A round still being
 * filled in is changed the same way the partner changes it, through Manage
 * KYC.
 */
final class CorrectKycIssuingCountry
{
    public function __construct(
        private readonly IssuingCountries $countries,
        private readonly RecordAuditLog $audit,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(BusinessAccount $account, string $country, User $by, string $reason): KycSubmission
    {
        $country = strtoupper(trim($country));

        if (! in_array($country, $this->countries->codes(), true)) {
            throw new InvalidArgumentException((string) __('activation.edit.errors.issuing_country_unknown'));
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('A correction by Banij needs a reason on record.');
        }

        return $this->database->transaction(function () use ($account, $country, $by, $reason): KycSubmission {
            /** @var KycSubmission|null $round */
            $round = KycSubmission::query()
                ->where('business_account_id', $account->id)
                ->orderByDesc('round')
                ->lockForUpdate()
                ->first();

            if ($round === null) {
                throw new InvalidArgumentException((string) __('activation.edit.errors.no_documents'));
            }

            $before = $round->issuing_country;

            if ($before === $country) {
                return $round;
            }

            $round->forceFill(['issuing_country' => $country])->save();

            $this->audit->handle(new AuditEntry(
                action: 'kyc.issuing_country_corrected',
                actorId: $by->id,
                auditableType: KycSubmission::class,
                auditableId: $round->id,
                before: ['issuing_country' => $before],
                after: ['issuing_country' => $country],
                reason: $reason,
                accountId: $account->id,
                module: 'kyc',
                isSensitive: true,
            ));

            return $round;
        });
    }
}
