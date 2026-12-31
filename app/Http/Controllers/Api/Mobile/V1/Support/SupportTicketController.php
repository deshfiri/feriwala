<?php

namespace App\Http\Controllers\Api\Mobile\V1\Support;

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
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Resources\Mobile\Support\SupportTicketRowResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A partner's support tickets with Banij, from the app: the same tickets, rules
 * and actions as the web's `support.*` screens.
 *
 * Open before the business is activated, as on the web (§5.4): a partner still
 * onboarding is exactly who needs help. Everything starts from the signed-in
 * person's own business account and needs `support:manage` (`403` without it);
 * another account's ticket or file is a `404`. Internal notes never reach the app.
 */
class SupportTicketController extends MobileController
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected SupportTicketAccess $access,
        protected SupportTicketThread $thread,
    ) {}

    /**
     * List tickets
     *
     * The account's tickets, the most recent reply from Banij first, 20 to a page.
     * Filters: `search` (reference or subject), `status` (a status value, or
     * `active` for open, in progress and awaiting reply), `category` (a category
     * `value`), `priority`, `unread=1` (a reply from Banij not read yet), and
     * `from`/`to` (`YYYY-MM-DD`). `counts` is per status, across every ticket.
     *
     * @response array{data: list<array{id: string, reference: string, subject: string, category: string, status: string, status_label: string, status_tone: string, assignee: string|null, created_at: string, last_activity_at: string, unread: bool, preview: string|null, preview_from: string|null}>, links: array<string, string|null>, meta: array<string, mixed>, counts: array<string, int>, filters: array<string, mixed>, statuses: list<array{value: string, label: string}>, categories: list<array{value: string, label: string}>, priorities: list<array{value: string, label: string}>}
     */
    public function index(Request $request, SupportTicketList $list): AnonymousResourceCollection
    {
        [$user, $account] = $this->partner($request);

        $date = fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value = $request->string($key)->toString()) === 1 ? $value : null;
        $category = $request->string('category')->toString();
        $filters = [
            'search' => mb_substr(trim($request->string('search')->toString()), 0, 60) ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'category' => preg_match('/^[0-9A-Za-z]{1,40}$/', $category) === 1 ? $category : null,
            'priority' => SupportTicketPriority::tryFrom($request->string('priority')->toString())?->value,
            'unread' => $request->boolean('unread'),
            'from' => $date('from'),
            'to' => $date('to'),
        ];

        return SupportTicketRowResource::collection($list->forPartner($account, $user, $filters))->additional([
            'counts' => $list->partnerCounts($account),
            'filters' => $filters,
            'statuses' => array_map(fn (SupportTicketStatus $status) => ['value' => $status->value, 'label' => $status->label()], SupportTicketStatus::cases()),
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => ['value' => $category->public_id, 'label' => $category->displayName()])
                ->values()->all(),
            'priorities' => array_map(fn (SupportTicketPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()], SupportTicketPriority::cases()),
        ]);
    }

    /**
     * New ticket form
     *
     * What the form needs. `categories[].related_kinds` says which record the
     * ticket may point at for that category (`order`, `product`, `website`,
     * `payment`); `related` holds the account's latest orders, websites and
     * payments to pick from (a product is named by its BPC). `limits` are the
     * file rules: how many, how large (MB), which types.
     *
     * @response array{data: array{categories: list<array{value: string, label: string, related_kinds: list<string>}>, websites: list<array{value: string, label: string}>, related: array<string, list<array{value: string, label: string}>>, limits: array{max_files: int, max_mb: int|float, max_video_mb: int|float, accept: list<string>}}}
     */
    public function create(Request $request, SupportRelatedRecords $related): JsonResponse
    {
        [, $account] = $this->partner($request);

        return new JsonResponse(['data' => [
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => [
                    'value' => $category->public_id,
                    'label' => $category->displayName(),
                    'related_kinds' => $category->relatedKinds(),
                ])->values()->all(),
            'websites' => $related->websites($account),
            'related' => $related->options($account),
            'limits' => [
                ...$this->limits(),
                'max_mb' => (int) config('support.attachments.max_bytes') / 1024 / 1024,
                'max_video_mb' => (int) config('support.attachments.max_video_bytes') / 1024 / 1024,
            ],
        ]]);
    }

    /**
     * Open a ticket
     *
     * `multipart/form-data` (or JSON without files): `category` (a category
     * `value`), `subject` (5 to 200 characters), `description` (10 to 10,000),
     * optional `website`, and optional `related_kind` with `related_id`. Files go
     * in `attachments[]`. Banij routes the ticket to the right team and the
     * partner gets an acknowledgement. Answers `201` with the ticket, as
     * `GET /support/tickets/{ticket}` returns it.
     *
     * @response 201 array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function store(Request $request, OpenSupportTicket $open): JsonResponse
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

        $ticket = $this->attempt(fn () => $open->handle($user, $account, $validated, $this->files($request)));

        return $this->ticketResponse($ticket, $user, __('support.flash.opened', ['reference' => $ticket->reference]), 201);
    }

    /**
     * One ticket
     *
     * The ticket and its conversation, oldest message first (the newest 200;
     * `older_messages` counts the rest), with its public history. Opening it marks
     * Banij's replies read. `ticket.can` says what the partner may do now:
     * `reply`, `close`, `reopen`, `rate`. Each file's `url` opens it with the
     * bearer token.
     *
     * @response array{data: array{ticket: array<string, mixed>, messages: list<array{id: string, author: string, from: string, internal: bool, body: string, created_at: string, edited_at: string|null, attachments: list<array{id: string, name: string, mime_type: string, size_bytes: int, url: string}>}>, older_messages: int, history: list<array<string, mixed>>}, limits: array{max_files: int, accept: list<string>}}
     */
    public function show(Request $request, string $ticket): JsonResponse
    {
        [$user] = $this->partner($request);

        return $this->ticketResponse($this->ticket($request, $ticket), $user);
    }

    /**
     * Reply
     *
     * `body` (up to 10,000 characters) and/or files in `attachments[]`. Only while
     * the ticket is active (`ticket.can.reply`). A ticket waiting on the partner
     * goes back to Banij's team. Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function reply(Request $request, string $ticket, PostSupportMessage $post): JsonResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:10000', 'required_without:attachments'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        $this->attempt(fn () => $post->asPartner($user, $record, (string) ($validated['body'] ?? ''), $this->files($request)));

        return $this->ticketResponse($record, $user, __('support.flash.replied'));
    }

    /**
     * Close
     *
     * `reason` (3 to 1,000 characters). Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function close(Request $request, string $ticket, ChangeSupportTicketStatus $status): JsonResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        $this->attempt(fn () => $status->closeByPartner($user, $record, $validated['reason']));

        return $this->ticketResponse($record, $user, __('support.flash.closed'));
    }

    /**
     * Reopen
     *
     * Optional `reason`. Only within the reopening window (`ticket.can.reopen`).
     * Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function reopen(Request $request, string $ticket, ChangeSupportTicketStatus $status): JsonResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $this->attempt(fn () => $status->reopenByPartner($user, $record, $validated['reason'] ?? null));

        return $this->ticketResponse($record, $user, __('support.flash.reopened'));
    }

    /**
     * Rate the help
     *
     * `rating` (1 to 5) and an optional `comment`, once per resolution
     * (`ticket.can.rate`). Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function rate(Request $request, string $ticket, RateSupportTicket $rate): JsonResponse
    {
        [$user] = $this->partner($request);
        $record = $this->ticket($request, $ticket);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->attempt(fn () => $rate->handle($user, $record, (int) $validated['rating'], $validated['comment'] ?? null));

        return $this->ticketResponse($record, $user, __('support.flash.rated'));
    }

    /**
     * Open a file
     *
     * The file's bytes, with the bearer token. Pass `download=1` to save it rather
     * than show it. `404` for a file that is not on one of this ticket's messages.
     */
    public function attachment(Request $request, string $ticket, string $attachment, SupportAttachmentResponse $response): Response
    {
        $this->partner($request);

        return $response->for($this->ticket($request, $ticket), $attachment, staff: false, download: $request->boolean('download'));
    }

    /**
     * The ticket as the app shows it, after marking Banij's replies read.
     */
    protected function ticketResponse(SupportTicket $ticket, User $user, ?string $message = null, int $status = 200): JsonResponse
    {
        $ticket->refresh();
        $ticket->reads()->updateOrCreate(['user_id' => $user->id], ['last_read_at' => CarbonImmutable::now()]);

        return new JsonResponse([
            ...($message === null ? [] : ['message' => $message]),
            'data' => $this->thread->forPartner($ticket, $user, 'mobile.v1.support.tickets.attachments.show'),
            'limits' => $this->limits(),
        ], $status);
    }

    /**
     * @return array{max_files: int, accept: list<string>}
     */
    protected function limits(): array
    {
        return [
            'max_files' => (int) config('support.attachments.max_files'),
            'accept' => array_keys((array) config('support.attachments.mime_types')),
        ];
    }

    /**
     * Runs a ticket action, turning its refusal into the `422` the app shows
     * under the field it is about.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    protected function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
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
        /** @var SupportTicket|null $ticket */
        $ticket = SupportTicket::query()
            ->where('business_account_id', $this->businessAccountFor($request)->id)
            ->where('public_id', $publicId)
            ->first();

        abort_if($ticket === null, 404);

        return $ticket;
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
