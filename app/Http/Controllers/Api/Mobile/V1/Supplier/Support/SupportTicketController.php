<?php

namespace App\Http\Controllers\Api\Mobile\V1\Supplier\Support;

use App\Domain\Supplier\Models\Supplier;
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
use App\Domain\SupportTicket\Queries\SupportTicketList;
use App\Domain\SupportTicket\Queries\SupportTicketThread;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\ResolvesSupplier;
use App\Http\Resources\Mobile\Support\SupportTicketRowResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A vendor's support tickets with Banij, from the app (D137): the same tickets,
 * rules and actions as the vendor panel's `supplier.support.*` screens, and the
 * same shapes as the partner app's `support/tickets`.
 *
 * Open to any vendor that can sign in, approved or not: a vendor still applying
 * is exactly who needs help. Another vendor's ticket or file is a `404`. A
 * vendor's ticket may point at a catalogue product only. Internal notes never
 * reach the app.
 */
class SupportTicketController extends MobileController
{
    use ResolvesSupplier;

    public function __construct(protected SupportTicketThread $thread) {}

    /**
     * List tickets
     *
     * The vendor's tickets, the most recent reply from Banij first, 20 to a page.
     * Filters: `search` (reference or subject), `status` (a status value, or
     * `active`), `category` (a category `value`), `priority`, `unread=1` (a reply
     * from Banij not read yet), and `from`/`to` (`YYYY-MM-DD`). `counts` is per
     * status, across every ticket.
     *
     * @response array{data: list<array{id: string, reference: string, subject: string, category: string, status: string, status_label: string, status_tone: string, assignee: string|null, created_at: string, last_activity_at: string, unread: bool, preview: string|null, preview_from: string|null}>, links: array<string, string|null>, meta: array<string, mixed>, counts: array<string, int>, filters: array<string, mixed>, statuses: list<array{value: string, label: string}>, categories: list<array{value: string, label: string}>, priorities: list<array{value: string, label: string}>}
     */
    public function index(Request $request, SupportTicketList $list): AnonymousResourceCollection
    {
        $supplier = $this->supplierFor($request);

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

        return SupportTicketRowResource::collection($list->forVendor($supplier, $filters))->additional([
            'counts' => $list->vendorCounts($supplier),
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
     * What the form needs. `categories[].related_kinds` is `product` where the
     * category allows pointing at one (named by its BPC), or empty. `limits` are
     * the file rules: how many, how large (MB), which types.
     *
     * @response array{data: array{categories: list<array{value: string, label: string, related_kinds: list<string>}>, limits: array{max_files: int, max_mb: int|float, max_video_mb: int|float, accept: list<string>}}}
     */
    public function create(Request $request): JsonResponse
    {
        $this->supplierFor($request);

        return new JsonResponse(['data' => [
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => [
                    'value' => $category->public_id,
                    'label' => $category->displayName(),
                    'related_kinds' => array_values(array_intersect($category->relatedKinds(), ['product'])),
                ])->values()->all(),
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
     * and optional `related_kind=product` with `related_id` (its BPC). Files go in
     * `attachments[]`. Banij routes it to the right team and the vendor gets an
     * acknowledgement. Answers `201` with the ticket, as `GET` on it returns it.
     *
     * @response 201 array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function store(Request $request, OpenSupportTicket $open): JsonResponse
    {
        $supplier = $this->supplierFor($request);

        $validated = $request->validate([
            'category' => ['required', 'string', 'max:40'],
            'subject' => ['required', 'string', 'min:5', 'max:200'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'related_kind' => ['nullable', 'string', 'in:product'],
            'related_id' => ['nullable', 'string', 'max:80', 'required_with:related_kind'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        $ticket = $this->attempt(fn () => $open->forVendor($supplier, $validated, $this->files($request)));

        return $this->ticketResponse($ticket, $supplier, __('support.flash.opened', ['reference' => $ticket->reference]), 201);
    }

    /**
     * One ticket
     *
     * The ticket and its conversation, oldest message first (the newest 200;
     * `older_messages` counts the rest), with its public history. The vendor's own
     * messages have `from: vendor`. Opening it marks Banij's replies read.
     * `ticket.can` says what the vendor may do now: `reply`, `close`, `reopen`,
     * `rate`. Each file's `url` opens it with the bearer token.
     *
     * @response array{data: array{ticket: array<string, mixed>, messages: list<array{id: string, author: string, from: string, internal: bool, body: string, created_at: string, edited_at: string|null, attachments: list<array{id: string, name: string, mime_type: string, size_bytes: int, url: string}>}>, older_messages: int, history: list<array<string, mixed>>}, limits: array{max_files: int, accept: list<string>}}
     */
    public function show(Request $request, string $ticket): JsonResponse
    {
        $supplier = $this->supplierFor($request);

        return $this->ticketResponse($this->ticket($supplier, $ticket), $supplier);
    }

    /**
     * Reply
     *
     * `body` (up to 10,000 characters) and/or files in `attachments[]`, while the
     * ticket is active (`ticket.can.reply`). Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function reply(Request $request, string $ticket, PostSupportMessage $post): JsonResponse
    {
        $supplier = $this->supplierFor($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:10000', 'required_without:attachments'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        $this->attempt(fn () => $post->asVendor($supplier, $record, (string) ($validated['body'] ?? ''), $this->files($request)));

        return $this->ticketResponse($record, $supplier, __('support.flash.replied'));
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
        $supplier = $this->supplierFor($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        $this->attempt(fn () => $status->closeByPartner($supplier, $record, $validated['reason']));

        return $this->ticketResponse($record, $supplier, __('support.flash.closed'));
    }

    /**
     * Reopen
     *
     * Optional `reason`, within the reopening window (`ticket.can.reopen`).
     * Answers with the ticket.
     *
     * @response array{message: string, data: array<string, mixed>, limits: array<string, mixed>}
     */
    public function reopen(Request $request, string $ticket, ChangeSupportTicketStatus $status): JsonResponse
    {
        $supplier = $this->supplierFor($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $this->attempt(fn () => $status->reopenByPartner($supplier, $record, $validated['reason'] ?? null));

        return $this->ticketResponse($record, $supplier, __('support.flash.reopened'));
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
        $supplier = $this->supplierFor($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->attempt(fn () => $rate->handle($supplier, $record, (int) $validated['rating'], $validated['comment'] ?? null));

        return $this->ticketResponse($record, $supplier, __('support.flash.rated'));
    }

    /**
     * Open a file
     *
     * The file's bytes, with the bearer token. `download=1` saves it rather than
     * shows it. `404` for a file that is not on one of this ticket's messages.
     */
    public function attachment(Request $request, string $ticket, string $attachment, SupportAttachmentResponse $response): Response
    {
        $supplier = $this->supplierFor($request);

        return $response->for($this->ticket($supplier, $ticket), $attachment, staff: false, download: $request->boolean('download'));
    }

    /** The ticket as the app shows it, after marking Banij's replies read. */
    protected function ticketResponse(SupportTicket $ticket, Supplier $supplier, ?string $message = null, int $status = 200): JsonResponse
    {
        $ticket->refresh();
        $ticket->reads()->updateOrCreate(['supplier_id' => $supplier->id], ['last_read_at' => CarbonImmutable::now()]);

        return new JsonResponse([
            ...($message === null ? [] : ['message' => $message]),
            'data' => $this->thread->forPartner($ticket, $supplier, 'mobile.v1.supplier.support.tickets.attachments.show'),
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

    /** Only this vendor's own ticket; anyone else's is not found. */
    protected function ticket(Supplier $supplier, string $publicId): SupportTicket
    {
        /** @var SupportTicket|null $ticket */
        $ticket = SupportTicket::query()
            ->where('supplier_id', $supplier->id)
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
