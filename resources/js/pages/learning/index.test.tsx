// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const routerGet = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: {
            get: (...args: unknown[]) => routerGet(...args),
            reload: vi.fn(),
            on: vi.fn(() => () => {}),
        },
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

import LearningCenter from './index';

const video = (
    id: string,
    title: string,
    progress: {
        percent: number;
        position_seconds: number;
        completed: boolean;
    } | null = null,
) => ({
    id,
    title,
    category: { id: 'cat-1', name: 'Getting Started' },
    thumbnail: null,
    duration_seconds: 245,
    published_at: new Date().toISOString(),
    views: 3,
    featured: false,
    progress,
    url: `/learning/${id}`,
});

const base = {
    videos: [
        video('v1', 'Welcome to Banij', {
            percent: 40,
            position_seconds: 40,
            completed: false,
        }),
        video('v2', 'Wallet basics', {
            percent: 95,
            position_seconds: 95,
            completed: true,
        }),
    ],
    pagination: { page: 1, last_page: 2, total: 14 },
    error: false,
    categories: [{ id: 'cat-1', name: 'Getting Started', videos: 14 }],
    featured: null,
    filters: {
        search: null,
        category: null,
        sort: 'newest' as const,
        learning: 'all' as const,
    },
    more_url: '/learning/more',
    index_url: '/learning',
};

describe('the Learning Center page', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        routerGet.mockReset();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => vi.unstubAllGlobals());

    it("shows each video with its length and this person's progress", () => {
        render(<LearningCenter {...base} />);

        expect(screen.getByText('Welcome to Banij')).toBeVisible();
        expect(screen.getAllByText('4:05')).toHaveLength(2);
        expect(screen.getByText('learning.card.watched')).toBeVisible();
        expect(screen.getByText('learning.card.completed')).toBeVisible();
    });

    it("filters by the person's progress through the server", () => {
        render(<LearningCenter {...base} />);

        fireEvent.click(
            screen.getByRole('tab', { name: 'learning.filter.continue' }),
        );

        expect(routerGet).toHaveBeenCalledWith(
            '/learning',
            { learning: 'continue' },
            expect.objectContaining({
                only: expect.arrayContaining(['videos']),
            }),
        );
    });

    it("filters a vendor's Learning Center at the vendor panel's own address (D112)", () => {
        render(
            <LearningCenter
                {...base}
                index_url="/vendor/learning"
                more_url="/vendor/learning/more"
            />,
        );

        fireEvent.click(
            screen.getByRole('tab', { name: 'learning.filter.completed' }),
        );

        expect(routerGet).toHaveBeenCalledWith(
            '/vendor/learning',
            { learning: 'completed' },
            expect.anything(),
        );
    });

    it('loads the next page and adds it below', async () => {
        fetchMock.mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [video('v3', 'Handling orders')],
                    page: 2,
                    last_page: 2,
                }),
                { status: 200 },
            ),
        );
        render(<LearningCenter {...base} />);

        fireEvent.click(
            screen.getByRole('button', { name: 'learning.load_more' }),
        );

        await waitFor(() =>
            expect(screen.getByText('Handling orders')).toBeVisible(),
        );
        expect(String(fetchMock.mock.calls[0][0])).toContain('page=2');
        expect(
            screen.queryByRole('button', { name: 'learning.load_more' }),
        ).toBeNull();
    });

    it('says when nothing matches, with a way back', () => {
        render(
            <LearningCenter
                {...base}
                videos={[]}
                pagination={{ page: 1, last_page: 1, total: 0 }}
                filters={{ ...base.filters, search: 'zzz' }}
            />,
        );

        expect(screen.getByText('learning.empty.filtered_title')).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'learning.empty.clear' }),
        ).toBeVisible();
    });

    it('says when the videos could not be loaded', () => {
        render(<LearningCenter {...base} videos={[]} error />);

        expect(screen.getByText('learning.error')).toBeVisible();
    });
});
