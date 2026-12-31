<?php

namespace App\Http\Controllers\Admin;

use App\Domain\SupportTicket\Actions\BulkUpdateSupportTickets;
use App\Domain\SupportTicket\Actions\ChangeSupportTicketStatus;
use App\Domain\SupportTicket\Actions\EditSupportMessage;
use App\Domain\SupportTicket\Actions\PostSupportMessage;
use App\Domain\SupportTicket\Actions\RouteSupportTicket;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Domain\SupportTicket\Models\SupportSavedReply;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\Queries\SupportAttachmentResponse;
use App\Domain\SupportTicket\Queries\SupportPartnerPanel;
use App\Domain\SupportTicket\Queries\SupportStaffDirectory;
use App\Domain\SupportTicket\Queries\SupportTicketList;
use App\Domain\SupportTicket\Queries\SupportTicketThread;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Feedback\BulkActionToast;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Banij's support queue. A member of staff sees the tickets of their own
 * departments and those assigned to them; `support.assign` sees all. A ticket
 * outside that is a 404.
 */
class SupportTicketController extends Controller
{
    public function __construct(protected SupportTicketAccess $access) {}

    public function index(Request $request, SupportTicketList $list, SupportStaffDirectory $staff): Response
    {
        $user = $this->staff($request);

        $filters = [
            'search' => mb_substr(trim($request->string('search')->toString()), 0, 60) ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'category' => $request->string('category')->toString() ?: null,
            'department' => $request->string('department')->toString() ?: null,
            'assignee' => $request->string('assignee')->toString() ?: null,
            'priority' => $request->string('priority')->toString() ?: null,
            'unread' => $request->boolean('unread'),
            'from' => $this->date($request->string('from')->toString()),
            'to' => $this->date($request->string('to')->toString()),
            'sort' => $request->string('sort')->toString() === 'created' ? 'created' : 'activity',
        ];

        return Inertia::render('admin/support/index', [
            'tickets' => $list->forStaff($user, $filters),
            'counts' => $list->staffCounts($user),
            'filters' => $filters,
            'options' => $this->options($staff),
            'can' => [
                'settings' => $user->can('support.manage_settings'),
                'signature' => $user->can('support.create'),
            ],
        ]);
    }

