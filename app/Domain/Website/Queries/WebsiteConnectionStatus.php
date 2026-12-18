<?php

namespace App\Domain\Website\Queries;

use App\Domain\Website\Models\Website;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * How a partner website's connection stands, in one word and one sentence, for
 * the staff who watch every website at once (2026-12-18).
 *
 * **Worked out by the database, in one place.** The list, its filter and its
 * counts read the same expression ({@see SQL}), so a website can never be
 * counted as one thing and shown as another, and a page of websites is one
 * question rather than several for each.
 *
 * The state says what is the matter; the word staff read groups the states by
 * who has to do something about it:
 *
 *   - **Action required** — only a person can put it right.
 *   - **Disconnected** — not serving, or its store has never called.
 *   - **Reconnecting** — updates are not landing, and Banij is trying again.
 *   - **Degraded** — updates are not landing, and none is on its way.
 *   - **Synchronizing** — connected, with updates on their way.
 *   - **Connected** — nothing outstanding.
 *   - **Not connected yet** — still being built.
 */
class WebsiteConnectionStatus
{
    /** Where the state is put on a website read through {@see withState()}. */
    public const COLUMN = 'connection_state';

    /** What is the matter => the word staff read for it. */
    public const STATES = [
        'secret_mismatch' => 'action_required',
        'moved' => 'action_required',
        'not_found' => 'action_required',
        'blocked' => 'action_required',
        'store_read_back' => 'action_required',
        'address_refused' => 'action_required',
        'tls' => 'action_required',
        'failing' => 'action_required',
        'term_ended' => 'action_required',
        'no_credential' => 'action_required',
        'no_webhook' => 'action_required',
        'not_serving' => 'disconnected',
        'never_called' => 'disconnected',
        'retrying' => 'reconnecting',
        'degraded' => 'degraded',
        'sending' => 'synchronizing',
        'connected' => 'connected',
        'being_built' => 'not_connected',
    ];

    /**
     * The state as one expression, written out whole so nothing sent to us can
     * ever become part of it. Its values are our own enums' (WebsiteStatus,
     * WebsiteConnectionHealth, WebsiteServiceStatus, WebhookDeliveryState); a
     * test fails if a status is added or moved without this following.
     *
     * Asked in this order: a website still being built or not serving is not in
     * trouble, whatever its last delivery said; then what needs a person; then
     * what is putting itself right. "Not serving" is every status that does not
     * accept synchronisation ({@see WebsiteStatus::acceptsSync()}); a term has
     * ended when a domain or hosting term on record has ended with nothing of
     * its kind running in its place; a store that called once but has no
     * working key left cannot call again.
     */
    public const SQL = 'CASE'
        ." WHEN websites.status IN ('setup_pending', 'deposit_pending', 'development') THEN 'being_built'"
        ." WHEN websites.status = 'api_connection_pending' AND websites.api_connected_at IS NULL THEN 'being_built'"
        ." WHEN websites.status NOT IN ('api_connection_pending', 'active', 'low_wallet_balance', 'grace_period', 'domain_renewal_pending', 'hosting_renewal_pending', 'maintenance') THEN 'not_serving'"
        // What only a person can put right, by name (D84), before a general 'failing'.
        ." WHEN websites.connection_problem IN ('secret_mismatch', 'moved', 'not_found', 'blocked', 'store_read_back', 'address_refused', 'tls')"
        .' AND websites.id IN (SELECT website_id FROM website_webhook_endpoints WHERE is_active) THEN websites.connection_problem'
        ." WHEN websites.connection_health = 'failing' THEN 'failing'"
        ." WHEN (websites.id IN (SELECT website_id FROM website_domains WHERE status = 'expired') AND websites.id NOT IN (SELECT website_id FROM website_domains WHERE status = 'active'))"
        ." OR (websites.id IN (SELECT website_id FROM website_hostings WHERE status = 'expired') AND websites.id NOT IN (SELECT website_id FROM website_hostings WHERE status = 'active'))"
        ." THEN 'term_ended'"
        ." WHEN websites.api_connected_at IS NULL THEN 'never_called'"
        ." WHEN websites.id NOT IN (SELECT website_id FROM website_credentials WHERE revoked_at IS NULL) THEN 'no_credential'"
        ." WHEN websites.id NOT IN (SELECT website_id FROM website_webhook_endpoints WHERE is_active) THEN 'no_webhook'"
        ." WHEN websites.connection_health = 'degraded' AND websites.id IN (SELECT website_id FROM webhook_deliveries WHERE state IN ('pending', 'retrying')) THEN 'retrying'"
        ." WHEN websites.connection_health = 'degraded' THEN 'degraded'"
        ." WHEN websites.id IN (SELECT website_id FROM webhook_deliveries WHERE state IN ('pending', 'retrying')) THEN 'sending'"
        ." ELSE 'connected' END";

    /** Every word, in the order staff should look at them. */
    public const STATUSES = [
        'action_required', 'disconnected', 'reconnecting', 'degraded', 'synchronizing', 'connected', 'not_connected',
    ];

    /**
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function withState(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('websites.*');
        }

        return $query->addSelect(new Expression(self::SQL.' AS '.self::COLUMN));
    }

    /**
     * Only the websites staff read this word for.
     *
     * @param  Builder<Website>  $query
     * @return Builder<Website>
     */
    public function narrow(Builder $query, string $status): Builder
    {
        $states = array_keys(self::STATES, $status, true);

        return $query->whereIn(new Expression(self::SQL), $states === [] ? ['none'] : $states);
    }

    /**
     * How many open websites stand at each word, in the order to look at them.
     *
     * @return list<array{value: string, label: string, count: int}>
     */
    public function counts(): array
    {
        $states = Website::query()->open()
            ->toBase()
            ->select([new Expression(self::SQL.' AS state'), new Expression('COUNT(*) AS total')])
            ->groupBy(new Expression('1'))
            ->pluck('total', 'state');

        return array_map(fn (string $status): array => [
            'value' => $status,
            'label' => (string) __('website.connection.statuses.'.$status),
            'count' => (int) $states->only(array_keys(self::STATES, $status, true))->sum(),
        ], self::STATUSES);
    }

    /**
     * @return array{state: string, status: string, label: string, reason: string, detail: string|null, since: string|null}
     */
    public function of(Website $website): array
    {
        $state = $website->getAttribute(self::COLUMN)
            ?? $this->withState(Website::query()->whereKey($website->id))->value(self::COLUMN);
        $state = is_string($state) && array_key_exists($state, self::STATES) ? $state : 'connected';
        $status = self::STATES[$state];

        return [
            'state' => $state,
            'status' => $status,
            'label' => (string) __('website.connection.statuses.'.$status),
            'reason' => (string) __('website.connection.reasons.'.$state),
            // What the store answered, or where it moved to: for a named problem only.
            'detail' => $website->connection_problem === $state ? $website->connection_problem_detail : null,
            'since' => $website->connection_problem === $state ? $website->connection_problem_since?->toIso8601String() : null,
        ];
    }
}
