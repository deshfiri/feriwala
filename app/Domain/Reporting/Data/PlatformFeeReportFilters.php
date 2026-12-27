<?php

namespace App\Domain\Reporting\Data;

use App\Domain\Order\Enums\OrderStage;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\Reporting\Queries\PlatformFeeReport;
use App\Domain\Supplier\Models\Supplier;
use App\Support\Search\Search;
use Illuminate\Http\Request;

/**
 * What the Platform fee report is narrowed to (D140), read once from the address.
 *
 * The period, the partner or vendor charged, the category, how the order was paid and
 * its status narrow everything on the page. What kind of record it is, and what was
 * typed in the search, narrow the list of records alone. Anything the page does not
 * know is left out, as if it had not been asked for.
 */
final readonly class PlatformFeeReportFilters
{
    private function __construct(
        /** The days, and the partner when one is chosen, read as the dashboards read theirs. */
        public DashboardFilters $period,
        public ?Supplier $vendor,
        public ?PlatformFeeCategory $category,
        /** One of {@see PlatformFeeReport::METHODS}. */
        public ?string $method,
        public ?OrderStage $stage,
        /** One of {@see PlatformFeeReport::TYPES}. */
        public ?string $type,
        public ?string $search,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $text = fn (string $key): string => trim($request->string($key)->toString());
        $known = fn (string $key, array $values): ?string => in_array($text($key), $values, true) ? $text($key) : null;
        $search = Search::clean($text('search'));

        return new self(
            // A partner's website is no filter here.
            period: DashboardFilters::fromRequest($request->duplicate($request->except('website'))),
            vendor: $text('vendor') === '' ? null : Supplier::query()->where('public_id', $text('vendor'))->first(['id', 'public_id', 'business_name']),
            category: PlatformFeeCategory::tryFrom($text('category')),
            method: $known('method', PlatformFeeReport::METHODS),
            stage: OrderStage::tryFrom($text('stage')),
            type: $known('type', PlatformFeeReport::TYPES),
            search: $search === '' ? null : $search,
        );
    }

    /**
     * Whether there can be a fee of this category in what was asked for: a vendor is
     * charged one kind, a partner the others, and most are paid in some ways only.
     */
    public function mayHold(PlatformFeeCategory $category): bool
    {
        if ($this->category !== null) {
            return $category === $this->category;
        }

        return match ($category) {
            // Banij pays the vendor, so no payment method is theirs.
            PlatformFeeCategory::Vendor => $this->period->accountId === null && $this->method === null,
            PlatformFeeCategory::Wholesale => $this->vendor === null && $this->method !== PlatformFeeCategory::COD,
            default => $this->vendor === null && in_array($this->method, [null, $category->paymentMethod()], true),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->period->toArray(),
            'vendor' => $this->vendor === null ? null : ['value' => $this->vendor->public_id, 'label' => $this->vendor->business_name],
            'category' => $this->category?->value,
            'method' => $this->method,
            'stage' => $this->stage?->value,
            'type' => $this->type,
            'search' => $this->search,
        ];
    }
}
