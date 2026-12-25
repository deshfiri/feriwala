// @vitest-environment jsdom
import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const mounted = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: { on: vi.fn(() => () => {}) },
        Link: ({
            href,
            children,
            prefetch: _prefetch,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
            prefetch?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock('@/components/learning/video-player', async () => {
    const { createElement, useEffect } = await import('react');

    return {
        default: function Player({ video }: { video: { id: string } }) {
            useEffect(() => mounted(video.id), [video.id]);

            return createElement('div', { 'data-testid': 'player' });
        },
    };
});

import LearningVideo from './show';

const lesson = (id: string, title: string, category = 'Getting Started') => ({
    id,
    title,
    category: { id: `cat-${category}`, name: category },
    thumbnail: null,
    duration_seconds: 245,
    url: `/learning/${id}`,
});

const lessons = [
    lesson('v1', 'Welcome to Banij'),
    lesson('v2', 'Wallet basics', 'Payments & Wallet'),
    lesson('v3', 'Handling orders', 'Order Management'),
];

const detail = (id: string, notes: string | null = null) => ({
    ...lesson(id, lessons.find((one) => one.id === id)?.title ?? id),
    published_at: null,
    views: 0,
    featured: false,
    progress: null,
    notes,
    posters: [],
    player: {
        source: 'youtube' as const,
        provider_id: 'abc',
        embed_url: null,
        src: null,
        hls: false,
        private: false,
    },
});

const props = {
    lessons,
    watched: { v3: { percent: 100, completed: true } },
    progress_url: '/learning/v1/progress',
    index_url: '/learning',
};

describe('a lesson', () => {
    it('shows its notes, and every lesson beside it with the one playing marked', () => {
        render(
            <LearningVideo
                {...props}
                video={detail('v1', '<ul><li>Watch it once</li></ul>')}
            />,
        );

        expect(screen.getByText('learning.show.notes')).toBeTruthy();
        expect(screen.getByText('Watch it once')).toBeTruthy();

        const list = screen.getByRole('list', {
            name: 'learning.show.more_lessons',
        });
        const rows = within(list).getAllByRole('link');
        expect(rows.map((row) => row.getAttribute('href'))).toEqual([
            '/learning/v1',
            '/learning/v2',
            '/learning/v3',
        ]);
        expect(rows[0].getAttribute('aria-current')).toBe('page');
        expect(within(rows[0]).getByText('learning.show.playing')).toBeTruthy();
        expect(within(rows[1]).getByText('4:05')).toBeTruthy();
        expect(within(rows[1]).getByText('Payments & Wallet')).toBeTruthy();
        expect(
            within(rows[2]).getByText('learning.show.status.completed'),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: /learning.show.all_lessons/ })
                .getAttribute('href'),
        ).toBe('/learning');
    });

    it('leaves out notes it does not have, and a list of one', () => {
        render(
            <LearningVideo
                {...props}
                lessons={[lessons[0]]}
                video={detail('v1')}
            />,
        );

        expect(screen.queryByText('learning.show.notes')).toBeNull();
        expect(screen.queryByText('learning.show.more_lessons')).toBeNull();
        expect(screen.getByTestId('player')).toBeTruthy();
    });

    it('starts the player afresh for the next lesson, which is then marked', () => {
        mounted.mockClear();
        const { rerender } = render(
            <LearningVideo {...props} video={detail('v1')} />,
        );

        rerender(<LearningVideo {...props} video={detail('v2')} />);

        expect(mounted.mock.calls).toEqual([['v1'], ['v2']]);
        expect(
            screen
                .getByRole('link', { name: /Wallet basics/ })
                .getAttribute('aria-current'),
        ).toBe('page');
    });
});
