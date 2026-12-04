<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Risk\Courier\PathaoHistory;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Integrations\Courier\Booking\PathaoBooker;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Saves Banij's account with Pathao, RedX or Carrybee (Settings → Couriers),
 * and which courier is the default.
 *
 * An empty box keeps what was saved. A courier is switched on only once every
 * key it needs is saved, and stays the default only while it is ready.
 */
class ConfigureCourierAccount
{
    public function __construct(
        protected DatabaseManager $database,
        protected SettingsRepository $settings,
        protected CourierAccounts $accounts,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $values  by field name; empty keeps what was saved
     *
     * @throws InvalidArgumentException when switched on without every key
     */
    public function handle(User $actor, CourierProviderCode $courier, bool $enabled, bool $sandbox, array $values): void
    {
        $fields = CourierAccounts::FIELDS[$courier->value] ?? throw new InvalidArgumentException('No such courier.');
        $given = [];

        foreach ($fields as $field) {
            $value = trim((string) ($values[$field] ?? ''));

            if ($value !== '') {
                $given[$field] = $value;
            }
        }

        // Checked before anything is written, so a refusal leaves nothing half-saved.
        $stillMissing = array_diff($this->accounts->missing($courier), array_keys($given));

        if ($enabled && $stillMissing !== []) {
            throw new InvalidArgumentException(__('courier.accounts.incomplete'));
        }

        $this->database->transaction(function () use ($actor, $courier, $enabled, $sandbox, $given): void {
            foreach ($given as $field => $value) {
                $key = CourierAccounts::key($courier->value, $field);
                $plain = in_array($field, CourierAccounts::PLAIN, true);
                $this->settings->define($key, 'courier', SettingType::String, isEncrypted: ! $plain, label: $courier->label().' '.str_replace('_', ' ', $field));
                $this->settings->set($key, $value, $actor->id);
            }

            $key = CourierAccounts::key($courier->value, 'sandbox');
            $this->settings->define($key, 'courier', SettingType::Boolean, default: false, label: $courier->label().' test system');
            $this->settings->set($key, $sandbox, $actor->id);

            /** @var CourierProvider $provider */
            $provider = CourierProvider::query()->where('code', $courier->value)->lockForUpdate()->firstOrFail();
            $before = $provider->is_enabled;
            $provider->forceFill(['is_enabled' => $enabled])->save();

            $this->audit->handle(new AuditEntry(
                action: 'courier.account_configured',
                actorId: $actor->id,
                auditableType: CourierProvider::class,
                auditableId: $provider->id,
                before: ['enabled' => $before],
                // Field names only. Never a key or a password.
                after: ['courier' => $courier->value, 'enabled' => $enabled, 'sandbox' => $sandbox, 'fields_set' => array_keys($given)],
                module: 'courier',
                isSensitive: true,
            ));
        });

        if ($courier === CourierProviderCode::Pathao) {
            // A changed login or system needs a new sign-in.
            app(PathaoBooker::class)->forgetToken();
            app(PathaoHistory::class)->forgetToken();
        }
    }

    /**
     * @throws InvalidArgumentException when that courier is not ready to book with
     */
    public function makeDefault(User $actor, CourierProviderCode $courier): void
    {
        if (! $this->accounts->isReady($courier)) {
            throw new InvalidArgumentException(__('courier.accounts.default_not_ready', ['courier' => $courier->label()]));
        }

        $before = $this->accounts->defaultCourier();
        $this->settings->define(CourierAccounts::DEFAULT, 'courier', SettingType::String, default: CourierProviderCode::Steadfast->value, label: 'Default courier');
        $this->settings->set(CourierAccounts::DEFAULT, $courier->value, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'courier.default_changed',
            actorId: $actor->id,
            before: ['courier' => $before->value],
            after: ['courier' => $courier->value],
            module: 'courier',
        ));
    }
}
