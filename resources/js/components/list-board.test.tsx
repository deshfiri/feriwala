// @vitest-environment jsdom
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ListBoard, { BoardSections, BoardTiles } from './list-board';

const { finish } = vi.hoisted(() => ({
    finish: { current: (_visit: Record<string, boolean>) => {} },
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (
            _name: string,
            listener: (event: { detail: { visit: object } }) => void,
        ) => {
            finish.current = (visit) => listener({ detail: { visit } });

            return () => {};
        },
    },
    Link: ({
        children,
        preserveScroll: _scroll,
        prefetch: _prefetch,
        cacheFor: _cacheFor,
        ...props
    }: {
        children: ReactNode;
        preserveScroll?: boolean;
        prefetch?: boolean;
        cacheFor?: string;
    }) => <a {...props}>{children}</a>,
}));
vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));

afterEach(cleanup);

describe('the board over a list', () => {
    it('marks the open choice and tells which one is pressed', () => {
        const choose = vi.fn();
        render(
            <ListBoard>
                <BoardTiles
                    label="Status"
                    items={[
                        { key: 'all', label: 'All', count: 3, active: true },
                        {
                            key: 'open',
                            label: 'Open',
                            count: 0,
                            active: false,
                            onSelect: choose,
                        },
                    ]}
                />
            </ListBoard>,
        );

        expect(
            screen
                .getByRole('tab', { name: /All/ })
                .getAttribute('aria-selected'),
        ).toBe('true');
        fireEvent.click(screen.getByRole('tab', { name: /Open/ }));
        expect(choose).toHaveBeenCalledOnce();
    });

    it('lights the pressed choice at once, and the page’s own once it is over', () => {
        render(
            <BoardTiles
                label="Status"
                items={[
                    { key: 'all', label: 'All', active: true },
                    { key: 'open', label: 'Open', active: false },
                ]}
            />,
        );
        const isLit = (name: string) =>
            screen.getByRole('tab', { name }).getAttribute('aria-selected');

        fireEvent.click(screen.getByRole('tab', { name: 'Open' }));
        expect([isLit('All'), isLit('Open')]).toEqual(['false', 'true']);

        // The visit it took the place of ends first, and changes nothing.
        act(() => finish.current({ cancelled: true }));
        expect(isLit('Open')).toBe('true');

        // The page did not change: it could not be opened.
        act(() => finish.current({}));
        expect([isLit('All'), isLit('Open')]).toEqual(['true', 'false']);
    });

    it('shortens a count from ten thousand up and still says the exact one', () => {
        render(
            <BoardTiles
                label="Status"
                items={[
                    { key: 'a', label: 'All', count: 1_234_567, active: true },
                    { key: 'b', label: 'New', count: 9_999, active: false },
                ]}
            />,
        );

        expect(screen.getByText('1.23M')).toBeTruthy();
        expect(screen.getByTitle('1,234,567')).toBeTruthy();
        expect(screen.getByText('9,999')).toBeTruthy();
    });

    it('says in words what stands out in a tile', () => {
        render(
            <BoardTiles
                label="Kind"
                items={[
                    {
                        key: 'return',
                        label: 'Returns',
                        count: 5,
                        active: false,
                        badge: { count: 2, label: '2 waiting for you' },
                    },
                ]}
            />,
        );

        expect(
            screen.getByRole('tab', { name: /Returns.*5.*2 waiting for you/ }),
        ).toBeTruthy();
    });

    it('is a set of links where each part is a page of its own', () => {
        render(
            <BoardSections
                kind="nav"
                label="Documents"
                items={[
                    { key: 'i', label: 'Invoices', active: true, href: '/i' },
                    { key: 'r', label: 'Receipts', active: false, href: '/r' },
                ]}
            />,
        );

        expect(screen.getByRole('navigation')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Invoices' })
                .getAttribute('aria-current'),
        ).toBe('page');
        expect(
            screen.getByRole('link', { name: 'Receipts' }).getAttribute('href'),
        ).toBe('/r');
    });
});
