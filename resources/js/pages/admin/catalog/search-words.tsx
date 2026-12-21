import { Head, router } from '@inertiajs/react';
import { Pencil, Plus, TextSearch, Trash2 } from 'lucide-react';
import { useState } from 'react';
import SearchWordController from '@/actions/App/Http/Controllers/Admin/SearchWordController';
import DataTable from '@/components/data-table/data-table';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/hooks/use-confirm';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Column, Paginator } from '@/types';
import SearchWordsDialog from './search-words-dialog';

export type WordGroup = { id: string; words: string[] };

type Props = {
    groups: Paginator<WordGroup>;
    can: { create: boolean; edit: boolean; delete: boolean };
};

/**
 * Which words find the same products (D97): shoe, juta, জুতা. One line each,
 * read by the search of every shop, panel and the app.
 */
export default function AdminSearchWords({ groups, can }: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const { search } = useTableQuery({ only: ['groups'] });
    const [editing, setEditing] = useState<WordGroup | null>(null);
    const [creating, setCreating] = useState(false);

    const remove = async (group: WordGroup) => {
        if (
            await confirm({
                description: t('catalog.search_words.delete_confirm', {
                    words: group.words.join(', '),
                }),
                confirmLabel: t('common.actions.delete'),
            })
        ) {
            router.delete(SearchWordController.destroy.url(group.id), {
                preserveScroll: true,
            });
        }
    };

    const words = (group: WordGroup) => (
        <ul className="flex flex-wrap gap-1.5">
            {group.words.map((word) => (
                <li key={word}>
                    <Badge variant="secondary" className="text-sm font-normal">
                        {word}
                    </Badge>
                </li>
            ))}
        </ul>
    );

    const actions = (group: WordGroup) => (
        <div className="flex justify-end gap-1">
            {can.edit && (
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => setEditing(group)}
                >
                    <Pencil className="size-4" aria-hidden="true" />
                    <span className="sr-only sm:not-sr-only">
                        {t('common.actions.edit')}
                    </span>
                </Button>
            )}
            {can.delete && (
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => void remove(group)}
                >
                    <Trash2 className="size-4" aria-hidden="true" />
                    <span className="sr-only">
                        {t('common.actions.delete')}
                    </span>
                </Button>
            )}
        </div>
    );

    const columns: Column<WordGroup>[] = [
        {
            key: 'words',
            header: t('catalog.search_words.column'),
            cell: words,
        },
        {
            key: 'actions',
            header: '',
            align: 'end',
            alwaysVisible: true,
            cell: actions,
        },
    ];

    return (
        <>
            <Head title={t('catalog.search_words.title')} />

            <PageContainer>
                <PageHeader
                    title={t('catalog.search_words.title')}
                    description={t('catalog.search_words.description')}
                    actions={
                        can.create ? (
                            <Button onClick={() => setCreating(true)}>
                                <Plus className="size-4" aria-hidden="true" />
                                {t('catalog.search_words.create')}
                            </Button>
                        ) : undefined
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={groups}
                    rowKey={(group) => group.id}
                    caption={t('catalog.search_words.caption')}
                    searchPlaceholder={t('catalog.search_words.search')}
                    onlyReload={['groups']}
                    renderCard={(group) => (
                        <div className="space-y-2">
                            {words(group)}
                            {actions(group)}
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={TextSearch}
                            title={t(
                                search
                                    ? 'catalog.search_words.no_matches'
                                    : 'catalog.search_words.empty',
                            )}
                            description={t(
                                search
                                    ? 'catalog.search_words.no_matches_help'
                                    : 'catalog.search_words.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>

            <SearchWordsDialog
                open={creating || editing !== null}
                group={editing}
                onClose={() => {
                    setCreating(false);
                    setEditing(null);
                }}
            />
        </>
    );
}
