import type { ComponentProps } from 'react';
import { SearchX } from '@/components/icons';
import EmptyState from '@/components/states/empty-state';
import { useTranslation } from '@/hooks/use-translation';

/**
 * A list with no rows, told apart: something was searched for and not found,
 * or there is nothing yet. "No withdrawals yet" is wrong to somebody who has
 * some and typed a number that is not one of them.
 *
 * Takes what `EmptyState` takes, for when nothing was searched. The search is
 * read from the address, where `useTableQuery` keeps it.
 */
export default function ListEmptyState(
    props: ComponentProps<typeof EmptyState>,
) {
    const { t } = useTranslation();
    const search = new URLSearchParams(
        typeof window === 'undefined' ? '' : window.location.search,
    )
        .get('search')
        ?.trim();

    if (!search) {
        return <EmptyState {...props} />;
    }

    return (
        <EmptyState
            icon={SearchX}
            title={t('common.table.nothing_found')}
            description={t('common.table.nothing_found_help', { search })}
        />
    );
}
