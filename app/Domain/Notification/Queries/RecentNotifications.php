<?php

namespace App\Domain\Notification\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\SuspensionNotice;
use App\Domain\ContentLibrary\Support\ContentCounts;
use App\Domain\Damage\Queries\MyDamages;
use App\Domain\Notification\Data\HeaderNotification;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Restriction\RestrictionNotice;
use App\Models\User;
use App\Notifications\Backup\DatabaseBackupLate;
use App\Notifications\ContentLibrary\ContentReleased;
use App\Notifications\Orders\LateOrderPaymentReturned;
use App\Notifications\Website\WebsiteNeedsAttention;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The notifications behind the header bell (§33.2, D20).
 *
 * Scoped to the signed-in user by the relationship itself, which is what keeps
 * §31.3 honest here — there is no account or user parameter to tamper with,
 * because the only way in is through the person Laravel already authenticated.
 *
 * Capped deliberately. The bell is a summary, not an archive: a person with
 * eight hundred notifications should not pay for eight hundred rows on every
 * page load to render a list that shows ten.
 */
class RecentNotifications
{
    /**
     * How many rows the menu shows. Beyond this the answer is a full page, not
     * a longer dropdown.
     */
    public const LIMIT = 10;

    /**
     * The free-text fields an event may carry, in the order they are preferred.
     *
     * An administrator's own words say what to actually do about the
     * notification; the generic line only says what happened.
     *
     * @var array<int, string>
     */
    protected const DETAIL_KEYS = ['instructions', 'feedback', 'note'];

