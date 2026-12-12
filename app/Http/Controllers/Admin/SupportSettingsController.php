<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Queries\SupportStaffDirectory;
use App\Domain\SupportTicket\SupportAutoAssign;
use App\Domain\SupportTicket\SupportNotificationSettings;
use App\Domain\SupportTicket\SupportSignatures;
use App\Http\Controllers\Controller;
use App\Integrations\Sms\SmsProviderManager;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Support departments, who is in them, and which department each category
 * routes to; what partners are told when their tickets change, and how the
 * emails are signed. `support.manage_settings`. Nothing here is ever deleted:
 * departments and categories that tickets point at are switched off instead.
 */
class SupportSettingsController extends Controller
{
    public function __construct(protected RecordAuditLog $audit) {}

    public function index(
        Request $request,
        SupportStaffDirectory $staff,
        SupportNotificationSettings $notifications,
        SupportSignatures $signatures,
        SmsProviderManager $sms,
        SmsEventSwitch $smsEvents,
        SupportAutoAssign $autoAssign,
    ): Response {
        $this->authorize($request);

        $agents = $staff->agents();
        $people = User::query()->whereIn('public_id', array_column($agents, 'value'))->get()->keyBy('public_id');

        return Inertia::render('admin/support/settings', [
            'departments' => SupportDepartment::query()->with('members:id,public_id,name')->orderBy('name')->get()
                ->map(fn (SupportDepartment $department) => [
                    'id' => $department->public_id,
                    'name' => $department->name,
                    'description' => $department->description,
                    'is_active' => $department->is_active,
                    'members' => $department->members->map(fn (User $user) => ['value' => $user->public_id, 'label' => $user->name])->values()->all(),
                ])->values()->all(),
            'categories' => SupportCategory::query()->with('department')->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => [
                    'id' => $category->public_id,
                    'name' => $category->name,
                    'name_bn' => $category->name_bn,
                    'department' => $category->department?->public_id,
                    'related_kinds' => $category->relatedKinds(),
                    'is_active' => $category->is_active,
                ])->values()->all(),
            'agents' => $agents,
            // New tickets straight to the least busy agent; who is taking them.
            'assignment' => ['automatic' => $autoAssign->enabled()],
            'relatedKinds' => SupportCategory::RELATED_KINDS,
            // Not `notifications`: that name is the header bell's shared prop, and a page prop would replace it.
            'partner_notifications' => [
                'sms' => $notifications->smsEnabled(),
                'sms_provider_enabled' => $sms->isEnabled(),
                'sms_event_enabled' => $smsEvents->isSwitchedOn(SmsEvent::SupportTicketUpdate->value),
            ],
            'signatures' => [
                ...$signatures->parts(),
                'stored_company' => $notifications->storedSignature() ?? '',
                'built_in' => $notifications->builtInSignature(),
                'agents' => array_values(array_filter(array_map(function (array $agent) use ($people, $signatures) {
                    $user = $people->get($agent['value']);

                    return $user instanceof User ? [
                        'id' => $agent['value'],
                        'name' => $agent['label'],
                        'email' => $agent['email'],
                        'role' => $agent['note'],
                        'profile' => $signatures->profileOf($user),
                        'preview' => $signatures->for($user),
                    ] : null;
                }, $agents))),
            ],
        ]);
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        $actor = $this->authorize($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('support_departments', 'name')],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $department = SupportDepartment::query()->create([
            'key' => Str::slug($validated['name'], '_').'_'.Str::lower(Str::random(4)),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => true,
        ]);

        $this->record($actor, 'support.department_created', $department->id, null, ['name' => $department->name]);

