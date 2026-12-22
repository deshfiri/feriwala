<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\DeletionAuthority;
use App\Domain\Account\Enums\DeletionRequestStatus;
use App\Domain\Account\Models\AccountDeletionRequest;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Past requests to have an account erased (§5.3), kept as history.
 *
 * Banij no longer erases or deletes accounts (config/accounts.php): an account
 * that should stop is deactivated by authorised staff, keeping every record.
 * These screens only show what was asked before that rule, to the same people
 * as before — `account.delete` for people and partners, `supplier.delete` for
 * Suppliers.
 */
class DeletionRequestController extends Controller
{
    public function __construct(protected DeletionAuthority $authority) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $mayPeople = $this->may($actor, PermissionModule::Account);
        $maySuppliers = $this->may($actor, PermissionModule::Supplier);

        abort_unless($mayPeople || $maySuppliers, 403);

        $status = $request->string('status')->toString();
        $search = $request->string('search')->toString();

        $requests = AccountDeletionRequest::query()
            ->with(['user:id,public_id,name,email', 'supplier:id,public_id,business_name,reference'])
            ->where(function ($query) use ($mayPeople, $maySuppliers) {
                $mayPeople && $query->orWhereNotNull('user_id');
                $maySuppliers && $query->orWhereNotNull('supplier_id');
            })
            // Every request by default: this is history now, not a queue.
            ->when(in_array($status, array_map(fn (DeletionRequestStatus $s) => $s->value, DeletionRequestStatus::cases()), true), fn ($query) => $query->where('status', $status))
            // The person by name, email or mobile; the vendor by anything they are known by.
            ->tap(fn (Builder $query) => Search::in($query, $search, [
                Search::custom(whole: fn (AnyBuilder $any, string $typed) => $any->orWhereIn(
                    'account_deletion_requests.user_id',
                    User::query()->select('users.id')->tap(fn (Builder $users) => Search::in($users, $typed, [
                        Search::text('users.name'),
                        Search::text('users.email'),
                        Search::phone('users.mobile'),
                    ])),
                )),
                Search::vendor('account_deletion_requests.supplier_id'),
            ]))
            ->orderBy('requested_at')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (AccountDeletionRequest $deletion) => $this->row($deletion));

        return Inertia::render('admin/deletions/index', [
            'requests' => $requests,
            'statuses' => array_map(fn (DeletionRequestStatus $s) => ['value' => $s->value, 'label' => __('deletion.status.'.$s->value)], DeletionRequestStatus::cases()),
        ]);
    }

    public function show(Request $request, AccountDeletionRequest $deletionRequest): Response
    {
        $actor = $this->actor($request);
        $this->authoriseView($actor, $deletionRequest);

        $subject = $deletionRequest->subject();
        abort_if($subject === null, 404);

        return Inertia::render('admin/deletions/show', [
            'request' => $this->row($deletionRequest) + [
                'reason' => $deletionRequest->reason,
                'decision_note' => $deletionRequest->decision_note,
            ],
            // History only: Banij no longer erases or deletes accounts.
            'notice' => __('deletion.admin.history_only'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(AccountDeletionRequest $deletion): array
    {
        $supplier = $deletion->supplier;
        $user = $deletion->user;

        return [
            'id' => $deletion->public_id,
            'kind' => $deletion->isForSupplier() ? 'supplier' : ($user !== null && $this->authority->isPlatformStaff($user) ? 'platform_staff' : ($user !== null && BusinessAccount::query()->where('owner_id', $user->id)->exists() ? 'partner' : 'member')),
            'name' => $supplier instanceof Supplier ? $supplier->business_name : $user?->name,
            'email' => $user instanceof User ? $user->email : $supplier?->reference,
            'status' => $deletion->status->value,
            'status_label' => __('deletion.status.'.$deletion->status->value),
            'requested_at' => $deletion->requested_at->toIso8601String(),
            'waiting_days' => (int) $deletion->requested_at->startOfDay()->diffInDays(now()->startOfDay()),
        ];
    }

    protected function authoriseView(User $actor, AccountDeletionRequest $deletion): void
    {
        abort_unless($this->may($actor, $deletion->isForSupplier() ? PermissionModule::Supplier : PermissionModule::Account), 403);
    }

    protected function may(User $actor, PermissionModule $module): bool
    {
        return $actor->can(PermissionCatalogue::name($module, PermissionAction::Delete));
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
