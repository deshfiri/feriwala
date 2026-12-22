<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Actions\AssignPlatformRole;
use App\Domain\Access\Actions\InvitePlatformStaff;
use App\Domain\Access\Actions\ManageStaffChangeRequest;
use App\Domain\Access\Actions\ManageStaffLogin;
use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffDecision;
use App\Domain\Access\Models\Role;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Access\Queries\PlatformStaffDirectory;
use App\Domain\Access\StaffAuthority;
use App\Domain\Account\Actions\ChangeIdentityAccess;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Policies\UserPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use App\Support\Localization\PhoneInput;
use App\Support\Security\SignInPortal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Platform staff management: viewing, inviting, role assignment, and
 * sign-in status changes (activate/suspend/deactivate) for the identities
 * {@see PlatformStaffDirectory} defines -- a `User` with no business
 * account membership at all (D23).
 *
 * Every safety guard lives in {@see InvitePlatformStaff},
 * {@see AssignPlatformRole}, {@see ChangeIdentityAccess} and
 * {@see UserPolicy}, not here -- this controller only validates the
 * request shape and turns an action's own refusal into a form error, the
 * same way {@see IdentityAccessController} already does for locking a
 * login.
 *
 * Sign-in status changes (activate/suspend/deactivate) share one
 * authorization ability, {@see UserPolicy::manageStaffAccess()}, rather
 * than a new one per status: the question ("may this actor change whose
 * sign-in status") and its two rules (nobody changes their own, only a
 * Super Admin touches a Super Admin) are identical whichever of the four
 * {@see UserStatus} states is the target. It is
 * deliberately not `UserPolicy::lock()` -- that ability governs a
 * *business owner's* identity, gated on `account.edit`, and reusing it here
 * would mean holding `access.manage_staff` (Platform Staff management) accidentally
 * also granted the power to lock a business owner's login.
 *
 * Whose login the actor may change is {@see StaffAuthority}'s. One Super
 * Admin suspending, closing or re-roling another does not change anything
 * here: it files a {@see StaffChangeRequest} for that person to approve.
 */
class PlatformStaffController extends Controller
{
    public const PER_PAGE = 25;

    /** How recently a password must have been confirmed to approve a change to your own login. */
    public const APPROVAL_PASSWORD_SECONDS = 300;

    public function __construct(
        protected StaffAuthority $authority,
        protected ManageStaffChangeRequest $requests,
    ) {}

    public function index(Request $request, PlatformStaffDirectory $directory): Response
    {
        $this->authorizeView($request);

        $search = $request->string('search')->toString();

        $staff = $directory->builder($search)
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (User $user) => $this->summary($user));

