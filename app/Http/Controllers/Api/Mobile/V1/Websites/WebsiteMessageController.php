<?php

namespace App\Http\Controllers\Api\Mobile\V1\Websites;

use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteContactMessage;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Websites\Concerns\ResolvesOwnWebsite;
use App\Http\Resources\Mobile\Websites\WebsiteContactMessageResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Messages customers left on the storefront's contact page — the shop's inbox
 * in the app. Answering is by email, to the address the customer gave.
 */
class WebsiteMessageController extends MobileController
{
    use ResolvesOwnWebsite;

    public function __construct(protected WebsiteOverview $overview) {}

    /**
     * List contact messages
     *
     * Newest first, 25 a page, with `meta.unread` counting the ones nobody has read.
     * `403` without the right to manage the website.
     */
    public function index(Request $request, string $website): AnonymousResourceCollection
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        return WebsiteContactMessageResource::collection(
            $record->contactMessages()->latest('created_at')->latest('id')->paginate(25),
        )->additional(['meta' => ['unread' => $record->contactMessages()->whereNull('read_at')->count()]]);
    }

    /**
     * Mark a message read or unread
     *
     * `read`: true or false. Returns the message. `404` for another website's message.
     */
    public function update(Request $request, string $website, string $message): WebsiteContactMessageResource
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate(['read' => ['required', 'boolean']]);
        $found = $this->messageFor($record, $message);
        $found->forceFill(['read_at' => $validated['read'] ? now() : null])->save();

        return new WebsiteContactMessageResource($found);
    }

    /**
     * Remove a message
     */
    public function destroy(Request $request, string $website, string $message): Response
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->messageFor($record, $message)->delete();

        return response()->noContent();
    }

    protected function messageFor(Website $website, string $message): WebsiteContactMessage
    {
        /** @var WebsiteContactMessage|null $found */
        $found = $website->contactMessages()->where('public_id', $message)->first();

        abort_if($found === null, 404);

        return $found;
    }
}
