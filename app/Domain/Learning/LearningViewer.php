<?php

namespace App\Domain\Learning;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Who is watching (D112): a member of a partner business, or a vendor. Their
 * side decides which videos they see, and their progress is kept under their
 * own login, a person's or a vendor's.
 */
final class LearningViewer
{
    private function __construct(
        public readonly LearningAudience $side,
        public readonly ?User $user,
        public readonly ?Supplier $supplier,
        public readonly ?BusinessAccount $account,
    ) {}

    public static function partner(User $user, ?BusinessAccount $account = null): self
    {
        return new self(LearningAudience::Partners, $user, null, $account);
    }

    public static function vendor(Supplier $supplier): self
    {
        return new self(LearningAudience::Vendors, null, $supplier, null);
    }

    /** The column their progress, views and notices are kept under. */
    public function column(): string
    {
        return $this->supplier !== null ? 'supplier_id' : 'user_id';
    }

    public function id(): int
    {
        return (int) ($this->supplier !== null ? $this->supplier->id : $this->user?->id);
    }

    /**
     * Narrow a query of their progress or views to theirs.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function own(Builder $query): Builder
    {
        $query->where($this->column(), $this->id());

        return $query;
    }

    /** The route names of their own Learning Center: `learning.` or `supplier.learning.`. */
    public function routes(): string
    {
        return $this->side === LearningAudience::Vendors ? 'supplier.learning.' : 'learning.';
    }
}