        return Inertia::render('admin/staff/index', [
            'staff' => $staff,
            'filters' => ['search' => $search],
            'can' => ['invite' => $this->actor($request)->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::ManageStaff))],
        ]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::ManageStaff)), 403);

        return Inertia::render('admin/staff/create', [
            'roles' => $this->availableRoles($actor),
            'dialling_codes' => app(InternationalMobile::class)->options(),
            'sign_in_address' => route('admin.login'),
        ]);
    }

    public function store(Request $request, InvitePlatformStaff $action): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::ManageStaff)), 403);

        // A country and a number from the phone field, read into E.164.
        PhoneInput::normalise($request, ['mobile' => 'mobile_country']);

        /** @var array{name: string, email: string, mobile: ?string, roles: list<string>, reason: string, sign_in?: string, password?: ?string} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'mobile' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9][0-9]{7,14}$/', Rule::unique(User::class, 'mobile')],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in($this->assignableRoleNames())],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'sign_in' => ['nullable', 'string', Rule::in(['invite', 'password'])],
            'password' => ['exclude_unless:sign_in,password', 'required', 'string', Password::default(), 'confirmed'],
        ]);

        $password = $validated['password'] ?? null;

        try {
            $user = $action->handle(
                actor: $actor,
                name: $validated['name'],
                email: $validated['email'],
                mobile: $validated['mobile'] ?? null,
                roleNames: $validated['roles'],
                reason: $validated['reason'],
                password: $password,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['roles' => $exception->getMessage()]);
        }

        return redirect()
            ->route('admin.staff.show', $user->public_id)
            ->with('success', $password === null
                ? __('access.staff.invited')
                : __('access.staff.created_with_password', ['address' => route('admin.login')]));
    }

    public function show(Request $request, User $user): Response
    {
        $this->authorizeView($request);
        $this->abortIfNotPlatformStaff($user);

        $actor = $this->actor($request);
        $mayManageStaff = $actor->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::ManageStaff));
        $roleDecision = $this->authority->decide($actor, $user, StaffChange::ChangeRoles);
        $statusDecision = $this->authority->decide($actor, $user, StaffChange::Suspend);

        return Inertia::render('admin/staff/show', [
            'staffMember' => $this->summary($user),
            'permissionGroups' => PermissionCatalogue::groupedByModule($user->getAllPermissions()->pluck('name')->all()),
            'roles' => $this->availableRoles($actor),
            'assignedRoles' => $user->getRoleNames()->values(),
            'dialling_codes' => app(InternationalMobile::class)->options(),
            'can' => [
                'editDetails' => $this->authority->decide($actor, $user, StaffChange::EditDetails) === StaffDecision::Allowed,
                'changePassword' => $this->authority->decide($actor, $user, StaffChange::ChangePassword) === StaffDecision::Allowed,
                'remove' => $this->authority->decide($actor, $user, StaffChange::Remove) === StaffDecision::Allowed,
                'manageRoles' => $mayManageStaff && $roleDecision !== StaffDecision::Refused,
                'manageStatus' => $mayManageStaff && $statusDecision !== StaffDecision::Refused,
                'resendInvite' => $mayManageStaff && $roleDecision === StaffDecision::Allowed,
            ],
            // One Super Admin changing another: the forms file a request instead.
            'needsApproval' => $statusDecision === StaffDecision::NeedsApproval,
            'protection' => $this->authority->refusal($actor, $user, StaffChange::Suspend),
            'requests' => $this->openRequests($user, $actor),
        ]);
    }

    public function updateRoles(Request $request, User $user, AssignPlatformRole $action): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->abortIfNotPlatformStaff($user);

        Gate::authorize('assignRole', $user);
        $decision = $this->decisionOrAbort($actor, $user, StaffChange::ChangeRoles);

        /** @var array{roles: list<string>, reason: string} $validated */
        $validated = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in($this->assignableRoleNames())],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        if ($decision === StaffDecision::NeedsApproval) {
            return $this->fileRequest($actor, $user, StaffChange::ChangeRoles, $validated['reason'], 'roles', $validated['roles']);
        }

        $signsInElsewhere = SignInPortal::for($user) !== SignInPortal::Admin;

        try {
            $action->handle(
                subject: $user,
                actor: $actor,
                roleNames: $validated['roles'],
                reason: $validated['reason'],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['roles' => $exception->getMessage()]);
        }

        return back()->with('success', $signsInElsewhere
            ? __('access.staff.first_role', ['address' => route('admin.login')])
            : __('access.staff.roles_updated'));
    }

    public function resendInvite(Request $request, User $user, InvitePlatformStaff $action): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->abortIfNotPlatformStaff($user);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::ManageStaff)), 403);
        // A reset link is a way into the login; only someone who may change it sends one.
        abort_unless($this->authority->decide($actor, $user, StaffChange::ChangeRoles) === StaffDecision::Allowed, 403);

        $action->sendInvite($user);

        return back()->with('success', __('access.staff.invite_resent'));
    }

    public function activate(Request $request, User $user, ChangeIdentityAccess $action): RedirectResponse
    {
        return $this->applyStatusChange($request, $user, StaffChange::Activate, function (string $reason) use ($request, $user, $action) {
            $user->identity_status->isTerminal()
                ? throw new InvalidArgumentException(__('access.staff.cannot_reactivate_closed'))
                : $action->unlock($user, $this->actor($request), $reason);
        }, __('access.staff.activated'));
    }

    public function suspend(Request $request, User $user, ChangeIdentityAccess $action): RedirectResponse
    {
        return $this->applyStatusChange($request, $user, StaffChange::Suspend, fn (string $reason) => $action->suspend($user, $this->actor($request), $reason), __('access.staff.suspended'));
    }

    public function deactivate(Request $request, User $user, ChangeIdentityAccess $action): RedirectResponse
    {
        return $this->applyStatusChange($request, $user, StaffChange::Deactivate, fn (string $reason) => $action->deactivate($user, $this->actor($request), $reason), __('access.staff.deactivated'));
    }

    /**
     * A staff member's name, email and mobile, changed by a Super Admin (D107).
     */
    public function updateDetails(Request $request, User $user, ManageStaffLogin $action): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->abortIfNotPlatformStaff($user);
        $this->decisionOrAbort($actor, $user, StaffChange::EditDetails);

        // A country and a number from the phone field, read into E.164.
        PhoneInput::normalise($request, ['mobile' => 'mobile_country']);

        /** @var array{name: string, email: string, mobile: ?string, reason: string} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($user->id)],
            'mobile' => ['nullable', 'string', 'max:20', 'regex:/^\+[1-9][0-9]{7,14}$/', Rule::unique(User::class, 'mobile')->ignore($user->id)],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $changed = $action->updateDetails($actor, $user, $validated['name'], $validated['email'], $validated['mobile'] ?? null, $validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', $changed === [] ? __('access.staff.nothing_changed') : __('access.staff.details_saved'));
    }

    /**
     * A new password for a staff member, set by a Super Admin (D107). They are
     * signed out everywhere.
     */
    public function updatePassword(Request $request, User $user, ManageStaffLogin $action): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->abortIfNotPlatformStaff($user);
        $this->decisionOrAbort($actor, $user, StaffChange::ChangePassword);

        /** @var array{password: string, reason: string} $validated */
        $validated = $request->validate([
            'password' => ['required', 'string', Password::default(), 'confirmed'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $action->changePassword($actor, $user, $validated['password'], $validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', __('access.staff.password_changed'));
    }

    /**
     * Delete a staff member, by a Super Admin (D107): closed for good and off
     * the list; their name stays only on what they did.
     */
    public function destroy(Request $request, User $user, ManageStaffLogin $action): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->abortIfNotPlatformStaff($user);
        $this->decisionOrAbort($actor, $user, StaffChange::Remove);

        /** @var array{reason: string} $validated */
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $action->remove($actor, $user, $validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return redirect()->route('admin.staff.index')->with('success', __('access.staff.removed', ['name' => $user->name]));
    }

    /**
     * @param  callable(string): void  $change
     */
    protected function applyStatusChange(Request $request, User $user, StaffChange $kind, callable $change, string $message): RedirectResponse
    {
        $this->abortIfNotPlatformStaff($user);

        Gate::authorize('manageStaffAccess', $user);
        $decision = $this->decisionOrAbort($this->actor($request), $user, $kind);

        /** @var array{reason: string} $validated */
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        if ($decision === StaffDecision::NeedsApproval) {
            return $this->fileRequest($this->actor($request), $user, $kind, $validated['reason'], 'reason');
        }

        try {
            $change($validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', $message);
    }

    /**
     * Every role offered on the staff-assignment form -- the fixed
     * twenty-one {@see PlatformRole} cases, plus any active (non-archived)
     * custom role Role and Permission management has created. A custom
     * role carrying a permission the actor does not hold is still listed
     * here; {@see AssignPlatformRole} is what actually enforces the
     * authority ceiling at grant time.
     *
     * @return array<int, array{key: string, label: string}>
     */
    protected function availableRoles(User $actor): array
    {
        $fixed = collect(PlatformRole::cases())
            /*
             * Super Admin and Admin are offered only to an actor who holds Super Admin
             * -- granting it is how a lesser role would make itself
             * unrestricted, so AssignPlatformRole refuses this at the
             * point of assignment regardless; leaving it out of the list
             * here is the UI half of the same rule, not the guard itself.
             */
            ->reject(fn (PlatformRole $role) => in_array($role, [PlatformRole::SuperAdmin, PlatformRole::Admin], true) && ! $actor->hasRole(PlatformRole::SuperAdmin->value))
            ->map(fn (PlatformRole $role) => ['key' => $role->value, 'label' => $role->label()]);

        $custom = Role::query()
            ->where('guard_name', 'web')
            ->where('is_system', false)
            ->whereNull('account_id')
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role) => ['key' => $role->name, 'label' => $role->name]);

        return $fixed->concat($custom)->values()->all();
    }

    /**
     * @return list<string>
     */
    protected function assignableRoleNames(): array
    {
        $fixed = array_map(fn (PlatformRole $role) => $role->value, PlatformRole::cases());

        $custom = Role::query()
            ->where('guard_name', 'web')
            ->where('is_system', false)
            ->whereNull('account_id')
            ->whereNull('archived_at')
            ->pluck('name')
            ->all();

        return array_values(array_merge($fixed, $custom));
    }

    /**
     * @return array{public_id: string, name: string, email: string, mobile: string|null, role_label: string|null, requires_two_factor: bool, two_factor_enabled: bool, identity_status: string, identity_status_label: string, identity_status_tone: string, last_login_at: string|null}
     */
    protected function summary(User $user): array
    {
        $role = collect(PlatformRole::cases())->first(fn (PlatformRole $role) => $user->hasRole($role->value));

        $roleLabel = $role?->label() ?? $user->getRoleNames()->first();

        return [
            'public_id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'role_label' => $roleLabel,
            'requires_two_factor' => $user->requiresTwoFactorAuthentication(),
            'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'identity_status' => $user->identity_status->value,
            'identity_status_label' => $user->identity_status->label(),
            'identity_status_tone' => $user->identity_status->tone(),
            'last_login_at' => $user->authenticatedSessions()->latest('id')->value('created_at')?->toIso8601String(),
        ];
    }

    /**
     * {@see StaffAuthority}'s answer, refusing with 403 when it refuses. The
     * policy already did this for everyone but a Super Admin, whom
     * `Gate::before` lets through.
     */
    protected function decisionOrAbort(User $actor, User $subject, StaffChange $change): StaffDecision
    {
        $decision = $this->authority->decide($actor, $subject, $change);

        abort_if($decision === StaffDecision::Refused, 403, (string) $this->authority->refusal($actor, $subject, $change));

        return $decision;
    }

    /**
     * @param  list<string>|null  $roles
     */
    protected function fileRequest(User $actor, User $subject, StaffChange $change, string $reason, string $errorField, ?array $roles = null): RedirectResponse
    {
        try {
            $this->requests->request($actor, $subject, $change, $reason, $roles);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$errorField => $exception->getMessage()]);
        }

        return back()->with('success', __('access.requests.sent', ['name' => $subject->name]));
    }

    /**
     * The changes waiting for this login's own approval, and what the viewer
     * may do about each.
     *
     * @return list<array<string, mixed>>
     */
    protected function openRequests(User $subject, User $viewer): array
    {
        return array_values(StaffChangeRequest::query()
            ->where('subject_id', $subject->id)
            ->open()
            ->with('requester:id,name')
            ->oldest()
            ->get()
            ->map(fn (StaffChangeRequest $request) => [
                'id' => $request->public_id,
                'change' => $request->change->value,
                'change_label' => __('access.requests.change.'.$request->change->value),
                'roles' => $request->roles === null ? null : $this->roleLabels($request->roles),
                'reason' => $request->reason,
                'requested_by' => $request->requester->name,
                'requested_at' => $request->created_at->toIso8601String(),
                'expires_at' => $request->expires_at->toIso8601String(),
                'can_decide' => $request->subject_id === $viewer->id,
                'can_withdraw' => $request->requester_id === $viewer->id,
            ])
            ->all());
    }

    /**
     * @param  list<string>  $roleNames
     * @return list<string>
     */
    protected function roleLabels(array $roleNames): array
    {
        return array_map(fn (string $name) => PlatformRole::tryFrom($name)?->label() ?? $name, $roleNames);
    }

    protected function abortIfNotPlatformStaff(User $user): void
    {
        // A deleted staff member is gone (D107): only their name stays, on what they did.
        abort_if($user->accountMembership()->exists() || $user->erased_at !== null, 404);
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }

    protected function authorizeView(Request $request): void
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Access, PermissionAction::View)), 403);
    }
}