        return back()->with('success', __('support.flash.settings_saved'));
    }

    public function updateDepartment(Request $request, string $department, SupportStaffDirectory $staff): RedirectResponse
    {
        $actor = $this->authorize($request);
        $record = SupportDepartment::query()->where('public_id', $department)->firstOrFail();

        $agentIds = array_column($staff->agents(), 'value');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('support_departments', 'name')->ignore($record->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
            'members' => ['array'],
            'members.*' => ['string', Rule::in($agentIds)],
        ]);

        $before = ['name' => $record->name, 'is_active' => $record->is_active, 'members' => $record->members()->pluck('public_id')->sort()->values()->all()];

        $record->forceFill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? $record->is_active),
        ])->save();

        $memberIds = User::query()->whereIn('public_id', $validated['members'] ?? [])->pluck('id')->all();
        $record->members()->sync($memberIds);

        /** @var list<string> $members */
        $members = $validated['members'] ?? [];
        sort($members);

        $this->record($actor, 'support.department_updated', $record->id, $before, [
            'name' => $record->name,
            'is_active' => $record->is_active,
            'members' => $members,
        ]);

        return back()->with('success', __('support.flash.settings_saved'));
    }

    public function updateCategory(Request $request, string $category): RedirectResponse
    {
        $actor = $this->authorize($request);
        $record = SupportCategory::query()->where('public_id', $category)->firstOrFail();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', Rule::exists('support_departments', 'public_id')],
            'related_kinds' => ['array'],
            'related_kinds.*' => ['string', Rule::in(SupportCategory::RELATED_KINDS)],
            'is_active' => ['boolean'],
        ]);

        $before = $record->only(['name', 'name_bn', 'support_department_id', 'related_kinds', 'is_active']);

        $record->forceFill([
            'name' => $validated['name'],
            'name_bn' => $validated['name_bn'] ?? null,
            'support_department_id' => filled($validated['department'] ?? null)
                ? SupportDepartment::query()->where('public_id', $validated['department'])->value('id')
                : null,
            'related_kinds' => array_values(array_unique($validated['related_kinds'] ?? [])),
            'is_active' => (bool) ($validated['is_active'] ?? $record->is_active),
        ])->save();

        $this->record($actor, 'support.category_updated', $record->id, $before, $record->only(['name', 'name_bn', 'support_department_id', 'related_kinds', 'is_active']));

        return back()->with('success', __('support.flash.settings_saved'));
    }

    /**
     * Email always goes; this only switches the text messages on or off.
     */
    public function updateNotifications(Request $request, SupportNotificationSettings $notifications): RedirectResponse
    {
        $actor = $this->authorize($request);

        $validated = $request->validate(['sms' => ['required', 'boolean']]);

        $before = $notifications->smsEnabled();
        $notifications->setSmsEnabled((bool) $validated['sms'], $actor->id);

        $this->record($actor, 'support.notifications_updated', null, ['sms' => $before], ['sms' => (bool) $validated['sms']]);

        return back()->with('success', __('support.flash.notifications_saved'));
    }

    /**
     * Automatic assignment on or off, and the agents taking new tickets. An
     * agent left out of `taking` is away and is skipped until switched back.
     */
    public function updateAssignment(Request $request, SupportStaffDirectory $staff, SupportAutoAssign $autoAssign): RedirectResponse
    {
        $actor = $this->authorize($request);

        $agentIds = array_column($staff->agents(), 'value');

        $validated = $request->validate([
            'automatic' => ['required', 'boolean'],
            'taking' => ['array'],
            'taking.*' => ['string', Rule::in($agentIds)],
        ]);

        /** @var list<string> $taking */
        $taking = $validated['taking'] ?? [];
        $away = array_values(array_diff($agentIds, $taking));
        $before = ['automatic' => $autoAssign->enabled(), 'away' => $autoAssign->away()];

        $autoAssign->save((bool) $validated['automatic'], $away, $actor->id);

        $this->record($actor, 'support.assignment_updated', null, $before, ['automatic' => (bool) $validated['automatic'], 'away' => $away]);

        return back()->with('success', __('support.flash.settings_saved'));
    }

    public function updateCompanySignature(Request $request, SupportNotificationSettings $notifications): RedirectResponse
    {
        $actor = $this->authorize($request);

        $validated = $request->validate(['signature' => ['nullable', 'string', 'max:1000']]);

        $before = $notifications->storedSignature();
        $notifications->setCompanySignature($validated['signature'] ?? null, $actor->id);

        $this->record($actor, 'support.signature_updated', null, ['company' => $before], ['company' => $notifications->storedSignature()]);

        return back()->with('success', __('support.flash.signature_saved'));
    }

    /**
     * An agent's signature, kept for them. Only people who can work tickets
     * have one.
     */
    public function updateAgentSignature(Request $request, string $agent, SupportStaffDirectory $staff, SupportSignatures $signatures): RedirectResponse
    {
        $actor = $this->authorize($request);

        abort_unless(in_array($agent, array_column($staff->agents(), 'value'), true), 404);
        $user = User::query()->where('public_id', $agent)->firstOrFail();

        $change = $signatures->save($user, $request->validate(self::signatureRules()), $actor);

        $this->record($actor, 'support.agent_signature_updated', null, $change['before'], [...$change['after'], 'agent' => $user->public_id]);

        return back()->with('success', __('support.flash.signature_saved'));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function signatureRules(): array
    {
        return [
            'full_name' => ['nullable', 'string', 'max:120'],
            'designation' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:120'],
            'custom_signature' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function authorize(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can('support.manage_settings'), 403);

        return $user;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    protected function record(User $actor, string $action, ?int $id, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: match (true) {
                $id === null => null,
                $action === 'support.category_updated' => SupportCategory::class,
                default => SupportDepartment::class,
            },
            auditableId: $id,
            before: $before,
            after: $after,
            module: 'support',
        ));
    }
}