    /**
     * @return array<int, HeaderNotification>
     */
    public function forUser(User $user): array
    {
        return $user->notifications()
            /*
             * A stable tie-break on top of the relation's `created_at desc`.
             * Two notifications written in the same transaction share a
             * timestamp to the second, and without this their order is whatever
             * the database happens to return — so the bell reshuffles between
             * page loads and the tenth row can be shown twice or not at all.
             */
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (DatabaseNotification $notification) => $this->present($notification, $user))
            ->all();
    }

    /**
     * How many of this person's notifications are still unread.
     *
     * Counted rather than derived from the capped list above: someone with
     * twelve unread should not be told they have ten.
     */
    public function unreadCountFor(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    protected function present(DatabaseNotification $notification, ?User $user = null): HeaderNotification
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;
        $event = is_string($data['event'] ?? null) ? $data['event'] : 'unknown';

        return new HeaderNotification(
            id: $notification->id,
            // One staff wrote in Bangla or English is titled in that language too (D157).
            title: $this->line($event, 'title', is_string($data['locale'] ?? null) ? $data['locale'] : null) ?? $event,
            description: $this->description($event, $data),
            href: $this->href($event, $data, $user),
            createdAt: $notification->created_at?->diffForHumans(),
            createdAtIso: $notification->created_at?->toIso8601String(),
            readAt: $notification->read_at?->toIso8601String(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function description(string $event, array $data): ?string
    {
        // Which features, and until when, in the reader's language (D137).
        if (RestrictionNotice::isRestrictionEvent($event)) {
            return RestrictionNotice::description($data);
        }

        // When a suspension ends by itself, after any note staff wrote (D149).
        $opensAt = SuspensionNotice::opensAt($data);

        if ($opensAt !== null) {
            return trim(($data['note'] ?? '').' '.$opensAt);
        }

        foreach (self::DETAIL_KEYS as $key) {
            if (filled($data[$key] ?? null) && is_string($data[$key])) {
                return $data[$key];
            }
        }

        // New content says how much of what there is, in the reader's language.
        if ($event === ContentReleased::EVENT && is_array($data['counts'] ?? null)) {
            $counts = array_map(intval(...), $data['counts']);

            $others = (int) ($data['others'] ?? 0);
            $product = (string) ($data['product_name'] ?? '');

            return str_replace(
                [':contents', ':product'],
                [
                    ContentCounts::phrase($counts),
                    $others > 0 ? trans_choice('content_library.and_more_products', $others, ['product' => $product]) : $product,
                ],
                (string) $this->line($event, array_sum($counts) === 1 ? 'description_one' : 'description'),
            );
        }

        // An event that carries an amount says it, where its wording has a line for it.
        $formatted = is_array($data['amount'] ?? null) ? ($data['amount']['formatted'] ?? null) : null;
        $withAmount = is_string($formatted) ? $this->line($event, 'description_amount') : null;

        if ($withAmount !== null && is_string($formatted)) {
            return $this->withReference(str_replace(':amount', $formatted, $withAmount), $data);
        }

        return $this->withReference($this->line($event, 'description'), $data);
    }

    /**
     * Appends the submission's own reference — `WDR-…`, `RET-…` — so a reviewer
     * can match the bell entry to a row. Only ever that reference; the stored
     * notification holds nothing else about the submitter.
     *
     * @param  array<string, mixed>  $data
     */
    protected function withReference(?string $description, array $data): ?string
    {
        $reference = $data['reference'] ?? null;

        if (! is_string($reference) || $reference === '') {
            return $description;
        }

        return trim(($description ?? '').' '.__('notification.reference', ['reference' => $reference]));
    }

    /**
     * A translated line for this event, or null when there is none.
     *
     * The whole `events` array is fetched and indexed here rather than asking
     * the translator for `notification.events.{$event}.{$attribute}` directly.
     * Event names contain dots — `account.activated` — and the translator
     * splits on those, so it would look for a nested `account` array that does
     * not exist and quietly return the key. Indexing keeps the lang file keyed
     * by the event name as it is actually written.
     *
     * A missing title falls back to the raw event name at the call site rather
     * than to an empty string. A visible `kyc.deadline_missed` in the bell is an
     * obvious bug someone fixes; a blank row is one nobody notices.
     *
     * `$locale` is the reader's own unless given.
     */
    protected function line(string $event, string $attribute, ?string $locale = null): ?string
    {
        $events = __('notification.events', [], $locale);

        if (! is_array($events)) {
            return null;
        }

        $line = $events[$event][$attribute] ?? null;

        return is_string($line) ? $line : null;
    }

    /**
     * Where the notification takes someone who acts on it.
     *
     * Null is a legitimate answer — "your account was activated" is news, not a
     * task, and a row that looks clickable but goes nowhere is worse than plain
     * text.
     *
     * @param  array<string, mixed>  $data
     */
    protected function href(string $event, array $data = [], ?User $user = null): ?string
    {
        return match ($event) {
            // A new learning video opens it; one taken down since opens the Learning Center.
            'learning.video_published' => is_string($data['video'] ?? null)
                ? route('learning.show', $data['video'])
                : route('learning.index'),

            // New content opens its Product in the Content Library, at that release.
            ContentReleased::EVENT => is_string($data['product'] ?? null)
                ? route('content-library.show', ['product' => $data['product'], 'release' => $data['release'] ?? null])
                : route('content-library.index'),

            // Straight to the stock in question, where it can be adjusted (§19).
            'inventory.stock_low',
            'inventory.stock_out' => is_string($data['stock_item'] ?? null)
                ? route('admin.inventory.stock.show', $data['stock_item'])
                : route('admin.inventory.stock.index'),

            // To the form itself, where what is asked is waiting; it shows the
            // round as it stands once it has been sent.
            'kyc.deadline_approaching',
            'kyc.deadline_missed',
            'kyc.update_requested',
            'account.kyc_resubmission_requested' => route('kyc.create'),

            'account.suspended',
            'account.suspension_changed',
            'account.closed' => route('account.restricted'),

            'account.reopened' => route('dashboard'),

            'account.onboarding_package_assigned' => route('onboarding.status'),

            // The dashboard lists what is restricted and until when (D137).
            'restriction.applied',
            'restriction.extended',
            'restriction.changed',
            'restriction.removed',
            'restriction.expired' => route('dashboard'),

            // A partner website that needs a person: the part of its admin page
            // where it is put right, for those who may see it.
            'website.needs_attention' => is_string($data['website_id'] ?? null) && ($user?->can('website.view') ?? false)
                ? WebsiteNeedsAttention::whereToGo($data['website_id'], (string) ($data['reason'] ?? ''), $user->can('website.edit'))
                : null,

            /*
             * Security alerts land where they can be acted on. "A new device
             * signed in" is only useful if the next click is the one that
             * changes the password and ends the other sessions.
             */
            'identity.new_device_sign_in',
            'identity.password_changed' => route('security.edit'),

            'decision.return.approved',
            'decision.return.rejected' => is_string($data['case'] ?? null) && $user !== null
                ? $this->caseHref('case.outcome.decision', ['kind' => 'return', 'case' => $data['case']], $user)
                : (is_string($data['website'] ?? null) && is_string($data['order'] ?? null)
                    ? route('store-orders.show', $data['order'])
                    : null),

            // A staff member who raised the refund goes to the refund itself;
            // an account's own user to their own receipt.
            'decision.refund.approved',
            'decision.refund.rejected' => ($data['audience'] ?? null) === 'staff'
                // Whoever recorded the delivery may not see payments: told, without a link.
                ? (($user?->can('payment.view') ?? false)
                    ? (is_string($data['refund'] ?? null) ? route('admin.refunds.show', $data['refund']) : route('admin.refunds.index'))
                    : null)
                : (is_string($data['payment'] ?? null)
                    ? route('subscription.receipts.show', $data['payment'])
                    : null),

            // Background work stuck or working again: where the figures are.
            // A change one Super Admin asked of another: the subject's page,
            // where it is approved, rejected or withdrawn.
            'access.change_requested',
            'access.change_approved',
            'access.change_rejected',
            'access.change_withdrawn' => is_string($data['staff'] ?? null)
                ? route('admin.staff.show', $data['staff'])
                : route('admin.staff.index'),

            // A support ticket: staff events open the admin conversation, the
            // partner's their own. Who may open it is checked again on the page.
            'support.ticket.opened',
            'support.ticket.partner_replied',
            'support.ticket.vendor_replied',
            'support.ticket.reopened',
            'support.ticket.assigned',
            'support.ticket.closed_by_partner' => is_string($data['ticket'] ?? null) && ($user?->can('support.view') ?? false)
                ? route('admin.support.show', $data['ticket'])
                : (is_string($data['ticket'] ?? null) ? route('support.show', $data['ticket']) : null),
            'support.ticket.received',
            'support.ticket.agent_replied',
            'support.ticket.awaiting_reply',
            'support.ticket.resolved',
            'support.ticket.closed' => is_string($data['ticket'] ?? null) ? route('support.show', $data['ticket']) : null,

            // A wallet top-up that went through: its own result page.
            'payment.received.wallet' => is_string($data['payment'] ?? null)
                ? route('wallet.top-up.result', $data['payment'])
                : route('wallet.show'),

            // What a sale below its wholesale price left owing (D72), or a due Banij added (D122): its own record.
            'wallet.payable_raised',
            'wallet.payable_partly_recovered',
            'wallet.payable_settled',
            'wallet.payable_reversed',
            'wallet.due_raised',
            'wallet.due_partly_recovered',
            'wallet.due_settled',
            'wallet.due_reversed',
            'wallet.payable_adjusted',
            'wallet.payable_cancelled',
            'wallet.due_adjusted',
            'wallet.due_cancelled' => is_string($data['payable'] ?? null)
                ? route('wallet.payables.show', $data['payable'])
                : route('wallet.payables.index'),

            'health.workers_quiet',
            'health.backlog',
            'health.failing',
            'health.resolved' => route('admin.system-health.index'),

            DatabaseBackupLate::EVENT => route('admin.backups.index'),

            default => StaffQueue::fromEvent($event)?->route()
                ?? $this->courierHref($event, $data, $user)
                ?? $this->caseHref($event, $data, $user),
        };
    }

    /**
     * Where a courier notification goes: staff to the order in the platform's
     * Store Orders, the Partner to their own copy of it -- and only if it is theirs.
     *
     * @param  array<string, mixed>  $data
     */
    protected function courierHref(string $event, array $data, ?User $user): ?string
    {
        $order = $data['order'] ?? null;

        if ($user === null || ! is_string($order)) {
            return null;
        }

        if (str_starts_with($event, 'courier.staff.')) {
            return $user->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View))
                ? route('admin.store-orders.show', $order)
                : null;
        }

        $forPartner = str_starts_with($event, 'courier.partner.')
            || in_array($event, ['orders.storefront_profit_pending', 'orders.storefront_profit_released', 'orders.storefront_profit_reversed', 'orders.wholesale_changed', 'orders.wholesale_changed_more', 'orders.wholesale_changed_less', 'orders.wholesale_change_returned', LateOrderPaymentReturned::EVENT], true);

        if (! $forPartner) {
            return null;
        }

        $account = $user->businessAccount;

        if ($account === null) {
            return null;
        }

        $source = Order::query()->where('public_id', $order)->where('business_account_id', $account->id)->first(['id', 'source'])?->source;

        // A wholesale parcel's news opens the purchase, on its own page.
        return match ($source) {
            null => null,
            OrderSource::ErpWholesale => route('wholesale.orders.show', $order),
            default => route('store-orders.show', $order),
        };
    }

    /**
     * Where a return, exchange or damage notification opens (D35).
     *
     * Worked out for the person reading, when they read it, and only to a page
     * they can open: staff are sent to the workspace only while they still hold
     * the permission, and a Partner only to their own case — a damage is on their
     * My Damages only while they bear it. Anything else is plain text, never a link
     * that ends in a refusal.
     *
     * @param  array<string, mixed>  $data
     */
    protected function caseHref(string $event, array $data, ?User $user): ?string
    {
        $caseId = $data['case'] ?? null;
        $kind = $data['kind'] ?? null;

        if ($user === null || ! is_string($caseId) || ! in_array($kind, ['return', 'exchange', 'damage'], true)) {
            return null;
        }

        if (str_starts_with($event, 'case.step.')) {
            $module = match ($kind) {
                'damage' => PermissionModule::Damage,
                'exchange' => PermissionModule::Exchange,
                default => PermissionModule::ReturnCase,
            };

            if (! $user->can(PermissionCatalogue::name($module, PermissionAction::View))) {
                return null;
            }

            return $kind === 'damage' ? route('admin.cases.damages.show', $caseId) : route('admin.cases.returns.show', $caseId);
        }

        if (! str_starts_with($event, 'case.outcome.')) {
            return null;
        }

        $account = $user->businessAccount;

        if ($account === null) {
            return null;
        }

        if ($kind === 'damage') {
            return app(MyDamages::class)->find($account, $caseId) === null ? null : route('damages.show', $caseId);
        }

        return OrderReturn::query()->where('public_id', $caseId)->where('business_account_id', $account->id)->exists()
            ? route('cases.show', $caseId)
            : null;
    }
}
