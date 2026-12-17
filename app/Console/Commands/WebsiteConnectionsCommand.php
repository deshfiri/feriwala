<?php

namespace App\Console\Commands;

use App\Domain\Website\Actions\MoveWebsiteStatus;
use App\Domain\Website\Actions\SweepWebsiteLifecycle;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebsiteServiceStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteStatusChangeSource;
use App\Domain\Website\Enums\WebsiteStatusReason;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCredential;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * `php artisan websites:connections` — how every partner website's connection
 * stands, and which ones an ended domain or hosting term took offline
 * (2026-12-18).
 *
 * Reads only unless `--apply` is given, and `--apply` touches only the websites
 * named with `--website`: there is no "all". Each is switched back on only if
 * it is still offline and an ended term is still the last reason it was moved,
 * through the same status move staff use; then flagged as waiting on its
 * renewal. Nothing about its products, prices, settings or orders is touched.
 * Running it again changes nothing.
 */
class WebsiteConnectionsCommand extends Command
{
    protected $signature = 'websites:connections
        {--website=* : Only these website ids}
        {--apply : Switch back on the websites named with --website that an ended term took offline}
        {--as= : Email of the staff member doing it; left out, it is recorded as the system}';

    protected $description = 'Show how partner website connections stand; with --apply, switch back on the named websites an ended term took offline';

