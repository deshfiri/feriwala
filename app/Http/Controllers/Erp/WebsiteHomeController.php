<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Website\Actions\ArrangeWebsiteHome;
use App\Domain\Website\Actions\ManageWebsiteLabels;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Home\ProductLabels;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A partner arranging their storefront's home page and labelling its products
 * (D52): the sections, their titles, sizes, order and hand-picked items, and
 * the labels — built-in and their own — with their colours.
 *
 * Self-scoped like every other website route. Staff use the same controller
 * through {@see \App\Http\Controllers\Admin\WebsiteHomeController}.
 */
class WebsiteHomeController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    public function __construct(protected WebsiteOverview $overview) {}

    /**
     * Every section, in the order given (D52).
     */
    public function updateSections(Request $request, string $website, ArrangeWebsiteHome $arrange): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'sections' => ['required', 'array', 'size:'.count(HomeSections::keys())],
            'sections.*.key' => ['required', 'string', 'distinct', Rule::in(HomeSections::keys())],
            'sections.*.enabled' => ['required', 'boolean'],
            'sections.*.title' => ['nullable', 'string', 'max:'.ArrangeWebsiteHome::TITLE_LENGTH],
            'sections.*.limit' => ['required', 'integer', 'min:1', 'max:'.HomeSections::MOST],
            'sections.*.picked' => ['present', 'array', 'max:'.HomeSections::MOST],
            'sections.*.picked.*' => ['string', 'size:26'],
        ]);

        $sections = array_map(fn (array $section) => [
            'key' => (string) $section['key'],
            'enabled' => (bool) $section['enabled'],
            'title' => isset($section['title']) ? (string) $section['title'] : null,
            'limit' => (int) $section['limit'],
            'picked' => array_values(array_map('strval', $section['picked'] ?? [])),
        ], array_values($validated['sections']));

        $this->attempt(fn () => $arrange->handle($record, $this->person($request), $sections));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website_home.flash.sections_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function storeLabel(Request $request, string $website, ManageWebsiteLabels $labels): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->attempt(fn () => $labels->add($record, $this->person($request), $this->labelDetails($request)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website_home.flash.label_added')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function updateLabel(Request $request, string $website, string $label, ManageWebsiteLabels $labels): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->attempt(fn () => $labels->update($record, $this->person($request), $label, $this->labelDetails($request)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website_home.flash.label_updated')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function destroyLabel(Request $request, string $website, string $label, ManageWebsiteLabels $labels): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->attempt(fn () => $labels->remove($record, $this->person($request), $label));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website_home.flash.label_removed')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * The labels on one product, replaced whole.
     */
    public function updateProductLabels(Request $request, string $website, string $selection, ManageWebsiteLabels $labels): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        /** @var WebsiteProduct|null $chosen */
        $chosen = WebsiteProduct::query()
            ->where('website_id', $record->id)
            ->where('public_id', $selection)
            ->first();

        abort_if($chosen === null, 404);

        $validated = $request->validate([
            'labels' => ['present', 'array', 'max:'.ProductLabels::MOST_PER_PRODUCT],
            'labels.*' => ['string', 'size:26'],
        ]);

        $this->attempt(fn () => $labels->assign(
            $record,
            $this->person($request),
            $chosen,
            array_values(array_map('strval', $validated['labels'])),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website_home.flash.product_labelled')]);

        return back();
    }

    /**
     * @return array{name: string, background: string, color: string}
     */
    protected function labelDetails(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'background' => ['required', 'string', 'regex:'.ProductLabels::COLOUR],
            'color' => ['required', 'string', 'regex:'.ProductLabels::COLOUR],
        ]);

        return [
            'name' => (string) $validated['name'],
            'background' => (string) $validated['background'],
            'color' => (string) $validated['color'],
        ];
    }

    /**
     * @param  callable(): mixed  $step
     */
    protected function attempt(callable $step): void
    {
        try {
            $step();
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
