<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Policies\SupportTicketPolicy;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\References\ReferencePrefix;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One partner's support request. Belongs to one business account; reached by
 * a partner only through that account, and by staff only through
 * {@see SupportTicketPolicy}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property int|null $business_account_id
 * @property int|null $supplier_id
 * @property int|null $website_id
 * @property int|null $created_by
 * @property int $support_category_id
 * @property int|null $support_department_id
 * @property int|null $assigned_to
 * @property string $subject
 * @property SupportTicketStatus $status
 * @property SupportTicketPriority $priority
 * @property string|null $related_kind
 * @property string|null $related_id
 * @property string|null $related_label
 * @property CarbonImmutable $last_activity_at
 * @property CarbonImmutable|null $last_partner_message_at
 * @property CarbonImmutable|null $last_agent_message_at
 * @property CarbonImmutable|null $first_response_at
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $resolution_summary
 * @property CarbonImmutable|null $closed_at
 * @property int $resolution_cycle
 * @property CarbonImmutable $created_at
 * @property-read BusinessAccount|null $account
 * @property-read Supplier|null $supplier
 * @property-read Website|null $website
 * @property-read User|null $creator
 * @property-read SupportCategory $category
 * @property-read SupportDepartment|null $department
 * @property-read User|null $assignee
 */
class SupportTicket extends Model
{
    use HasPublicId;
    use HasReference;
    use HasStateMachine;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SupportTicketStatus::class,
            'priority' => SupportTicketPriority::class,
            'last_activity_at' => 'immutable_datetime',
            'last_partner_message_at' => 'immutable_datetime',
            'last_agent_message_at' => 'immutable_datetime',
            'first_response_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::SupportTicket;
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class, 'business_account_id');
    }

    /**
     * The vendor whose ticket it is, when it is a vendor's (D137).
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** A vendor's ticket rather than a partner's. */
    public function isVendors(): bool
    {
        return $this->supplier_id !== null;
    }

    /** Who the ticket is for, by name: the partner business or the vendor. */
    public function customerName(): string
    {
        return $this->isVendors()
            ? (string) $this->supplier?->business_name
            : (string) $this->account?->name;
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<SupportCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(SupportCategory::class, 'support_category_id');
    }

    /**
     * @return BelongsTo<SupportDepartment, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(SupportDepartment::class, 'support_department_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return HasMany<SupportTicketMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class);
    }

    /**
     * @return HasMany<SupportTicketEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SupportTicketEvent::class);
    }

    /**
     * @return HasMany<SupportTicketRead, $this>
     */
    public function reads(): HasMany
    {
        return $this->hasMany(SupportTicketRead::class);
    }

    /**
     * @return HasMany<SupportTicketFeedback, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(SupportTicketFeedback::class);
    }

    /**
     * Whether a partner may still reopen it: a resolved ticket, or a closed one
     * inside the configured window.
     */
    public function canBeReopenedByPartner(): bool
    {
        $windowDays = (int) config('support.reopen_window_days', 7);
        $since = $this->closed_at ?? $this->resolved_at;

        if (! in_array($this->status, [SupportTicketStatus::Resolved, SupportTicketStatus::Closed], true)) {
            return false;
        }

        return $since === null || $since->greaterThan(CarbonImmutable::now()->subDays($windowDays));
    }
}
