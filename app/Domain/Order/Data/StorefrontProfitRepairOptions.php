<?php

namespace App\Domain\Order\Data;

/**
 * What one `storefront-profit:repair-distributions` run is asked to do. There is
 * deliberately no option that bypasses proof, eligibility or idempotency.
 */
final readonly class StorefrontProfitRepairOptions
{
    public function __construct(
        public bool $apply = false,
        /** One order, by its reference. */
        public ?string $order = null,
        /** One Storefront, by its public id. */
        public ?string $website = null,
        /** One Partner, by the business account public id. */
        public ?string $account = null,
        /** Orders placed on or after / on or before these dates (Y-m-d). */
        public ?string $from = null,
        public ?string $to = null,
        public ?int $limit = null,
        /** An unfinished `--apply` run to continue, by its public id. */
        public ?string $resume = null,
        /** Where under private storage to write the reports, without extension. */
        public ?string $export = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'apply' => $this->apply,
            'order' => $this->order,
            'website' => $this->website,
            'account' => $this->account,
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    /**
     * A resumed run keeps the filters it was started with; only the limit and
     * the report path of this sitting come from `$current`.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored, self $current): self
    {
        return new self(
            apply: true,
            order: $stored['order'] ?? null,
            website: $stored['website'] ?? null,
            account: $stored['account'] ?? null,
            from: $stored['from'] ?? null,
            to: $stored['to'] ?? null,
            limit: $current->limit,
            resume: $current->resume,
            export: $current->export,
        );
    }
}
