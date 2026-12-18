<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Notification\Actions\ArchiveAnnouncement;
use App\Domain\Notification\Actions\PublishAnnouncement;
use App\Domain\Notification\Actions\SaveAnnouncement;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\AnnouncementDelivery;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\SafeHtml;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Admin → Notifications: what Banij tells its partners (Partner Notifications)
 * and its vendors (Vendor Notifications), each list managed on its own (owner,
 * 2026-12-18). A notification is an announcement, an important notice or a
 * general notification (a label only), kept as a draft, scheduled or published
 * at once by email, SMS and the bell, and archived out of the bell later.
 *
 * Reading needs `notification.view`; writing, publishing and archiving need
 * `notification.create`. Business identities never reach it, whatever they hold.
 */
class NotificationController extends Controller
{
    /** Longest SMS accepted: three parts of 160 plain characters. */
    public const SMS_MAX = 480;

    private const PER_PAGE = 10;

    public function index(Request $request, string $panel, PublishAnnouncement $publish): Response
    {
        $actor = $this->actorFor($request, PermissionAction::View);
        $side = $this->panel($panel);

        $status = AnnouncementStatus::tryFrom($request->string('status')->toString())?->value;
        $kind = AnnouncementKind::tryFrom($request->string('kind')->toString())?->value;
        $search = trim($request->string('search')->toString());

        $page = Announcement::query()
            ->for($side)
            ->with(['creator:id,name', 'editor:id,name'])
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('email_subject', 'ilike', $this->like($search))
                ->orWhere('sms_body', 'ilike', $this->like($search))))
            ->orderByRaw("case when status in ('draft', 'scheduled') then 0 else 1 end")
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $results = $this->results(array_values(array_map(fn (Announcement $one) => (int) $one->id, $page->items())));

        return Inertia::render('admin/notifications/index', [
            'panel' => $panel,
            // Not `notifications`: that name is the header bell's shared prop.
            'items' => $page->through(fn (Announcement $one) => $this->row($one, $results[$one->id] ?? [])),
            'filters' => ['status' => $status, 'kind' => $kind, 'search' => $search],
            'statuses' => $this->options(AnnouncementStatus::cases()),
            'kinds' => $this->options(AnnouncementKind::cases()),
            'audiences' => $this->audiences($side, $publish),
            'can' => ['write' => $this->may($actor, PermissionAction::Create)],
        ]);
    }

    public function create(Request $request, string $panel, PublishAnnouncement $publish): Response
    {
        $this->actorFor($request, PermissionAction::Create);

        return $this->form($panel, null, $publish);
    }

    public function store(Request $request, string $panel, SaveAnnouncement $save, PublishAnnouncement $publish): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);
        $side = $this->panel($panel);
        [$input, $intent] = $this->validated($request, $side);

        $announcement = $save->handle($actor, $side, $input);

        return $this->afterSaving($panel, $announcement, $intent, $actor, $publish);
    }

    public function show(Request $request, string $panel, Announcement $announcement): Response
    {
        $actor = $this->actorFor($request, PermissionAction::View);
        $this->belongs($panel, $announcement);
        $announcement->loadMissing(['creator:id,name', 'editor:id,name']);

        $unsent = AnnouncementDelivery::query()
            ->where('announcement_id', $announcement->id)
            ->whereIn('status', ['failed', 'skipped'])
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
        $names = $this->recipientNames($announcement->panel, $unsent->getCollection());

        return Inertia::render('admin/notifications/show', [
            'panel' => $panel,
            'notification' => [
                ...$this->row($announcement, $this->results([$announcement->id])[$announcement->id] ?? []),
                'email_body' => $announcement->email_body === null ? null : SafeHtml::clean($announcement->email_body),
                'sms_body' => $announcement->sms_body,
                'selected' => $this->selected($announcement),
            ],
            'unsent' => $unsent->through(fn (AnnouncementDelivery $delivery) => [
                'id' => $delivery->id,
                'recipient' => $names[$delivery->supplier_id ?? $delivery->business_account_id ?? 0] ?? '—',
                'channel' => $delivery->channel,
                'status' => $delivery->status,
                'reason' => $delivery->reason,
            ]),
            'can' => ['write' => $this->may($actor, PermissionAction::Create)],
        ]);
    }

    public function edit(Request $request, string $panel, Announcement $announcement, PublishAnnouncement $publish): Response|RedirectResponse
    {
        $this->actorFor($request, PermissionAction::Create);
        $this->belongs($panel, $announcement);

        if (! $announcement->status->isEditable()) {
            return to_route('admin.notifications.show', [$panel, $announcement]);
        }

        return $this->form($panel, $announcement, $publish);
    }

    public function update(Request $request, string $panel, Announcement $announcement, SaveAnnouncement $save, PublishAnnouncement $publish): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);
        $side = $this->panel($panel);
        $this->belongs($panel, $announcement);
        [$input, $intent] = $this->validated($request, $side);

        try {
            $announcement = $save->handle($actor, $side, $input, $announcement);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['intent' => __('announcements.gone_out')]);
        }

        return $this->afterSaving($panel, $announcement, $intent, $actor, $publish);
    }

    public function publish(Request $request, string $panel, Announcement $announcement, PublishAnnouncement $publish): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);
        $this->belongs($panel, $announcement);

        $this->assertReady($announcement);

        if (! $publish->handle($announcement, $actor)) {
            throw ValidationException::withMessages(['intent' => __('announcements.gone_out')]);
        }

        return $this->published($panel, $announcement->refresh());
    }

    public function archive(Request $request, string $panel, Announcement $announcement, ArchiveAnnouncement $archive): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);
        $this->belongs($panel, $announcement);

        if ($archive->archive($announcement, $actor)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('announcements.archived')]);
        }

        return to_route('admin.notifications.show', [$panel, $announcement]);
    }

    public function destroy(Request $request, string $panel, Announcement $announcement, ArchiveAnnouncement $archive): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);
        $this->belongs($panel, $announcement);

        if (! $archive->delete($announcement, $actor)) {
            throw ValidationException::withMessages(['intent' => __('announcements.gone_out')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('announcements.deleted')]);

        return to_route('admin.notifications.index', $panel);
    }

    /**
     * Partners or vendors to pick from, for a hand-picked audience: partners by
     * business name, owner's name, email or mobile; vendors by business name,
     * contact person, email or mobile.
     */
    public function recipients(Request $request, string $panel): JsonResponse
    {
        $this->actorFor($request, PermissionAction::Create);
        $side = $this->panel($panel);
        $search = trim((string) $request->query('search', ''));
        $like = $this->like($search);

        if ($side === AnnouncementPanel::Vendor) {
            $vendors = Supplier::query()
                ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                    ->where('business_name', 'ilike', $like)
                    ->orWhere('contact_person_name', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like)))
                ->orderBy('business_name')
                ->limit(20)
                ->get();

            return new JsonResponse(['data' => $vendors->map(fn (Supplier $vendor) => [
                'id' => $vendor->public_id,
                'name' => $vendor->business_name,
                'owner' => $vendor->contact_person_name,
                'email' => $vendor->email,
            ])->all()]);
        }

        $accounts = BusinessAccount::query()
            ->whereNotNull('owner_id')
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('name', 'ilike', $like)
                ->orWhereHas('owner', fn ($owner) => $owner
                    ->where('name', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhere('mobile', 'ilike', $like))))
            ->with('owner:id,name,email')
            ->orderBy('name')
            ->limit(20)
            ->get();

        return new JsonResponse(['data' => $accounts->map(fn (BusinessAccount $account) => [
            'id' => $account->public_id,
            'name' => $account->name,
            'owner' => $account->owner?->name,
            'email' => $account->owner?->email,
        ])->all()]);
    }

    /**
     * The old address of Admin → Partner updates, kept for bookmarks.
     */
    public function legacy(): RedirectResponse
    {
        return to_route('admin.notifications.index', 'partners');
    }

    protected function form(string $panel, ?Announcement $announcement, PublishAnnouncement $publish): Response
    {
        $side = $this->panel($panel);

        return Inertia::render('admin/notifications/form', [
            'panel' => $panel,
            'notification' => $announcement === null ? null : [
                'id' => $announcement->public_id,
                'kind' => $announcement->kind->value,
                'channels' => $announcement->channels,
                'audience' => $announcement->audience->value,
                'email_subject' => $announcement->email_subject,
                'email_body' => $announcement->email_body,
                'sms_body' => $announcement->sms_body,
                'status' => $announcement->status->value,
                'scheduled_at' => $announcement->scheduled_at?->toIso8601String(),
                'selected' => $this->selected($announcement),
            ],
            'kinds' => $this->options(AnnouncementKind::cases()),
            'audiences' => $this->audiences($side, $publish),
            'sms_max' => self::SMS_MAX,
            // Whether an emailed notification actually reaches anybody right now.
            'email_delivery' => app(MailSettings::class)->delivery(MailServer::Platform),
        ]);
    }

    /**
     * The validated input, and what to do with it: keep as a draft, schedule,
     * or publish now. A draft may be unfinished; a scheduled or published one
     * must be complete for every channel it uses.
     *
     * @return array{0: array{kind: AnnouncementKind, channels: list<string>, audience: AnnouncementAudience, account_ids: list<int>, email_subject: ?string, email_body: ?string, sms_body: ?string, scheduled_at: ?CarbonImmutable}, 1: string}
     */
    protected function validated(Request $request, AnnouncementPanel $panel): array
    {
        $intent = (string) $request->input('intent', 'draft');
        $complete = $intent !== 'draft';

        $validated = $request->validate([
            'intent' => ['required', Rule::in(['draft', 'schedule', 'publish'])],
            'kind' => ['required', Rule::enum(AnnouncementKind::class)],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', Rule::in(Announcement::CHANNELS)],
            'audience' => ['required', Rule::enum(AnnouncementAudience::class)],
            'account_ids' => [Rule::requiredIf(fn () => $complete && $request->input('audience') === 'selected'), 'array', 'max:500'],
            'account_ids.*' => ['string', 'max:40'],
            // The bell shows the email's subject, so it needs one too.
            'email_subject' => ['nullable', 'string', 'max:200', Rule::requiredIf(fn () => $complete && ($this->wants($request, 'email') || $this->wants($request, 'bell')))],
            'email_body' => ['nullable', 'string', 'max:50000', Rule::requiredIf(fn () => $complete && $this->wants($request, 'email'))],
            'sms_body' => ['nullable', 'string', 'max:'.self::SMS_MAX, Rule::requiredIf(fn () => $complete && $this->wants($request, 'sms'))],
            // An instant with its offset, so the moment meant is the moment kept (C4).
            'scheduled_at' => [Rule::requiredIf($intent === 'schedule'), 'nullable', 'date'],
        ]);

        // The editor's HTML, kept only in the tags an email may carry.
        $body = SafeHtml::clean($validated['email_body'] ?? null);

        if ($complete && $this->wants($request, 'email') && trim(SafeHtml::toPlainText($body)) === '') {
            throw ValidationException::withMessages(['email_body' => __('validation.required', ['attribute' => __('announcements.email_body')])]);
        }

        $scheduledAt = null;

        if ($intent === 'schedule') {
            $scheduledAt = CarbonImmutable::parse((string) $validated['scheduled_at'])->setTimezone(config('app.timezone'));

            if ($scheduledAt->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages(['scheduled_at' => __('announcements.schedule_future')]);
            }
        }

        $audience = AnnouncementAudience::from((string) $validated['audience']);
        $publicIds = $validated['account_ids'] ?? [];
        $ids = $audience !== AnnouncementAudience::Selected ? [] : array_values(($panel === AnnouncementPanel::Vendor
            ? Supplier::query()->whereIn('public_id', $publicIds)
            : BusinessAccount::query()->whereIn('public_id', $publicIds))
            ->pluck('id')->map(fn ($id) => (int) $id)->all());

        if ($complete && $audience === AnnouncementAudience::Selected && $ids === []) {
            throw ValidationException::withMessages(['account_ids' => __('validation.required', ['attribute' => __('announcements.picked')])]);
        }

        return [[
            'kind' => AnnouncementKind::from((string) $validated['kind']),
            'channels' => array_values(array_unique(array_map(fn (mixed $channel): string => (string) $channel, (array) $validated['channels']))),
            'audience' => $audience,
            'account_ids' => $ids,
            'email_subject' => $this->clean($validated['email_subject'] ?? null),
            'email_body' => $body === '' ? null : $body,
            'sms_body' => $this->wants($request, 'sms') ? $this->clean($validated['sms_body'] ?? null) : null,
            'scheduled_at' => $scheduledAt,
        ], $intent];
    }

    protected function afterSaving(string $panel, Announcement $announcement, string $intent, User $actor, PublishAnnouncement $publish): RedirectResponse
    {
        if ($intent === 'publish') {
            $publish->handle($announcement, $actor);

            return $this->published($panel, $announcement->refresh());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $intent === 'schedule'
            ? __('announcements.scheduled', ['at' => $announcement->scheduled_at?->timezone(config('app.timezone'))->isoFormat('D MMM YYYY, h:mm A')])
            : __('announcements.draft_saved')]);

        return to_route('admin.notifications.show', [$panel, $announcement]);
    }

    protected function published(string $panel, Announcement $announcement): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('announcements.sent', $announcement->recipients, ['count' => $announcement->recipients])]);

        return to_route('admin.notifications.show', [$panel, $announcement]);
    }

    /**
     * A draft is published as it stands, so it must be complete first.
     */
    protected function assertReady(Announcement $announcement): void
    {
        $missing = match (true) {
            ($announcement->sends('email') || $announcement->sends('bell')) && blank($announcement->email_subject) => 'email_subject',
            $announcement->sends('email') && trim(SafeHtml::toPlainText($announcement->email_body)) === '' => 'email_body',
            $announcement->sends('sms') && blank($announcement->sms_body) => 'sms_body',
            $announcement->audience === AnnouncementAudience::Selected && ($announcement->account_ids ?? []) === [] => 'account_ids',
            default => null,
        };

        if ($missing !== null) {
            throw ValidationException::withMessages(['intent' => __('announcements.incomplete')]);
        }
    }

    /**
     * One row of a list, and the head of the details page.
     *
     * @param  array<string, array<string, int>>  $results
     * @return array<string, mixed>
     */
    protected function row(Announcement $one, array $results): array
    {
        return [
            'id' => $one->public_id,
            'kind' => ['value' => $one->kind->value, 'label' => $one->kind->label(), 'tone' => $one->kind->tone()],
            'status' => ['value' => $one->status->value, 'label' => $one->status->label(), 'tone' => $one->status->tone()],
            'editable' => $one->status->isEditable(),
            'archivable' => in_array($one->status, [AnnouncementStatus::Sending, AnnouncementStatus::Sent], true),
            'subject' => $one->email_subject,
            'preview' => $one->email_subject ?? ($one->sms_body === null ? null : mb_strimwidth($one->sms_body, 0, 80, '…')),
            'channels' => $one->channels,
            'audience' => $one->audience->value,
            'recipients' => $one->recipients,
            'scheduled_at' => $one->scheduled_at?->toIso8601String(),
            'sent_at' => $one->sent_at?->toIso8601String(),
            'archived_at' => $one->archived_at?->toIso8601String(),
            'updated_at' => $one->updated_at?->toIso8601String(),
            'created_by' => $one->creator?->name,
            'updated_by' => $one->editor?->name,
            'results' => $results,
        ];
    }

    /**
     * How each channel went, per notification: counts by delivery status.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, array<string, int>>>
     */
    protected function results(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $results = [];

        AnnouncementDelivery::query()
            ->toBase()
            ->whereIn('announcement_id', $ids)
            ->selectRaw('announcement_id, channel, status, count(*) as total')
            ->groupBy('announcement_id', 'channel', 'status')
            ->get()
            ->each(function (object $row) use (&$results): void {
                $results[(int) $row->announcement_id][(string) $row->channel][(string) $row->status] = (int) $row->total;
            });

        return $results;
    }

    /**
     * How many each audience reaches right now.
     *
     * @return array<string, int>
     */
    protected function audiences(AnnouncementPanel $panel, PublishAnnouncement $publish): array
    {
        return collect([AnnouncementAudience::All, AnnouncementAudience::Activated, AnnouncementAudience::Onboarding])
            ->mapWithKeys(fn (AnnouncementAudience $audience) => [$audience->value => count($publish->recipients($panel, $audience))])
            ->all();
    }

    /**
     * The hand-picked recipients, for the form and the details page.
     *
     * @return list<array{id: string, name: string, owner: string|null, email: string|null}>
     */
    protected function selected(Announcement $announcement): array
    {
        $ids = $announcement->account_ids ?? [];

        if ($announcement->audience !== AnnouncementAudience::Selected || $ids === []) {
            return [];
        }

        if ($announcement->panel === AnnouncementPanel::Vendor) {
            return array_values(Supplier::query()->whereIn('id', $ids)->orderBy('business_name')->get()
                ->map(fn (Supplier $vendor) => ['id' => $vendor->public_id, 'name' => $vendor->business_name, 'owner' => $vendor->contact_person_name, 'email' => $vendor->email])
                ->all());
        }

        return array_values(BusinessAccount::query()->whereIn('id', $ids)->with('owner:id,name,email')->orderBy('name')->get()
            ->map(fn (BusinessAccount $account) => ['id' => $account->public_id, 'name' => $account->name, 'owner' => $account->owner?->name, 'email' => $account->owner?->email])
            ->all());
    }

    /**
     * @param  iterable<AnnouncementDelivery>  $deliveries
     * @return array<int, string>
     */
    protected function recipientNames(AnnouncementPanel $panel, iterable $deliveries): array
    {
        $ids = collect($deliveries)->map(fn (AnnouncementDelivery $delivery) => $delivery->supplier_id ?? $delivery->business_account_id)->filter()->unique()->values()->all();

        return $panel === AnnouncementPanel::Vendor
            ? Supplier::query()->whereIn('id', $ids)->pluck('business_name', 'id')->map(fn ($name) => (string) $name)->all()
            : BusinessAccount::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /**
     * @param  list<AnnouncementKind|AnnouncementStatus>  $cases
     * @return list<array{value: string, label: string}>
     */
    protected function options(array $cases): array
    {
        return array_map(fn (AnnouncementKind|AnnouncementStatus $case) => ['value' => $case->value, 'label' => $case->label()], $cases);
    }

    protected function panel(string $panel): AnnouncementPanel
    {
        return match ($panel) {
            'partners' => AnnouncementPanel::Partner,
            'vendors' => AnnouncementPanel::Vendor,
            default => abort(404),
        };
    }

    /** A notification is reached only through its own list. */
    protected function belongs(string $panel, Announcement $announcement): void
    {
        abort_unless($announcement->panel === $this->panel($panel), 404);
    }

    protected function wants(Request $request, string $channel): bool
    {
        return in_array($channel, (array) $request->input('channels', []), true);
    }

    protected function clean(?string $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function like(string $search): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
    }

    protected function may(User $actor, PermissionAction $action): bool
    {
        return $actor->can(PermissionCatalogue::name(PermissionModule::Notification, $action));
    }

    protected function actorFor(Request $request, PermissionAction $action): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User
                && ! CatalogPolicy::isBusinessIdentity($actor)
                && $this->may($actor, $action),
            403,
        );

        return $actor;
    }
}
