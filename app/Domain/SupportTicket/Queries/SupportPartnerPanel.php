<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Queries\AccountSubscription;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Policies\WalletPolicy;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Beside a ticket, the partner who raised it, so an agent can look into the
 * problem without leaving the conversation: who they are, how to reach them,
 * their websites, and one click to their account, orders, wallet, the record
 * the ticket is about, or their own dashboard. A link appears only when the
 * agent may open what it leads to.
 */
class SupportPartnerPanel
{
    public const RECENT_TICKETS = 5;

    public function __construct(
        protected SupportTicketAccess $access,
        protected AccountSubscription $subscriptions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(SupportTicket $ticket, User $viewer): array
    {
        if ($ticket->isVendors()) {
            return $this->forVendor($ticket, $viewer);
        }

        /** @var BusinessAccount $account */
        $account = $ticket->account()->with('owner')->firstOrFail();
        $owner = $account->owner;
        $package = $this->subscriptions->current($account);

        $mayAccount = Gate::forUser($viewer)->allows('viewDossier', $account);
        $mayOrders = Gate::forUser($viewer)->allows('viewAny', Order::class);
        $mayWebsites = Gate::forUser($viewer)->allows('viewAny', Website::class);
        $wallet = WalletPolicy::canViewAny($viewer)
            ? Wallet::query()->where('business_account_id', $account->id)->orderBy('id')->first(['id', 'public_id'])
            : null;

        $websites = Website::query()
            ->where('business_account_id', $account->id)
            ->orderBy('name')
            ->limit(5)
            ->get(['id', 'public_id', 'name', 'subdomain', 'domain', 'status']);

        return [
            'kind' => 'partner',
            'id' => $account->public_id,
            'name' => $account->name,
            'partner_number' => $account->partner_number,
            'status_label' => $account->status->label(),
            'status_tone' => $account->status->tone(),
            'account_type' => $account->account_type->label(),
            'package' => $package === null ? null : [
                'name' => $package['package'] ?? null,
                'status_label' => $package['status_label'] ?? null,
                'status_tone' => $package['status_tone'] ?? 'neutral',
                'expires_at' => $package['expires_at'] ?? null,
            ],
            'owner' => $owner === null ? null : [
                'name' => $owner->name,
                'email' => $account->business_email ?? $owner->email,
                'mobile' => $account->business_mobile ?? $owner->mobile,
            ],
            'websites' => $websites->map(fn (Website $website) => [
                'id' => $website->public_id,
                'name' => $website->name,
                'address' => $website->domain ?: $website->subdomain,
                'status' => $website->status->value,
                'status_label' => $website->status->label(),
                'url' => $mayWebsites ? route('admin.websites.show', $website->public_id) : null,
            ])->values()->all(),
            'counts' => [
                'orders' => Order::query()->where('business_account_id', $account->id)->count(),
                'open_tickets' => SupportTicket::query()
                    ->where('business_account_id', $account->id)
                    ->whereIn('status', ['open', 'in_progress', 'awaiting_reply'])
                    ->count(),
            ],
            'links' => [
                'account' => $mayAccount ? route('admin.accounts.show', $account->public_id) : null,
                'orders' => $mayOrders ? route('admin.orders.index', ['partner' => $account->public_id]) : null,
                'wallet' => $wallet !== null ? route('admin.wallets.show', $wallet->public_id) : null,
                'dashboard' => $owner !== null && ! $owner->is($viewer) && Gate::forUser($viewer)->allows('openDashboard', $account)
                    ? DashboardAccessController::partnerLink($account, $viewer)
                    : null,
            ],
            'related_url' => $this->relatedUrl($ticket, $viewer),
            'recent_tickets' => $this->access->scopeForStaff(SupportTicket::query(), $viewer)
                ->where('business_account_id', $account->id)
                ->whereKeyNot($ticket->id)
                ->latest('last_activity_at')
                ->limit(self::RECENT_TICKETS)
                ->get(['id', 'public_id', 'reference', 'subject', 'status', 'last_activity_at'])
                ->map(fn (SupportTicket $other) => [
                    'id' => $other->public_id,
                    'reference' => $other->reference,
                    'subject' => $other->subject,
                    'status_label' => $other->status->label(),
                    'status_tone' => $other->status->tone(),
                    'at' => $other->last_activity_at->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * The vendor behind a vendor's ticket (D137), in the same shape the card
     * reads: who it is, how to reach them, its page and its other tickets.
     *
     * @return array<string, mixed>
     */
    protected function forVendor(SupportTicket $ticket, User $viewer): array
    {
        /** @var Supplier $supplier */
        $supplier = $ticket->supplier()->firstOrFail();
        $gate = Gate::forUser($viewer);

        return [
            'kind' => 'vendor',
            'id' => $supplier->public_id,
            'name' => $supplier->business_name,
            'partner_number' => $supplier->reference,
            'status_label' => $supplier->status->label(),
            'status_tone' => $supplier->status->tone(),
            'account_type' => __('support.partner_panel.vendor'),
            'package' => null,
            'owner' => [
                'name' => (string) ($supplier->contact_person_name ?: $supplier->business_name),
                'email' => $supplier->email,
                'mobile' => $supplier->mobile,
            ],
            'websites' => [],
            'counts' => [
                'orders' => 0,
                'open_tickets' => SupportTicket::query()
                    ->where('supplier_id', $supplier->id)
                    ->whereIn('status', ['open', 'in_progress', 'awaiting_reply'])
                    ->count(),
            ],
            'links' => [
                'account' => $gate->allows('view', $supplier) ? route('admin.suppliers.show', $supplier->public_id) : null,
                'orders' => null,
                'wallet' => null,
                'dashboard' => $gate->allows('openDashboard', $supplier)
                    ? DashboardAccessController::supplierLink($supplier, $viewer)
                    : null,
            ],
            'related_url' => null,
            'recent_tickets' => $this->access->scopeForStaff(SupportTicket::query(), $viewer)
                ->where('supplier_id', $supplier->id)
                ->whereKeyNot($ticket->id)
                ->latest('last_activity_at')
                ->limit(self::RECENT_TICKETS)
                ->get(['id', 'public_id', 'reference', 'subject', 'status', 'last_activity_at'])
                ->map(fn (SupportTicket $other) => [
                    'id' => $other->public_id,
                    'reference' => $other->reference,
                    'subject' => $other->subject,
                    'status_label' => $other->status->label(),
                    'status_tone' => $other->status->tone(),
                    'at' => $other->last_activity_at->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /** The admin page of the order, website or payment the ticket is about. */
    protected function relatedUrl(SupportTicket $ticket, User $viewer): ?string
    {
        if ($ticket->related_kind === null || $ticket->related_id === null) {
            return null;
        }

        $gate = Gate::forUser($viewer);

        return match ($ticket->related_kind) {
            'order' => $gate->allows('viewAny', Order::class)
                && Order::query()->where('public_id', $ticket->related_id)->where('business_account_id', $ticket->business_account_id)->exists()
                ? route('admin.orders.show', $ticket->related_id) : null,
            'website' => $gate->allows('viewAny', Website::class)
                && Website::query()->where('public_id', $ticket->related_id)->where('business_account_id', $ticket->business_account_id)->exists()
                ? route('admin.websites.show', $ticket->related_id) : null,
            'payment' => BillingSettingsPolicy::canView($viewer)
                && Payment::query()->where('public_id', $ticket->related_id)->where('business_account_id', $ticket->business_account_id)->exists()
                ? route('admin.payments.show', $ticket->related_id) : null,
            default => null,
        };
    }
}
