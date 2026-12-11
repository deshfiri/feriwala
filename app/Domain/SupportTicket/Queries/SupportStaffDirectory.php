<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\SupportTicket\SupportAutoAssign;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Platform staff who may work support tickets: the people an agent can be
 * assigned from and a department can be made of.
 */
class SupportStaffDirectory
{
    public function __construct(
        protected SupportTicketAccess $access,
        protected SupportAutoAssign $autoAssign,
    ) {}

    /**
     * Each with their role and email, so a picker can show who someone is and
     * find them by either; how many open tickets they hold, whether they answer
     * tickets, and whether they are taking new ones, so work goes to whoever
     * has room for it.
     *
     * @return list<array{value: string, label: string, note: string|null, email: string, load: int, answers: bool, away: bool, pool: bool}>
     */
    public function agents(): array
    {
        $people = User::query()
            ->whereDoesntHave('accountMembership')
            ->whereHas('roles')
            ->with('roles:id,name')
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'email', 'identity_status'])
            ->filter(fn (User $user) => $user->identity_status === UserStatus::Active && $this->access->isStaff($user));

        $loads = $this->autoAssign->loads($people);
        $away = $this->autoAssign->away();
        $members = DB::table('support_department_members')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return array_values($people
            ->map(fn (User $user) => [
                'value' => $user->public_id,
                'label' => $user->name,
                'note' => $user->roles
                    ->map(fn ($role) => PlatformRole::tryFrom((string) $role->getAttribute('name'))?->label() ?? (string) $role->getAttribute('name'))
                    ->sort()
                    ->implode(', ') ?: null,
                'email' => (string) $user->email,
                'load' => $loads[$user->id] ?? 0,
                'answers' => $user->can('support.create'),
                'away' => in_array($user->public_id, $away, true),
                // Who automatic assignment can give a ticket to: a department
                // member or a Customer Support agent (SupportAutoAssign).
                'pool' => in_array($user->id, $members, true)
                    || $user->roles->contains(fn ($role) => $role->getAttribute('name') === PlatformRole::CustomerSupport->value),
            ])
            ->all());
    }
}
