<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteContactMessage;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Messages customers left on a storefront's contact page, read here.
 *
 * The storefront hands each one to Banij (storefront API `POST messages`);
 * this is the shop's inbox for them. Answering is by email, to the address the
 * customer gave. Self-scoped like every other website route.
 */
class WebsiteContactMessageController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    private const PER_PAGE = 25;

    public function __construct(protected WebsiteOverview $overview) {}

    public function index(Request $request, string $website): Response
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $search = trim($request->string('search')->toString());
        $status = $request->string('status')->toString();
        $filters = [
            'search' => $search === '' ? null : mb_substr($search, 0, 120),
            'status' => in_array($status, ['unread', 'read'], true) ? $status : null,
        ];

        $page = $record->contactMessages()
            ->when($filters['search'], function ($query, string $term) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
                $query->where(fn ($inner) => $inner
                    ->where('name', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhere('phone', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhere('message', 'ilike', $like));
            })
            ->when($filters['status'] === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->when($filters['status'] === 'read', fn ($query) => $query->whereNotNull('read_at'))
            ->latest('created_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('websites/messages', [
            // The account's other websites, to switch between on this page (D68).
            'website_switcher' => WebsiteShortcutController::switcherFor((int) $record->business_account_id),
            'scope' => $this->scope(),
            'website' => $this->overview->frame($record),
            'messages' => [
                'data' => collect($page->items())->map(fn (WebsiteContactMessage $message) => [
                    'id' => $message->public_id,
                    'name' => $message->name,
                    'email' => $message->email,
                    'phone' => $message->phone,
                    'subject' => $message->subject,
                    'message' => $message->message,
                    'read' => $message->read_at !== null,
                    'emailed' => $message->emailed_at !== null,
                    'received_at' => $message->created_at->toIso8601String(),
                ])->all(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
            ],
            'filters' => $filters,
            'unread' => $record->contactMessages()->whereNull('read_at')->count(),
        ]);
    }

    /** Mark a message read, or unread again. */
    public function update(Request $request, string $website, string $message): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate(['read' => ['required', 'boolean']]);

        $this->messageFor($record, $message)->forceFill([
            'read_at' => $validated['read'] ? now() : null,
        ])->save();

        return back();
    }

    public function destroy(Request $request, string $website, string $message): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->messageFor($record, $message)->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.message_removed')]);

        return back();
    }

    protected function messageFor(Website $website, string $message): WebsiteContactMessage
    {
        /** @var WebsiteContactMessage|null $found */
        $found = $website->contactMessages()->where('public_id', $message)->first();

        abort_if($found === null, 404);

        return $found;
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }
}
