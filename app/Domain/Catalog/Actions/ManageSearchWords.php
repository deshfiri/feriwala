<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Catalog\Models\SearchWordGroup;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Catalog\Search\SearchText;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Staff's words that mean the same to the product search (D97). A change is what
 * the next search reads.
 */
class ManageSearchWords
{
    public const FEWEST = 2;

    public const MOST = 20;

    public function __construct(protected RecordAuditLog $audit) {}

    /** @param  list<string>  $words */
    public function create(User $actor, array $words): SearchWordGroup
    {
        CatalogPolicy::authorize(CatalogPolicy::canCreate($actor), 'You may not add search words.');

        return DB::transaction(function () use ($actor, $words): SearchWordGroup {
            $group = SearchWordGroup::query()->create(['words' => $words]);
            $this->record($actor, 'catalog.search_words_added', $group, null, $words);

            return $group;
        });
    }

    /** @param  list<string>  $words */
    public function update(User $actor, SearchWordGroup $group, array $words): SearchWordGroup
    {
        CatalogPolicy::authorize(CatalogPolicy::canEdit($actor), 'You may not change search words.');

        return DB::transaction(function () use ($actor, $group, $words): SearchWordGroup {
            $before = $group->words;
            $group->update(['words' => $words]);
            $this->record($actor, 'catalog.search_words_changed', $group, $before, $words);

            return $group;
        });
    }

    public function delete(User $actor, SearchWordGroup $group): void
    {
        CatalogPolicy::authorize(CatalogPolicy::canDelete($actor), 'You may not delete search words.');

        DB::transaction(function () use ($actor, $group): void {
            $this->record($actor, 'catalog.search_words_deleted', $group, $group->words, null);
            $group->delete();
        });
    }

    /**
     * What was typed with commas or on lines of its own, as the words kept: each
     * once, however it was written.
     *
     * @return list<string>
     */
    public static function read(string $typed): array
    {
        $words = [];

        foreach (preg_split('/[,،;\n\r]+/u', $typed) ?: [] as $word) {
            $word = trim((string) preg_replace('/\s+/u', ' ', $word));

            if ($word !== '') {
                $words[SearchText::joined($word)] ??= $word;
            }
        }

        unset($words['']);

        return array_values($words);
    }

    /**
     * @param  list<string>|null  $before
     * @param  list<string>|null  $after
     */
    protected function record(User $actor, string $action, SearchWordGroup $group, ?array $before, ?array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: SearchWordGroup::class,
            auditableId: $group->id,
            before: $before === null ? null : ['words' => $before],
            after: $after === null ? null : ['words' => $after],
            module: 'catalog',
        ));
    }
}
