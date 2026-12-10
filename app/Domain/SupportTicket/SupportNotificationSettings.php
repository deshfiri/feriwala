<?php

namespace App\Domain\SupportTicket;

use App\Domain\Notification\BanijMailBrand;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;

/**
 * Admin → Support → Settings → Notifications and signatures.
 *
 *   - Email to the partner on every ticket update is always on; there is no
 *     setting for it, on purpose.
 *   - SMS is off until somebody switches it on here. The SMS screen's own
 *     switch for support updates, and SMS as a whole, can still stop it.
 *   - The company signature signs every email from an agent without their own.
 */
class SupportNotificationSettings
{
    public const SMS = 'support.notifications.sms';

    public const SIGNATURE = 'support.signature.default';

    public function __construct(
        protected SettingsRepository $settings,
        protected BanijMailBrand $brand,
    ) {}

    public function smsEnabled(): bool
    {
        return (bool) ($this->settings->get(self::SMS) ?? false);
    }

    public function setSmsEnabled(bool $enabled, ?int $actorId = null): void
    {
        $this->settings->define(self::SMS, 'support', SettingType::Boolean, false, label: 'Support ticket SMS to partners');
        $this->settings->set(self::SMS, $enabled, $actorId);
    }

    /** What an administrator wrote as the company signature, or null for the built-in one. */
    public function storedSignature(): ?string
    {
        $value = $this->settings->get(self::SIGNATURE);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** The company signature as it is signed: the one written here, or "Best regards, Banij Support Team". */
    public function companySignature(): string
    {
        return $this->storedSignature() ?? $this->builtInSignature();
    }

    public function builtInSignature(): string
    {
        return __('support.signature.regards')."\n".$this->team();
    }

    /** "Banij Support Team", named after the company's trading name. */
    public function team(): string
    {
        return __('support.signature.team', ['brand' => $this->brand->details()['name']]);
    }

    public function setCompanySignature(?string $signature, ?int $actorId = null): void
    {
        $this->settings->define(self::SIGNATURE, 'support', SettingType::String, null, label: 'Support email signature');
        $this->settings->set(self::SIGNATURE, filled($signature) ? trim((string) $signature) : null, $actorId);
    }
}
