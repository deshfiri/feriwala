<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Learning Center's categories (decided 2026-12-14): created, renamed,
 * ordered, turned on and off, and deleted only when no video — not even a
 * deleted one, whose views still count — is filed under it. Audited.
 */
class ManageLearningCategories
{
    public function __construct(
        protected LearningCache $cache,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function save(User $actor, string $name, ?string $nameBn, ?LearningCategory $category = null): LearningCategory
    {
        LearningCenterPolicy::authorize($category === null ? LearningCenterPolicy::canCreate($actor) : LearningCenterPolicy::canEdit($actor));

        $name = trim($name);
        $nameBn = $nameBn === null || trim($nameBn) === '' ? null : trim($nameBn);

        $saved = $this->database->transaction(function () use ($name, $nameBn, $category): LearningCategory {
            if ($category === null) {
                return LearningCategory::create([
                    'name' => $name,
                    'name_bn' => $nameBn,
                    'slug' => $this->slug($name),
                    'sort_order' => ((int) LearningCategory::query()->max('sort_order')) + 1,
                    'is_enabled' => true,
                ]);
            }

            $category->fill(['name' => $name, 'name_bn' => $nameBn])->save();

            return $category;
        });

        $this->record($actor, $category === null ? 'learning.category_created' : 'learning.category_updated', $saved);

        return $saved;
    }

    /** Swap with the neighbour above or below. */
    public function move(User $actor, LearningCategory $category, string $direction): void
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canEdit($actor));

        $this->database->transaction(function () use ($category, $direction): void {
            $ordered = LearningCategory::query()->ordered()->lockForUpdate()->get()->values();
            $index = $ordered->search(fn (LearningCategory $row) => $row->id === $category->id);
            $other = $direction === 'up' ? $index - 1 : $index + 1;

            if ($index === false || $other < 0 || $other >= $ordered->count()) {
                return;
            }

            // Renumber all, so equal or gappy orders from before are made whole.
            $ids = $ordered->pluck('id')->all();
            [$ids[$index], $ids[$other]] = [$ids[$other], $ids[$index]];

            foreach ($ids as $position => $id) {
                LearningCategory::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        $this->record($actor, 'learning.category_moved', $category->refresh());
    }

    public function toggle(User $actor, LearningCategory $category, bool $enabled): void
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canEdit($actor));

        $category->forceFill(['is_enabled' => $enabled])->save();

        $this->record($actor, $enabled ? 'learning.category_enabled' : 'learning.category_disabled', $category);
    }

    /**
     * @throws ValidationException
     */
    public function delete(User $actor, LearningCategory $category): void
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canDelete($actor));

        if (LearningVideo::withTrashed()->where('learning_category_id', $category->id)->exists()) {
            throw ValidationException::withMessages(['category' => __('learning.admin.errors.category_has_videos')]);
        }

        $category->delete();

        $this->record($actor, 'learning.category_deleted', $category);
    }

    protected function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;

        for ($n = 2; LearningCategory::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    protected function record(User $actor, string $action, LearningCategory $category): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: LearningCategory::class,
            auditableId: $category->id,
            after: ['name' => $category->name, 'name_bn' => $category->name_bn, 'enabled' => $category->is_enabled, 'order' => $category->sort_order],
            module: 'learning_center',
        ));

        $this->cache->bump();
    }
}
