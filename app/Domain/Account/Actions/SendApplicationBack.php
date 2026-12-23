<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Actions\SendBackApprovedKycSections;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The activation page's one "Send back for correction" (D117): exactly what is
 * wrong, field by field and section by section, each with an optional note.
 * Fields of the application reopen the partner's own forms
 * ({@see RequestApplicationCorrection}); sections of the approved verification
 * reopen just those sections of it ({@see SendBackApprovedKycSections}). Both
 * at once are one decision: either all of it is sent, or none.
 */
class SendApplicationBack
{
    public function __construct(
        protected RequestApplicationCorrection $application,
        protected SendBackApprovedKycSections $kyc,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  array<string, string|null>  $fields  application field => note
     * @param  array<string, string|null>  $kycSections  verification section => note
     *
     * @throws InvalidArgumentException
     */
    public function handle(
        BusinessAccount $account,
        User $by,
        array $fields,
        array $kycSections,
        string $feedback,
        string $reason,
        ?string $internalNote = null,
    ): void {
        if ($fields === [] && $kycSections === []) {
            throw new InvalidArgumentException((string) __('activation.send_back.errors.nothing_chosen'));
        }

        $this->database->transaction(function () use ($account, $by, $fields, $kycSections, $feedback, $reason, $internalNote): void {
            // Documents first: from the gate, that moves the account to the
            // verification step; the application then stays where it is.
            if ($kycSections !== []) {
                $this->kyc->handle($account, $kycSections, $by, $feedback, $reason, $internalNote);
                $account->refresh();
            }

            if ($fields !== []) {
                $this->application->handle($account, $by->id, $fields, $reason, $feedback, $internalNote);
            }
        });
    }
}
