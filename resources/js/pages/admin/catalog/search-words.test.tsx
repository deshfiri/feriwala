// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Paginator } from '@/types';
import type { WordGroup } from './search-words';

const destroy = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/react')>(
            '@inertiajs/react',
        );

    return {
        ...actual,
        Head: () => null,
        router: { on: () => () => {}, delete: destroy, get: vi.fn() },
        usePage: () => ({
            props: { translations: {} },
            url: '/admin/catalog/search-words',
        }),
    };
});

const { default: SearchWords } = await import('./search-words');

const groups = {
    data: [{ id: '01WORDS', words: ['shoe', 'juta', 'জুতা'] }],
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 1,
    from: 1,
    to: 1,
    links: [],
} as unknown as Paginator<WordGroup>;

describe('Search words', () => {
    beforeEach(() => destroy.mockReset());

    it('opens a line with its words to change', async () => {
        render(
            <SearchWords
                groups={groups}
                can={{ create: true, edit: true, delete: true }}
            />,
        );

        expect(screen.getAllByText('জুতা').length).toBeGreaterThan(0);
        fireEvent.click(
            screen.getAllByRole('button', { name: 'common.actions.edit' })[0],
        );

        expect(
            await screen.findByLabelText('catalog.search_words.words'),
        ).toHaveValue('shoe, juta, জুতা');
    });

    it('deletes only once agreed', async () => {
        const agree = vi.spyOn(window, 'confirm').mockReturnValue(false);
        render(
            <SearchWords
                groups={groups}
                can={{ create: true, edit: true, delete: true }}
            />,
        );
        const button = screen.getAllByRole('button', {
            name: 'common.actions.delete',
        })[0];

        fireEvent.click(button);
        await waitFor(() => expect(agree).toHaveBeenCalled());
        expect(destroy).not.toHaveBeenCalled();

        agree.mockReturnValue(true);
        fireEvent.click(button);
        await waitFor(() => expect(destroy).toHaveBeenCalledTimes(1));
    });

    it('offers nothing to change to who may only read', () => {
        render(
            <SearchWords
                groups={groups}
                can={{ create: false, edit: false, delete: false }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /create|edit|delete/ }),
        ).toBeNull();
    });
});
