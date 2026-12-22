<?php

namespace App\Domain\Access\Queries;

use App\Domain\Access\Enums\PlatformRole;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;

/**
 * Platform staff -- Users holding no business account membership at all
 * (D23) -- for the Roles & Permissions staff directory (commit-order
 * item 6).
 *
 * A business account's own staff (an `AccountRole`, scoped to one account)
 * never appears here: this directory is the other scope entirely, the one
 * {@see PlatformRole} is held against.
 */
class PlatformStaffDirectory
{
    /**
     * @return Builder<User>
     */
    public function builder(?string $search = null): Builder
    {
        return User::query()
            ->whereDoesntHave('accountMembership')
            // Deleted staff are gone from the list (D107).
            ->whereNull('erased_at')
            ->tap(fn (Builder $query) => Search::in($query, $search, [
                Search::text('users.name'),
                Search::text('users.email'),
                Search::phone('users.mobile'),
            ]))
            ->orderBy('name');
    }
}
