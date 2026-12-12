<?php

namespace App\Domain\SupportTicket;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Admin → Support → Settings → Automatic assignment.
 *
 * A new ticket goes straight to an agent instead of waiting in a queue. The
 * agents considered are the members of the ticket's department; a ticket with
 * no department, or a department with nobody available, goes to the Customer
 * Support role. Among those, the one with the fewest open tickets gets it, and
 * on a tie the one who was given a ticket longest ago, so work is shared out.
 *
 * Agents who are away (on leave, off shift) are switched off here and are
 * skipped until they are switched back on. Nobody available: the ticket waits
 * unassigned, as before.
 */
class SupportAutoAssign
{
    public const ENABLED = 'support.assignment.automatic';

    public const AWAY = 'support.assignment.away';

    public function __construct(
        protected SettingsRepository $settings,
        protected SupportTicketAccess $access,
    ) {}

    /** On unless an administrator has switched it off. */
    public function enabled(): bool
    {
        $value = $this->settings->get(self::ENABLED);

        return $value === null ? true : (bool) $value;
    }

    /**
     * Agents switched off for new tickets, by public id.
     *
     * @return list<string>
     */
    public function away(): array
    {
        $value = $this->settings->get(self::AWAY);

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * @param  list<string>  $away
     */
    public function save(bool $enabled, array $away, ?int $actorId = null): void
    {
        $this->settings->define(self::ENABLED, 'support', SettingType::Boolean, true, label: 'Assign new support tickets automatically');
        $this->settings->set(self::ENABLED, $enabled, $actorId);

        $this->settings->define(self::AWAY, 'support', SettingType::Json, [], label: 'Support agents not taking new tickets');
        $this->settings->set(self::AWAY, array_values(array_unique($away)), $actorId);
    }

    /**
     * Who should take a ticket in this department now, or null when nobody can.
     *
     * @param  list<int>  $except  user ids not to choose (the agent handing it on)
     */
    public function pick(?SupportDepartment $department, array $except = []): ?User
    {
        if (! $this->enabled()) {
            return null;
        }

        $candidates = $department !== null && $department->is_active
            ? $this->available($department->members()->get(), $except)
            : collect();

        if ($candidates->isEmpty()) {
            $candidates = $this->available(
                User::query()->whereHas('roles', fn ($q) => $q->where('name', PlatformRole::CustomerSupport->value))->get(),
                $except,
            );
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        $loads = $this->loads($candidates);
        $lastGiven = SupportTicket::query()
            ->whereIn('assigned_to', $candidates->pluck('id'))
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, max(updated_at) as last_at')
            ->pluck('last_at', 'assigned_to');

        return $candidates
            ->sortBy([
                fn (User $a, User $b) => ($loads[$a->id] ?? 0) <=> ($loads[$b->id] ?? 0),
                fn (User $a, User $b) => (string) ($lastGiven[$a->id] ?? '') <=> (string) ($lastGiven[$b->id] ?? ''),
                fn (User $a, User $b) => $a->id <=> $b->id,
            ])
            ->first();
    }

    /**
     * Open tickets (open, in progress, awaiting a reply) held by each agent.
     *
     * @param  Collection<int, User>  $users
     * @return array<int, int>
     */
    public function loads(Collection $users): array
    {
        $userIds = $users->map(fn (User $user) => $user->id)->values()->all();

        if ($userIds === []) {
            return [];
        }

        $active = array_map(
            fn (SupportTicketStatus $status) => $status->value,
            array_filter(SupportTicketStatus::cases(), fn (SupportTicketStatus $status) => $status->isActive()),
        );

        /** @var array<int, int> */
        return SupportTicket::query()
            ->whereIn('assigned_to', $userIds)
            ->whereIn('status', array_values($active))
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as total')
            ->pluck('total', 'assigned_to')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Active staff who may answer tickets and are not away.
     *
     * @param  Collection<int, User>  $users
     * @param  list<int>  $except
     * @return Collection<int, User>
     */
    protected function available(Collection $users, array $except): Collection
    {
        $away = $this->away();

        return $users
            ->reject(fn (User $user) => in_array($user->id, $except, true) || in_array($user->public_id, $away, true))
            ->filter(fn (User $user) => $user->identity_status === UserStatus::Active
                && $this->access->isStaff($user)
                && $user->can('support.create'))
            ->values();
    }
}
