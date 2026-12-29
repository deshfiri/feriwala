<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Exceptions\UnfinishedOrderRefused;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The one SMS that goes by itself (D99), for shops that switched it on: half an
 * hour after a shopper left, in the daytime. One who left at night hears in the
 * morning.
 *
 * It spends the shop's money on numbers anybody can type, so it is held in: once
 * for a number in a week, and so many a day for one shop.
 */
class RemindShoppersByThemselves
{
    /** Hours of the day, Bangladesh time, it may go: from nine until nine. */
    private const FROM = 9;

    private const UNTIL = 21;

    /** One who left longer ago than this is the shop's to follow up. */
    private const WITHIN_HOURS = 24;

    public const A_DAY = 100;

    public function __construct(protected RemindShopper $remind) {}

    public function handle(): int
    {
        $now = CarbonImmutable::now('Asia/Dhaka');

        if ($now->hour < self::FROM || $now->hour >= self::UNTIL) {
            return 0;
        }

        $sent = 0;

        Website::query()->ofOpenAccounts()->where('keeps_unfinished_orders', true)->where('reminds_unfinished_orders', true)->orderBy('id')->each(function (Website $website) use ($now, &$sent): void {
            $left = self::A_DAY - UnfinishedOrder::query()->where('website_id', $website->id)
                ->where('sms_by_itself', true)->where('sms_sent_at', '>=', $now->startOfDay())->count();

            if ($left <= 0 || ! $website->status->isLive()) {
                return;
            }

            $waiting = UnfinishedOrder::query()->left()
                ->where('website_id', $website->id)
                ->where('status', UnfinishedOrderStatus::Waiting->value)
                ->where('sms_count', 0)
                ->whereNotNull('resume_url')
                ->where('last_seen_at', '>=', now()->subHours(self::WITHIN_HOURS))
                ->whereNotExists(fn ($before) => $before->selectRaw('1')->from('unfinished_orders as earlier')
                    ->whereColumn('earlier.website_id', 'unfinished_orders.website_id')
                    ->whereColumn('earlier.mobile', 'unfinished_orders.mobile')
                    ->where('earlier.sms_sent_at', '>=', now()->subWeek()))
                ->orderBy('last_seen_at')->limit($left)->get();

            foreach ($waiting as $one) {
                try {
                    $this->remind->handle($one, null);
                    $sent++;
                } catch (UnfinishedOrderRefused) {
                    // Ordered or put aside this very moment.
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });

        return $sent;
    }
}
