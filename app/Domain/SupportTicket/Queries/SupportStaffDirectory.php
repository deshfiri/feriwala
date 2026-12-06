<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;

/**
 * Platform staff who may work support tickets: the people an agent can be
 * assigned from and a department can be made of.
 */
class SupportStaffDirectory
{
    public function __construct(protected SupportTicketAccess $access) {}

    /**
     * Each with their role and email, so a picker can show who someone is and
     * find them by either.
     *
     * @return list<array{value: string, label: string, note: string|null, email: string}>
     */
    public function agents(): array
    {
        return array_values(User::query()
            ->whereDoesntHave('accountMembership')
            ->whereHas('roles')
            ->with('roles:id,name')
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'email', 'identity_status'])
            ->filter(fn (User $user) => $user->identity_status === UserStatus::Active && $this->access->isStaff($user))
            ->map(fn (User $user) => [
                'value' => $user->public_id,
                'label' => $user->name,
                'note' => $user->roles
                    ->map(fn ($role) => PlatformRole::tryFrom((string) $role->name)?->label() ?? (string) $role->name)
                    ->sort()
                    ->implode(', ') ?: null,
                'email' => (string) $user->email,
            ])
            ->all());
    }
}
