<?php

namespace App\Http\Controllers\Supplier;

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
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * A vendor's support tickets with Banij (D137): the same tickets, queue and
 * conversation partners have, from the vendor panel. Open to any vendor that
 * can sign in, approved or not, since that is when help is needed most. A
 * ticket of anyone else is a 404, never a 403 that confirms it exists.
 */
class SupportTicketController extends Controller
{
    public function index(Request $request, SupportTicketList $list): Response
    {
        $supplier = $this->supplier($request);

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

        return Inertia::render('supplier/support/index', [
            'tickets' => $list->forVendor($supplier, $filters),
            'counts' => $list->vendorCounts($supplier),
            'filters' => $filters,
            'statuses' => array_map(fn (SupportTicketStatus $status) => ['value' => $status->value, 'label' => $status->label()], SupportTicketStatus::cases()),
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => ['value' => $category->public_id, 'label' => $category->displayName()])
                ->values(),
            'priorities' => array_map(fn (SupportTicketPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()], SupportTicketPriority::cases()),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->supplier($request);

        return Inertia::render('supplier/support/create', [
            // A vendor's ticket may point at a catalogue product only.
            'categories' => SupportCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (SupportCategory $category) => [
                    'value' => $category->public_id,
                    'label' => $category->displayName(),
                    'related_kinds' => array_values(array_intersect($category->relatedKinds(), ['product'])),
                ])->values()->all(),
            'websites' => [],
            'related' => ['product' => []],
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
        $supplier = $this->supplier($request);

        $validated = $request->validate([
            'category' => ['required', 'string', 'max:40'],
            'subject' => ['required', 'string', 'min:5', 'max:200'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'related_kind' => ['nullable', 'string', 'in:product'],
            'related_id' => ['nullable', 'string', 'max:80', 'required_with:related_kind'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        try {
            $ticket = $open->forVendor($supplier, $validated, $this->files($request));
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return to_route('supplier.support.show', $ticket->public_id)->with('success', __('support.flash.opened', ['reference' => $ticket->reference]));
    }

    public function show(Request $request, string $ticket, SupportTicketThread $thread): Response
    {
        $supplier = $this->supplier($request);
        $record = $this->ticket($supplier, $ticket);

        $record->reads()->updateOrCreate(['supplier_id' => $supplier->id], ['last_read_at' => CarbonImmutable::now()]);

        return Inertia::render('supplier/support/show', [
            ...$thread->forPartner($record, $supplier, 'supplier.support.attachments.show'),
            'limits' => [
                'max_files' => (int) config('support.attachments.max_files'),
                'accept' => implode(',', array_keys((array) config('support.attachments.mime_types'))),
            ],
        ]);
    }

    public function reply(Request $request, string $ticket, PostSupportMessage $post): RedirectResponse
    {
        $supplier = $this->supplier($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:10000', 'required_without:attachments'],
            'attachments' => ['array', 'max:'.(int) config('support.attachments.max_files')],
            'attachments.*' => ['file'],
        ]);

        try {
            $post->asVendor($supplier, $record, (string) ($validated['body'] ?? ''), $this->files($request));
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.replied'));
    }

    public function close(Request $request, string $ticket, ChangeSupportTicketStatus $status): RedirectResponse
    {
        $supplier = $this->supplier($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        try {
            $status->closeByPartner($supplier, $record, $validated['reason']);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.closed'));
    }

    public function reopen(Request $request, string $ticket, ChangeSupportTicketStatus $status): RedirectResponse
    {
        $supplier = $this->supplier($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $status->reopenByPartner($supplier, $record, $validated['reason'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.reopened'));
    }

    public function rate(Request $request, string $ticket, RateSupportTicket $rate): RedirectResponse
    {
        $supplier = $this->supplier($request);
        $record = $this->ticket($supplier, $ticket);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $rate->handle($supplier, $record, (int) $validated['rating'], $validated['comment'] ?? null);
        } catch (SupportTicketRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('support.flash.rated'));
    }

    public function attachment(Request $request, string $ticket, string $attachment, SupportAttachmentResponse $response): HttpResponse
    {
        $supplier = $this->supplier($request);

        return $response->for($this->ticket($supplier, $ticket), $attachment, staff: false, download: $request->boolean('download'));
    }

    protected function supplier(Request $request): Supplier
    {
        $supplier = $request->user('supplier');

        abort_unless($supplier instanceof Supplier, 403);

        return $supplier;
    }

    /** Only this vendor's own ticket; anyone else's is not found. */
    protected function ticket(Supplier $supplier, string $publicId): SupportTicket
    {
        /** @var SupportTicket */
        return SupportTicket::query()
            ->where('supplier_id', $supplier->id)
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
