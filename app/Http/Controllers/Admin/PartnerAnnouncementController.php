<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Notification\Actions\SendPartnerAnnouncement;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Models\PartnerAnnouncement;
use App\Domain\Notification\Models\PartnerAnnouncementDelivery;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\SafeHtml;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Partner updates: send Banij's partners an update by email, SMS and
 * the bell, and see how each one went.
 *
 * Reading needs `notification.view`; sending needs `notification.create`.
 * Business identities never reach it, whatever they hold.
 */
class PartnerAnnouncementController extends Controller
{
    /** Longest SMS accepted: three parts of 160 plain characters. */
    public const SMS_MAX = 480;

    public function index(Request $request, SendPartnerAnnouncement $send): Response
    {
        $actor = $this->actorFor($request, PermissionAction::View);

        $announcements = PartnerAnnouncement::query()
            ->with('creator:id,name')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $counts = PartnerAnnouncementDelivery::query()
            ->whereIn('partner_announcement_id', $announcements->pluck('id'))
            ->selectRaw('partner_announcement_id, channel, status, count(*) as total')
            ->groupBy('partner_announcement_id', 'channel', 'status')
            ->get()
            ->groupBy('partner_announcement_id');

        return Inertia::render('admin/partner-updates', [
            'announcements' => $announcements->map(fn (PartnerAnnouncement $announcement) => [
                'id' => $announcement->public_id,
                'subject' => $announcement->email_subject,
                'sms_body' => $announcement->sms_body,
                'channels' => $announcement->channels,
                'audience' => $announcement->audience->value,
                'recipients' => $announcement->recipients,
                'sent_at' => $announcement->sent_at?->toIso8601String(),
                'sent_by' => $announcement->creator?->name,
                'results' => collect($counts->get($announcement->id, []))
                    ->groupBy('channel')
                    ->map(fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total]))
                    ->all(),
            ])->all(),
            // How many partners each audience reaches right now.
            'audiences' => collect([AnnouncementAudience::All, AnnouncementAudience::Activated, AnnouncementAudience::Onboarding])
                ->mapWithKeys(fn (AnnouncementAudience $audience) => [$audience->value => count($send->recipients($audience))])
                ->all(),
            'sms_max' => self::SMS_MAX,
            // Whether an emailed update actually reaches anybody right now.
            'email_delivery' => app(MailSettings::class)->delivery(MailServer::Platform),
            'can' => ['send' => $actor->can(PermissionCatalogue::name(PermissionModule::Notification, PermissionAction::Create))],
        ]);
    }

    /**
     * Partners to pick from, for a hand-picked audience: by business name, the
     * owner's name, email or mobile.
     */
    public function partners(Request $request): JsonResponse
    {
        $this->actorFor($request, PermissionAction::Create);

        $search = trim((string) $request->query('search', ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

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

    public function store(Request $request, SendPartnerAnnouncement $send): RedirectResponse
    {
        $actor = $this->actorFor($request, PermissionAction::Create);

        $validated = $request->validate([
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', Rule::in(PartnerAnnouncement::CHANNELS)],
            'audience' => ['required', Rule::enum(AnnouncementAudience::class)],
            'account_ids' => ['required_if:audience,selected', 'array', 'max:500'],
            'account_ids.*' => ['string', 'max:40'],
            // The bell shows the email's subject, so it needs one too.
            'email_subject' => ['nullable', 'string', 'max:200', Rule::requiredIf(fn () => $this->wants($request, 'email') || $this->wants($request, 'bell'))],
            'email_body' => ['nullable', 'string', 'max:50000', Rule::requiredIf(fn () => $this->wants($request, 'email'))],
            'sms_body' => ['nullable', 'string', 'max:'.self::SMS_MAX, Rule::requiredIf(fn () => $this->wants($request, 'sms'))],
        ]);

        // The editor's HTML, kept only in the tags an email may carry.
        $body = SafeHtml::clean($validated['email_body'] ?? null);

        if ($this->wants($request, 'email') && trim(SafeHtml::toPlainText($body)) === '') {
            throw ValidationException::withMessages(['email_body' => __('validation.required', ['attribute' => __('announcements.email_body')])]);
        }

        $audience = AnnouncementAudience::from((string) $validated['audience']);

        $accountIds = $audience === AnnouncementAudience::Selected
            ? array_values(BusinessAccount::query()->whereIn('public_id', $validated['account_ids'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all())
            : [];

        $announcement = $send->handle($actor, [
            'channels' => array_values(array_unique(array_map(fn (mixed $channel): string => (string) $channel, (array) $validated['channels']))),
            'audience' => $audience,
            'account_ids' => $accountIds,
            'email_subject' => $this->clean($validated['email_subject'] ?? null),
            'email_body' => $body === '' ? null : $body,
            'sms_body' => $this->wants($request, 'sms') ? $this->clean($validated['sms_body'] ?? null) : null,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('announcements.sent', $announcement->recipients, ['count' => $announcement->recipients])]);

        return back();
    }

    protected function wants(Request $request, string $channel): bool
    {
        return in_array($channel, (array) $request->input('channels', []), true);
    }

    protected function clean(?string $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function actorFor(Request $request, PermissionAction $action): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User
                && ! CatalogPolicy::isBusinessIdentity($actor)
                && $actor->can(PermissionCatalogue::name(PermissionModule::Notification, $action)),
            403,
        );

        return $actor;
    }
}
