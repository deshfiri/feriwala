<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\SupportTicket\Actions\ChangeSupportTicketStatus;
use App\Domain\SupportTicket\Actions\OpenSupportTicket;
use App\Domain\SupportTicket\Actions\PostSupportMessage;
use App\Domain\SupportTicket\Actions\RateSupportTicket;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Queries\SupportAttachmentResponse;
use App\Domain\SupportTicket\Queries\SupportRelatedRecords;
use App\Domain\SupportTicket\Queries\SupportTicketList;
use App\Domain\SupportTicket\Queries\SupportTicketThread;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * A partner's support tickets with Banij. Everything starts from the signed-in
 * person's own business account and needs `support:manage`; a ticket of
 * another account is a 404, never a 403 that confirms it exists.
 */
class SupportTicketController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(protected SupportTicketAccess $access) {}

    public function index(Request $request, SupportTicketList $list): Response
    {
        [$user, $account] = $this->partner($request);

        $date = fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value = $request->string($key)->toString()) === 1 ? $value : null;
        $category = $request->string('category')->toString();
        $filters = [
            'search' => mb_substr(trim($request->string('search')->toString()), 0, 60) ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'category' => preg_match('/^[0-9A-Za-z]{1,40}$/', $category) === 1 ? $category : null,
            'priority' => SupportTicketPriority::tryFrom($request->string('priority')->toString())?->value,
            // Tickets with a reply from Banij not yet read.
            'unread' => $request->boolean('unread'),
            'from' => $date('from'),
            'to' => $date('to'),
        ];

        return Inertia::render('support/index', [
            'tickets' => $list->forPartner($account, $user, $filters),
            'counts' => $list->partnerCounts($account),
            'filters' => $filters,
            'statuses' => array_map(fn (SupportTicketStatus $status) => ['value' => $status->value, 'label' => $status->label()], SupportTicketStatus::cases()),
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => ['value' => $category->public_id, 'label' => $category->displayName()])
                ->values(),
            'priorities' => array_map(fn (SupportTicketPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()], SupportTicketPriority::cases()),
        ]);
    }

    public function create(Request $request, SupportRelatedRecords $related): Response
    {
        [, $account] = $this->partner($request);

        return Inertia::render('support/create', [
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => [
                    'value' => $category->public_id,
                    'label' => $category->displayName(),
                    'related_kinds' => $category->relatedKinds(),
                ])->values()->all(),
            'websites' => $related->websites($account),
            'related' => $related->options($account),
            'limits' => [
                'max_files' => (int) config('support.attachments.max_files'),
                'max_mb' => (int) config('support.attachments.max_bytes') / 1024 / 1024,
                'max_video_mb' => (int) config('support.attachments.max_video_bytes') / 1024 / 1024,
                'accept' => implode(',', array_keys((array) config('support.attachments.mime_types'))),
            ],
        ]);
    }

    public function store(Request $request, OpenSupportTicket $open): RedirectResponse
    {
        [$user, $account] = $this->partner($request);

        $validated = $request->validate([
            'category' => ['required', 'string', 'max:40'],
            'subject' => ['required', 'string', 'min:5', 'max:200'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'website' => ['nullable', 'string', 'max:40'],
            'related_kind' => ['nullable', 'string', 'in:order,product,website,payment'],
            'related_id' => ['nullable', 'string', 'max:80', 'required_with:related_kind'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        try {
            $ticket = $open->handle($user, $account, $validated, $this->files($request));
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return to_route('support.show', $ticket->public_id)->with('success', __('support.flash.opened', ['reference' => $ticket->reference]));
    }

    public function show(Request $request, string $ticket, SupportTicketThread $thread): Response
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $record->reads()->updateOrCreate(['user_id' => $user->id], ['last_read_at' => CarbonImmutable::now()]);

        return Inertia::render('support/show', [
            ...$thread->forPartner($record, $user),
            'limits' => [
                'max_files' => (int) config('support.attachments.max_files'),
                'accept' => implode(',', array_keys((array) config('support.attachments.mime_types'))),
            ],
        ]);
    }

    public function reply(Request $request, string $ticket, PostSupportMessage $post): RedirectResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:10000', 'required_without:attachments'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        try {
            $post->asPartner($user, $record, (string) ($validated['body'] ?? ''), $this->files($request));
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.replied'));
    }

    public function close(Request $request, string $ticket, ChangeSupportTicketStatus $status): RedirectResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        try {
            $status->closeByPartner($user, $record, $validated['reason']);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.closed'));
    }

    public function reopen(Request $request, string $ticket, ChangeSupportTicketStatus $status): RedirectResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $status->reopenByPartner($user, $record, $validated['reason'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.reopened'));
    }

    public function rate(Request $request, string $ticket, RateSupportTicket $rate): RedirectResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $rate->handle($user, $record, (int) $validated['rating'], $validated['comment'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.rated'));
    }

    public function attachment(Request $request, string $ticket, string $attachment, SupportAttachmentResponse $response): HttpResponse
    {
        $this->partner($request);

        return $response->for($this->ticket($request, $ticket), $attachment, staff: false, download: $request->boolean('download'));
    }

    /**
     * @return array{0: User, 1: BusinessAccount}
     */
    protected function partner(Request $request): array
    {
        $account = $this->businessAccountFor($request);

        /** @var User $user */
        $user = $request->user();

        abort_unless($this->access->partnerMay($user, $account), 403);

        return [$user, $account];
    }

    protected function ticket(Request $request, string $publicId): SupportTicket
    {
        $account = $this->businessAccountFor($request);

        /** @var SupportTicket */
        return SupportTicket::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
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
