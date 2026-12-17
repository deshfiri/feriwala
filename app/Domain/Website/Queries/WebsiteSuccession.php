<?php

namespace App\Domain\Website\Queries;

use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteStatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which website took a closed one's place (D81).
 *
 * **Told by time, never by package slot.** A slot says which allowance a website
 * uses, not which shop it carries on from: with a second slot empty, or a
 * renewal or an upgrade in between, the new shop sits in a slot the old one
 * never had. What happens is that one shop is closed and the next is opened, so
 * a website takes the place of the account's last one to close before it was
 * opened — unless another website was opened in between, or has that place
 * already. Anything less clear than that takes nobody's place.
 *
 * Read from the account's whole history in order, so it answers the same for a
 * website opened long before this was written down. What was written down when
 * a website was opened (`replaces_website_id`) is kept to.
 */
class WebsiteSuccession
{
    /**
     * The closed website a website took the place of, if any.
     */
    public function replacedBy(Website $website): ?Website
    {
        $closed = $this->pairs($website->business_account_id)[$website->id] ?? null;

        return $closed === null ? null : Website::query()->find($closed);
    }

    /**
     * Every shop that came in a closed one's place, the next one first. The
     * last is the one the account runs in its place now, unless it closed too.
     *
     * @return Collection<int, Website>
     */
    public function after(Website $closed): Collection
    {
        $next = array_flip($this->pairs($closed->business_account_id));
        $ids = [];
        $id = $next[$closed->id] ?? null;

        while ($id !== null && ! in_array($id, $ids, true)) {
            $ids[] = $id;
            $id = $next[$id] ?? null;
        }

        $websites = Website::query()->whereKey($ids)->get()->keyBy('id');

        return collect($ids)
            ->map(fn (int $id): ?Website => $websites->get($id))
            ->filter()
            ->values();
    }

    /**
     * The open website in a closed one's place now, if there is one.
     */
    public function now(Website $closed): ?Website
    {
        $last = $this->after($closed)->last();

        return $last === null || $last->status === WebsiteStatus::Closed ? null : $last;
    }

    /**
     * @return array<int, int> a website's id => the closed website whose place it took
     */
    protected function pairs(int $accountId): array
    {
        $websites = Website::query()
            ->where('business_account_id', $accountId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'status', 'created_at', 'closed_at', 'replaces_website_id']);

        $closedAt = $this->closings($websites);
        $pairs = [];

        foreach ($websites as $index => $website) {
            if ($website->replaces_website_id !== null) {
                $pairs[$website->id] = $website->replaces_website_id;

                continue;
            }

            $earlier = $websites->take($index);

            /** @var Website|null $last */
            $last = $earlier
                ->filter(fn (Website $one): bool => isset($closedAt[$one->id])
                    && $closedAt[$one->id]->lessThanOrEqualTo($website->created_at)
                    && ! in_array($one->id, $pairs, true))
                ->sortBy(fn (Website $one): array => [$closedAt[$one->id]->getTimestamp(), $one->id])
                ->last();

            if ($last === null) {
                continue;
            }

            $openedSince = $earlier->contains(fn (Website $one): bool => $one->id !== $last->id
                && $one->created_at->greaterThan($closedAt[$last->id]));

            if (! $openedSince) {
                $pairs[$website->id] = $last->id;
            }
        }

        return $pairs;
    }

    /**
     * When each closed website was closed: the date on it, or, where that was
     * never written down, when its history says it was.
     *
     * @param  Collection<int, Website>  $websites
     * @return array<int, CarbonImmutable>
     */
    protected function closings(Collection $websites): array
    {
        $closed = $websites->filter(fn (Website $one): bool => $one->status === WebsiteStatus::Closed);
        $undated = $closed->whereNull('closed_at')->pluck('id');

        $dates = $undated->isEmpty() ? collect() : WebsiteStatusChange::query()
            ->whereIn('website_id', $undated)
            ->where('new_status', WebsiteStatus::Closed->value)
            ->groupBy('website_id')
            ->selectRaw('website_id, MAX(changed_at) AS closed_at')
            ->toBase()
            ->pluck('closed_at', 'website_id');

        $closings = [];

        foreach ($closed as $one) {
            $date = $one->closed_at ?? ($dates->has($one->id) ? CarbonImmutable::parse((string) $dates->get($one->id)) : null);

            if ($date !== null) {
                $closings[$one->id] = $date;
            }
        }

        return $closings;
    }
}