    public function handle(MoveWebsiteStatus $move, SweepWebsiteLifecycle $sweep): int
    {
        /** @var list<string> $ids */
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), (array) $this->option('website')))));

        return $this->option('apply') ? $this->apply($move, $sweep, $ids) : $this->report($ids);
    }

    /**
     * Whether an ended domain or hosting term is what took this website offline.
     */
    public static function offlineByTerm(Website $website): bool
    {
        return $website->status === WebsiteStatus::TemporarilyDisabled
            && in_array(
                $website->statusHistory()->reorder()->latest('id')->value('reason'),
                [WebsiteStatusReason::DomainExpired->value, WebsiteStatusReason::HostingExpired->value],
                true,
            );
    }

    /**
     * @param  list<string>  $ids
     */
    protected function report(array $ids): int
    {
        $now = CarbonImmutable::now();
        $rows = [];
        $offline = [];

        Website::query()
            ->open()
            ->when($ids !== [], fn ($query) => $query->whereIn('public_id', $ids))
            ->with(['businessAccount:id,name'])
            ->chunkById(100, function (Collection $websites) use (&$rows, &$offline, $now) {
                foreach ($websites as $website) {
                    /** @var Website $website */
                    $byTerm = self::offlineByTerm($website);

                    if ($byTerm) {
                        $offline[] = $website->public_id;
                    }

                    $rows[] = [
                        $website->public_id,
                        mb_strimwidth($website->name, 0, 28, '…'),
                        mb_strimwidth($website->businessAccount->name ?? '—', 0, 24, '…'),
                        $website->status->value.($byTerm ? ' (ended term)' : ''),
                        $website->connection_health->value,
                        $this->ago($this->lastCall($website), $now),
                        $this->ago($this->lastDelivered($website), $now),
                        WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->where('is_active', true)->exists() ? 'yes' : 'no',
                        SyncQueueFailure::query()->where('website_id', $website->id)->unresolved()->count(),
                        WebhookDelivery::query()->where('website_id', $website->id)->whereIn('state', [WebhookDeliveryState::Pending->value, WebhookDeliveryState::Retrying->value])->count(),
                        $this->terms($website, $now),
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No open website'.($ids === [] ? '.' : ' with those ids.').' Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(
            ['Website', 'Name', 'Business', 'Status', 'Health', 'Last API call', 'Last delivery', 'Webhook', 'Unresolved', 'Waiting', 'Terms'],
            $rows,
        );

        $this->components->info(sprintf(
            '%d open website(s); %d taken offline by an ended term. Nothing was changed.',
            count($rows),
            count($offline),
        ));

        if ($offline !== []) {
            $this->line('To switch them back on: --apply --website='.implode(' --website=', $offline));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $ids
     */
    protected function apply(MoveWebsiteStatus $move, SweepWebsiteLifecycle $sweep, array $ids): int
    {
        if ($ids === []) {
            $this->components->error('Name each website to switch back on with --website. Nothing was changed.');

            return self::FAILURE;
        }

        $actor = null;

        if (trim((string) $this->option('as')) !== '') {
            $actor = User::query()->where('email', trim((string) $this->option('as')))->first();

            if ($actor === null) {
                $this->components->error('No user with that email. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $backup = $this->backUp($ids);
        $this->components->info('What these websites were, before anything changed: '.$backup);

        $done = 0;

        foreach ($ids as $id) {
            /** @var Website|null $website */
            $website = Website::query()->where('public_id', $id)->first();

            if ($website === null) {
                $this->components->warn("{$id}: no such website. Left as it was.");

                continue;
            }

            if (! self::offlineByTerm($website)) {
                $this->components->warn("{$id}: not offline because of an ended term (now {$website->status->value}). Left as it was.");

                continue;
            }

            try {
                $move->handle(
                    $website,
                    WebsiteStatus::Active,
                    WebsiteStatusChangeSource::System,
                    new StatusChange(
                        actorId: $actor?->id,
                        reason: WebsiteStatusReason::SwitchedBackOn->value,
                        publicNote: WebsiteStatusReason::SwitchedBackOn->note(),
                    ),
                );

                $sweep->flagEndedTerms($website);
                $done++;

                $this->components->info("{$id}: switched back on, now {$website->status->value}.");
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error("{$id}: could not be switched back on ({$exception->getMessage()}). Left as it was.");
            }
        }

        $this->components->info(sprintf('%d of %d website(s) switched back on.', $done, count($ids)));

        return self::SUCCESS;
    }

    /**
     * A copy of each named website's state, kept on the server before
     * anything changes, so any of them can be put back exactly as it was.
     *
     * @param  list<string>  $ids
     */
    protected function backUp(array $ids): string
    {
        $websites = Website::query()
            ->whereIn('public_id', $ids)
            ->with(['domains', 'hostings'])
            ->get()
            ->map(fn (Website $website) => [
                'website' => $website->getAttributes(),
                'last_status_change' => $website->statusHistory()->reorder()->latest('id')->first()?->getAttributes(),
                'domains' => $website->domains->map->getAttributes()->all(),
                'hostings' => $website->hostings->map->getAttributes()->all(),
            ])
            ->all();

        $path = storage_path('app/repairs/website-connections-'.CarbonImmutable::now()->format('Ymd-His').'.json');

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }

        file_put_contents($path, json_encode($websites, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }

    protected function lastCall(Website $website): ?CarbonImmutable
    {
        $used = WebsiteCredential::query()->where('website_id', $website->id)->max('last_used_at');

        return collect([$website->last_api_seen_at, $used === null ? null : CarbonImmutable::parse($used)])->filter()->max();
    }

    protected function lastDelivered(Website $website): ?CarbonImmutable
    {
        $delivered = WebhookDelivery::query()
            ->where('website_id', $website->id)
            ->where('state', WebhookDeliveryState::Delivered->value)
            ->max('delivered_at');

        return $delivered === null ? null : CarbonImmutable::parse($delivered);
    }

    protected function ago(?CarbonImmutable $moment, CarbonImmutable $now): string
    {
        return $moment === null ? 'never' : $moment->diffForHumans($now, short: true);
    }

    /**
     * Each domain and hosting term on record, with when it ends.
     */
    protected function terms(Website $website, CarbonImmutable $now): string
    {
        $terms = [];

        foreach (['domain' => $website->domains(), 'hosting' => $website->hostings()] as $kind => $services) {
            foreach ($services->whereIn('status', [WebsiteServiceStatus::Active->value, WebsiteServiceStatus::Expired->value])->get() as $service) {
                $days = $service->daysRemaining($now);
                $terms[] = $kind.' '.($service->status === WebsiteServiceStatus::Expired ? 'ended' : ($days === null ? 'no end' : $days.'d'));
            }
        }

        return $terms === [] ? '—' : implode(', ', $terms);
    }
}
