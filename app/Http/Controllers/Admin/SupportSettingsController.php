<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Queries\SupportStaffDirectory;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Support departments, who is in them, and which department each category
 * routes to. `support.manage_settings`. Nothing here is ever deleted:
 * departments and categories that tickets point at are switched off instead.
 */
class SupportSettingsController extends Controller
{
    public function __construct(protected RecordAuditLog $audit) {}

    public function index(Request $request, SupportStaffDirectory $staff): Response
    {
        $this->authorize($request);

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
            'agents' => $staff->agents(),
            'relatedKinds' => SupportCategory::RELATED_KINDS,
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
    protected function record(User $actor, string $action, int $id, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: $action === 'support.category_updated' ? SupportCategory::class : SupportDepartment::class,
            auditableId: $id,
            before: $before,
            after: $after,
            module: 'support',
        ));
    }
}
