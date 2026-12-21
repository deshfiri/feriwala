<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Actions\ManageSearchWords;
use App\Domain\Catalog\Models\SearchWordGroup;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Catalogue → Search words (D97): which words find the same products,
 * in every shop, panel and the app. Read and changed by who may read and change
 * the catalogue.
 */
class SearchWordController extends Controller
{
    public const PER_PAGE = 25;

    public function __construct(protected ManageSearchWords $words) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(CatalogPolicy::canViewAny($actor), 403);

        $search = mb_substr(trim($request->string('search')->toString()), 0, 60);

        return Inertia::render('admin/catalog/search-words', [
            'groups' => SearchWordGroup::query()
                ->when($search !== '', fn (Builder $query) => $query->whereRaw('words::text ILIKE ?', ['%'.addcslashes($search, '%_\\').'%']))
                ->orderByDesc('updated_at')->orderBy('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString()
                ->through(fn (SearchWordGroup $group): array => ['id' => $group->public_id, 'words' => $group->words]),
            'can' => [
                'create' => CatalogPolicy::canCreate($actor),
                'edit' => CatalogPolicy::canEdit($actor),
                'delete' => CatalogPolicy::canDelete($actor),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(CatalogPolicy::canCreate($actor), 403);

        $this->words->create($actor, $this->typed($request));

        return $this->done('added');
    }

    public function update(Request $request, string $group): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(CatalogPolicy::canEdit($actor), 403);

        $this->words->update($actor, $this->group($group), $this->typed($request));

        return $this->done('changed');
    }

    public function destroy(Request $request, string $group): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(CatalogPolicy::canDelete($actor), 403);

        $this->words->delete($actor, $this->group($group));

        return $this->done('deleted');
    }

    /** @return list<string> */
    protected function typed(Request $request): array
    {
        $words = ManageSearchWords::read((string) $request->validate(['words' => ['required', 'string', 'max:1500']])['words']);

        if (count($words) < ManageSearchWords::FEWEST || count($words) > ManageSearchWords::MOST) {
            throw ValidationException::withMessages(['words' => __('catalog.search_words.count', [
                'fewest' => ManageSearchWords::FEWEST, 'most' => ManageSearchWords::MOST,
            ])]);
        }

        foreach ($words as $word) {
            if (mb_strlen($word) > 40) {
                throw ValidationException::withMessages(['words' => __('catalog.search_words.too_long', ['word' => mb_substr($word, 0, 20).'…'])]);
            }
        }

        return $words;
    }

    protected function done(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('catalog.search_words.'.$what)]);

        return back();
    }

    protected function group(string $publicId): SearchWordGroup
    {
        return SearchWordGroup::query()->where('public_id', $publicId)->firstOrFail();
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
