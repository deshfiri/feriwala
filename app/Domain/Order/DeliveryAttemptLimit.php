<?php

namespace App\Domain\Order;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use InvalidArgumentException;
use Throwable;

/**
 * How many times an order may be sent out before staff must refund or cancel
 * it instead (D56). Default 3, set in Admin → Settings → Payments.
 */
class DeliveryAttemptLimit
{
    public const MAX_ATTEMPTS = 'delivery.max_attempts';

    public const DEFAULT = 3;

    public const CEILING = 10;

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    public function attempts(): int
    {
        try {
            $value = $this->settings->get(self::MAX_ATTEMPTS);
        } catch (Throwable) {
            $value = null;
        }

        $value = is_numeric($value) ? (int) $value : self::DEFAULT;

        return $value >= 1 && $value <= self::CEILING ? $value : self::DEFAULT;
    }

    /** Change the limit, audited with what it was. */
    public function configure(User $actor, int $attempts): void
    {
        if ($attempts < 1 || $attempts > self::CEILING) {
            throw new InvalidArgumentException('The delivery attempt limit must be between 1 and '.self::CEILING.'.');
        }

        $before = $this->attempts();

        $this->settings->define(self::MAX_ATTEMPTS, 'delivery', SettingType::String, (string) self::DEFAULT, label: 'Delivery attempts before a refund or cancellation');
        $this->settings->set(self::MAX_ATTEMPTS, (string) $attempts, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'delivery.attempt_limit_updated',
            actorId: $actor->id,
            auditableType: null,
            auditableId: null,
            before: ['attempts' => $before],
            after: ['attempts' => $attempts],
            module: 'order',
        ));
    }
}
