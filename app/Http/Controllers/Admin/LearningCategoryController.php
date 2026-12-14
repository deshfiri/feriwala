<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Learning\Actions\ManageLearningCategories;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Learning Center's categories in the admin panel (decided 2026-12-14):
 * created, renamed, reordered, turned on and off, and deleted when empty,
 * each with how many videos it holds.
 */
class LearningCategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        LearningCenterPolicy::authorize(LearningCenterPolicy::canView($actor));

        $categories = LearningCategory::query()
            ->ordered()
            ->withCount('videos')
            ->withCount(['videos as published_count' => fn (Builder $videos) => LearningVideo::constrainVisible($videos)])
            ->get()
            ->map(fn (LearningCategory $category) => [
                'id' => $category->public_id,
                'name' => $category->name,
                'name_bn' => $category->name_bn,
                'enabled' => $category->is_enabled,
                'videos' => (int) $category->videos_count,
                'published' => (int) $category->getAttribute('published_count'),
            ])
            ->values()
            ->all();

        return Inertia::render('admin/learning-center/categories', [
            'categories' => $categories,
            'can' => [
                'create' => LearningCenterPolicy::canCreate($actor),
                'edit' => LearningCenterPolicy::canEdit($actor),
                'delete' => LearningCenterPolicy::canDelete($actor),
            ],
        ]);
    }

    public function store(Request $request, ManageLearningCategories $manage): RedirectResponse
    {
        $validated = $this->validated($request);
        $category = $manage->save($this->actor($request), $validated['name'], $validated['name_bn'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.category_saved', ['name' => $category->name])]);

        return back();
    }

    public function update(Request $request, string $category, ManageLearningCategories $manage): RedirectResponse
    {
        $validated = $this->validated($request);
        $saved = $manage->save($this->actor($request), $validated['name'], $validated['name_bn'] ?? null, $this->find($category));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.category_saved', ['name' => $saved->name])]);

        return back();
    }

    public function move(Request $request, string $category, ManageLearningCategories $manage): RedirectResponse
    {
        $validated = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);
        $manage->move($this->actor($request), $this->find($category), $validated['direction']);

        return back();
    }

    public function toggle(Request $request, string $category, ManageLearningCategories $manage): RedirectResponse
    {
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $manage->toggle($this->actor($request), $this->find($category), (bool) $validated['enabled']);

        return back();
    }

    public function destroy(Request $request, string $category, ManageLearningCategories $manage): RedirectResponse
    {
        $manage->delete($this->actor($request), $this->find($category));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.category_deleted')]);

        return back();
    }

    /**
     * @return array{name: string, name_bn?: string|null}
     */
    protected function validated(Request $request): array
    {
        /** @var array{name: string, name_bn?: string|null} */
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
        ]);
    }

    protected function find(string $category): LearningCategory
    {
        /** @var LearningCategory $found */
        $found = LearningCategory::query()->where('public_id', $category)->firstOrFail();

        return $found;
    }

    protected function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
