<?php

namespace App\Domain\Settings;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The company behind Banij, as its invoices and receipts name it.
 *
 * Banij is a trading name. The legal entity — "Winter Technologies Limited",
 * say — is who actually bills and receives the money, so it heads every
 * document, with "Trading as Banij" beneath it, the office's contact lines,
 * and the registration numbers a business customer needs for its own books
 * (VAT BIN, TIN, trade licence).
 *
 * Set in Admin → Settings → Company details. Until someone fills a field in,
 * the old sources stand: the app's name for both names, and the contact lines
 * from `config/company.php`. A document is never refused for a blank field;
 * the line is simply left out.
 */
class CompanyProfile
{
    public const GROUP = 'company';

    /**
     * Every field, with the longest value accepted for it.
     *
     * @var array<string, int>
     */
    public const FIELDS = [
        'legal_name' => 160,
        'trading_name' => 120,
        'address' => 500,
        'phone' => 40,
        'email' => 160,
        'website' => 200,
        'bin' => 40,
        'tin' => 40,
        'trade_licence' => 60,
        'document_note' => 600,
    ];

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * The details as documents print them: stored values, else the fallbacks.
     *
     * @return array{legal_name: string, trading_name: string, address: string|null, phone: string|null, email: string|null, website: string|null, bin: string|null, tin: string|null, trade_licence: string|null, document_note: string|null}
     */
    public function details(): array
    {
        $stored = $this->stored();
        $appName = (string) config('app.name');

        return [
            'legal_name' => $stored['legal_name'] ?? $appName,
            'trading_name' => $stored['trading_name'] ?? $appName,
            'address' => $stored['address'] ?? $this->clean(config('company.address')),
            'phone' => $stored['phone'] ?? $this->clean(config('company.phone')),
            'email' => $stored['email'] ?? $this->clean(config('company.email')),
            'website' => $stored['website'] ?? $this->clean(config('company.website')),
            'bin' => $stored['bin'],
            'tin' => $stored['tin'],
            'trade_licence' => $stored['trade_licence'],
            'document_note' => $stored['document_note'],
        ];
    }

    /**
     * What has actually been saved, field by field; null where nothing has.
     *
     * The settings form shows these rather than {@see details()}, so a
     * fallback is never mistaken for something somebody typed.
     *
     * @return array<string, string|null>
     */
    public function stored(): array
    {
        $values = [];

        foreach (array_keys(self::FIELDS) as $field) {
            try {
                $values[$field] = $this->clean($this->settings->get(self::key($field)));
            } catch (Throwable) {
                $values[$field] = null;
            }
        }

        return $values;
    }

    /**
     * Save every field at once, audited with what it was before.
     *
     * @param  array<string, string|null>  $values
     */
    public function update(array $values, User $actor): void
    {
        $before = $this->stored();

        $after = [];

        foreach (array_keys(self::FIELDS) as $field) {
            $after[$field] = $this->clean($values[$field] ?? null);
        }

        DB::transaction(function () use ($after, $before, $actor) {
            foreach ($after as $field => $value) {
                $this->settings->define(
                    self::key($field),
                    self::GROUP,
                    SettingType::String,
                    label: 'Company '.str_replace('_', ' ', $field),
                    description: 'Printed on Banij invoices and receipts.',
                );

                $this->settings->set(self::key($field), $value, $actor->id);
            }

            $this->audit->handle(new AuditEntry(
                action: 'settings.company_profile_updated',
                actorId: $actor->id,
                auditableType: null,
                auditableId: null,
                before: $before,
                after: $after,
                module: 'settings',
            ));
        });
    }

    public static function key(string $field): string
    {
        return self::GROUP.'.'.$field;
    }

    protected function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