    public function show(Request $request, string $ticket, SupportTicketThread $thread, SupportStaffDirectory $staff, SupportPartnerPanel $partner): Response
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);

        $record->reads()->updateOrCreate(['user_id' => $user->id], ['last_read_at' => CarbonImmutable::now()]);

        return Inertia::render('admin/support/show', [
            ...$thread->forStaff($record, $user),
            // The partner beside the conversation, with a way into their account.
            'partner' => $partner->for($record, $user),
            'me' => $user->public_id,
            'options' => $this->options($staff),
            'can' => [
                'reply' => $this->access->staffMayReply($user, $record),
                'edit' => $this->access->staffMayEdit($user, $record),
                'assign' => $this->access->staffMayAssign($user, $record),
                'transfer' => $this->access->staffMayTransfer($user, $record),
            ],
            'limits' => [
                'max_files' => (int) config('support.attachments.max_files'),
                'accept' => implode(',', array_keys((array) config('support.attachments.mime_types'))),
            ],
            'deliveries' => $this->deliveries($record),
            // The team's saved replies and this agent's own, for "/" in the reply box.
            'saved_replies' => $user->can('support.create')
                ? SupportSavedReply::query()->availableTo($user)->orderBy('title')->get()
                    ->map(fn (SupportSavedReply $reply) => SupportSavedReplyController::row($reply))->values()->all()
                : [],
            'me_name' => $user->name,
        ]);
    }

    /**
     * Every email and text this ticket sent the partner side, newest first,
     * with how each went (a text's own outcome comes from the SMS log).
     *
     * @return list<array<string, mixed>>
     */
    protected function deliveries(SupportTicket $ticket): array
    {
        return array_values(SupportNotificationDelivery::query()
            ->where('support_ticket_id', $ticket->id)
            ->with(['user:id,name', 'supplier:id,business_name', 'agent:id,name', 'sms'])
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(function (SupportNotificationDelivery $delivery) {
                $status = $delivery->effectiveStatus();

                return [
                    'id' => $delivery->public_id,
                    'channel' => $delivery->channel,
                    'channel_label' => __('support.deliveries.channels.'.$delivery->channel),
                    'kind' => __('support.deliveries.kinds.'.$delivery->kind->value),
                    'recipient_name' => $delivery->user->name ?? $delivery->supplier?->business_name,
                    'recipient' => $delivery->recipient,
                    'agent' => $delivery->agent?->name,
                    'status' => $status->value,
                    'status_label' => __('support.deliveries.statuses.'.$status->value),
                    'tone' => $status->tone(),
                    'attempts' => $delivery->attempts,
                    'error' => $delivery->effectiveError(),
                    'at' => ($delivery->sent_at ?? $delivery->failed_at ?? $delivery->created_at)->toIso8601String(),
                ];
            })
            ->all());
    }

    public function reply(Request $request, string $ticket, PostSupportMessage $post): RedirectResponse
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);
        abort_unless($this->access->staffMayReply($user, $record), 403);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:10000', 'required_without:attachments'],
            'internal' => ['boolean'],
            'then' => ['nullable', Rule::in([SupportTicketStatus::InProgress->value, SupportTicketStatus::AwaitingReply->value, SupportTicketStatus::Resolved->value])],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        try {
            $post->asStaff(
                $user,
                $record,
                (string) ($validated['body'] ?? ''),
                (bool) ($validated['internal'] ?? false),
                $this->files($request),
                filled($validated['then'] ?? null) ? SupportTicketStatus::from($validated['then']) : null,
            );
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', ($validated['internal'] ?? false) ? __('support.flash.noted') : __('support.flash.replied'));
    }

    /**
     * New words for a message the agent sent themselves (D157). A colleague's,
     * a partner's or a vendor's is refused.
     */
    public function editMessage(Request $request, string $ticket, string $message, EditSupportMessage $edit): RedirectResponse
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);
        /** @var SupportTicketMessage $written */
        $written = $record->messages()->where('public_id', $message)->firstOrFail();
        abort_unless($this->access->staffMayEditMessage($user, $record, $written), 403);

        $validated = $request->validate(['body' => ['nullable', 'string', 'max:10000']]);

        try {
            $edit->handle($user, $written, (string) ($validated['body'] ?? ''));
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.message_edited'));
    }

    public function status(Request $request, string $ticket, ChangeSupportTicketStatus $status): RedirectResponse
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);
        abort_unless($this->access->staffMayEdit($user, $record), 403);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(SupportTicketStatus::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
            'resolution_summary' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $status->byStaff($user, $record, SupportTicketStatus::from($validated['status']), $validated['reason'] ?? null, $validated['resolution_summary'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.status'));
    }

    public function assign(Request $request, string $ticket, RouteSupportTicket $route): RedirectResponse
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);
        abort_unless($this->access->staffMayTransfer($user, $record), 403);

        $validated = $request->validate([
            'department' => ['nullable', 'string', 'max:40'],
            'assigned_to' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $department = filled($validated['department'] ?? null)
            ? SupportDepartment::query()->where('public_id', $validated['department'])->first()
            : null;
        $agent = filled($validated['assigned_to'] ?? null)
            ? User::query()->where('public_id', $validated['assigned_to'])->first()
            : null;

        if ((filled($validated['department'] ?? null) && $department === null) || (filled($validated['assigned_to'] ?? null) && $agent === null)) {
            throw ValidationException::withMessages(['assigned_to' => __('support.errors.agent')]);
        }

        try {
            if ($department === null && $agent === null) {
                $route->unassign($user, $record, $validated['reason'] ?? null);
            } else {
                $route->assign($user, $record, $department, $agent, $validated['reason'] ?? null);
            }
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.assigned'));
    }

    public function priority(Request $request, string $ticket, RouteSupportTicket $route): RedirectResponse
    {
        $user = $this->staff($request);
        $record = $this->ticket($user, $ticket);
        abort_unless($this->access->staffMayEdit($user, $record), 403);

        $validated = $request->validate([
            'priority' => ['required', Rule::enum(SupportTicketPriority::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $route->priority($user, $record, SupportTicketPriority::from($validated['priority']), $validated['reason'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.priority'));
    }

    /**
     * One change to the tickets selected in the queue: their status, the agent
     * they are assigned to, or their priority. Each ticket is changed as it would
     * be on its own page; the page is told how many changed, how many were
     * already that way, and which were refused and why.
     */
    public function bulk(Request $request, BulkUpdateSupportTickets $bulk): RedirectResponse
    {
        $user = $this->staff($request);

        $validated = $request->validate([
            'tickets' => ['required', 'array', 'min:1', 'max:'.BulkUpdateSupportTickets::MAX],
            'tickets.*' => ['required', 'string', 'max:40'],
            'action' => ['required', Rule::in(['status', 'assign', 'priority'])],
            'status' => ['required_if:action,status', 'nullable', Rule::enum(SupportTicketStatus::class)],
            'resolution_summary' => ['nullable', 'string', 'max:5000'],
            // An agent's public id, or "none" to unassign.
            'assigned_to' => ['required_if:action,assign', 'nullable', 'string', 'max:40'],
            'priority' => ['required_if:action,priority', 'nullable', Rule::enum(SupportTicketPriority::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var list<string> $ids */
        $ids = array_values($validated['tickets']);
        $reason = $validated['reason'] ?? null;

        if ($validated['action'] === 'status') {
            $to = SupportTicketStatus::from($validated['status']);

            // Asked once for them all, as a resolution is on one ticket.
            if ($to === SupportTicketStatus::Resolved && blank($validated['resolution_summary'] ?? null)) {
                throw ValidationException::withMessages(['resolution_summary' => __('support.errors.resolution_required')]);
            }

            $result = $bulk->status($user, $ids, $to, $reason, $validated['resolution_summary'] ?? null);
            $toast = BulkActionToast::make('support.bulk.status', $result['changed'], $result['unchanged'], $result['refused'], ['status' => $to->label()]);
        } elseif ($validated['action'] === 'assign') {
            $agent = $validated['assigned_to'] === 'none'
                ? null
                : User::query()->where('public_id', $validated['assigned_to'])->first();

            if ($validated['assigned_to'] !== 'none' && $agent === null) {
                throw ValidationException::withMessages(['assigned_to' => __('support.errors.agent')]);
            }

            $result = $bulk->assign($user, $ids, $agent, $reason);
            $toast = $agent === null
                ? BulkActionToast::make('support.bulk.unassigned', $result['changed'], $result['unchanged'], $result['refused'])
                : BulkActionToast::make('support.bulk.assigned', $result['changed'], $result['unchanged'], $result['refused'], ['agent' => $agent->name]);
        } else {
            $priority = SupportTicketPriority::from($validated['priority']);
            $result = $bulk->priority($user, $ids, $priority, $reason);
            $toast = BulkActionToast::make('support.bulk.priority', $result['changed'], $result['unchanged'], $result['refused'], ['priority' => $priority->label()]);
        }

        Inertia::flash(['toast' => $toast]);

        return back();
    }

    public function attachment(Request $request, string $ticket, string $attachment, SupportAttachmentResponse $response): HttpResponse
    {
        $user = $this->staff($request);

        return $response->for($this->ticket($user, $ticket), $attachment, staff: true, download: $request->boolean('download'));
    }

    protected function staff(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->access->isStaff($user), 403);

        return $user;
    }

    protected function ticket(User $user, string $publicId): SupportTicket
    {
        /** @var SupportTicket */
        return $this->access->scopeForStaff(SupportTicket::query(), $user)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    protected function options(SupportStaffDirectory $staff): array
    {
        return [
            'statuses' => array_map(fn (SupportTicketStatus $status) => ['value' => $status->value, 'label' => $status->label()], SupportTicketStatus::cases()),
            'priorities' => array_map(fn (SupportTicketPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()], SupportTicketPriority::cases()),
            'categories' => SupportCategory::query()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => ['value' => $category->public_id, 'label' => $category->displayName()])->values()->all(),
            'departments' => SupportDepartment::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (SupportDepartment $department) => ['value' => $department->public_id, 'label' => $department->name])->values()->all(),
            'agents' => $staff->agents(),
        ];
    }

    protected function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * @return list<UploadedFile>
     */
    protected function files(Request $request): array
    {
        $files = $request->file('attachments', []);

        return array_values(is_array($files) ? $files : [$files]);
    }
}
