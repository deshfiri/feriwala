<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Makes the secret Pathao, RedX or Carrybee must send with its status
 * callbacks, like Steadfast's token ({@see RotateSteadfastWebhookToken}).
 *
 * Staff paste it into the courier's merchant panel, so it is handed back once.
 * It is kept encrypted, is never shown again and never reaches an audit row.
 * A new one replaces the old one at once.
 */
class RotateCourierWebhookSecret
{
    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(User $actor, CourierProviderCode $courier): string
    {
        // Letters and numbers only: it is also put in a link (RedX).
        $secret = Str::random(48);
        $key = CourierAccounts::key($courier->value, CourierAccounts::WEBHOOK_SECRET);

        $this->settings->define($key, 'courier', SettingType::String, isEncrypted: true, label: $courier->label().' webhook secret');
        $this->settings->set($key, $secret, $actor->id);
        app(CourierAccounts::class)->forgetWebhookSeen($courier);

        $this->audit->handle(new AuditEntry(
            action: 'courier.webhook_secret_rotated',
            actorId: $actor->id,
            after: ['courier' => $courier->value],
            module: 'courier',
            isSensitive: true,
        ));

        return $secret;
    }
}
