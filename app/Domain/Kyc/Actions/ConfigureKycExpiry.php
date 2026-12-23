<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\KycExpirySettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;

/**
 * Switches asking for expired documents again on or off, and chooses which
 * documents it covers (D111). Audited: it decides whether a trading partner
 * is asked to verify again.
 */
class ConfigureKycExpiry
{
    public function __construct(
        protected SettingsRepository $settings,
        protected KycExpirySettings $expiry,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<string>  $documents
     */
    public function handle(User $actor, bool $asksAgain, array $documents): void
    {
        $before = ['asks_again' => $this->expiry->asksAgain(), 'documents' => $this->expiry->documents()];
        $documents = array_values(array_intersect(KycExpirySettings::EXPIRING, $documents));

        $this->settings->define(KycExpirySettings::ASKS_AGAIN, 'kyc', SettingType::Boolean, true, label: 'Ask again for expired documents');
        $this->settings->define(KycExpirySettings::DOCUMENTS, 'kyc', SettingType::Json, KycExpirySettings::EXPIRING, label: 'Documents asked for again when they expire');

        $this->settings->set(KycExpirySettings::ASKS_AGAIN, $asksAgain, $actor->id);
        $this->settings->set(KycExpirySettings::DOCUMENTS, $documents, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'kyc.expiry_settings_changed',
            actorId: $actor->id,
            before: $before,
            after: ['asks_again' => $asksAgain, 'documents' => $documents],
            module: 'kyc',
        ));
    }

    /**
     * Switches asking verified accounts for a document once it becomes
     * required on or off (D114).
     */
    public function newlyRequired(User $actor, bool $asks): void
    {
        $before = $this->expiry->asksForNewlyRequired();

        $this->settings->define(KycExpirySettings::NEWLY_REQUIRED, 'kyc', SettingType::Boolean, true, label: 'Ask verified accounts for documents made required');
        $this->settings->set(KycExpirySettings::NEWLY_REQUIRED, $asks, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'kyc.newly_required_settings_changed',
            actorId: $actor->id,
            before: ['asks' => $before],
            after: ['asks' => $asks],
            module: 'kyc',
        ));
    }
}
