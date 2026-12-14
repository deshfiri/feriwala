// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

import VideoPlayer from './video-player';

const video = {
    id: 'v1',
    title: 'Uploaded lesson',
    category: { id: 'c', name: 'Getting Started' },
    thumbnail: null,
    duration_seconds: 120,
    published_at: null,
    views: 0,
    featured: false,
    progress: { percent: 20, position_seconds: 30, completed: false },
    url: '/learning/v1',
    description: null,
    player: {
        source: 'upload' as const,
        provider_id: null,
        src: 'https://cdn.example/lesson.mp4',
    },
    previous: null,
    next: null,
    related: [],
};

describe('the learning video player', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock.mockReset();
        fetchMock.mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: {
                        percent: 20,
                        position_seconds: 30,
                        completed: false,
                    },
                }),
                { status: 200 },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => vi.unstubAllGlobals());

    it('loads nothing until play is pressed, and says where it resumes', () => {
        const { container } = render(
            <VideoPlayer video={video} progressUrl="/learning/v1/progress" />,
        );

        expect(container.querySelector('video')).toBeNull();
        expect(screen.getByText('learning.show.resume')).toBeVisible();
    });

    it('reports a view once playback really starts', async () => {
        const { container } = render(
            <VideoPlayer video={video} progressUrl="/learning/v1/progress" />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'learning.show.play' }),
        );

        const element = container.querySelector('video');
        expect(element).not.toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();

        fireEvent.play(element!);

        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/learning/v1/progress');
        expect(JSON.parse(init.body as string)).toMatchObject({
            event: 'play',
            watched: 0,
        });
    });

    it('warns, without stopping playback, when progress cannot be saved', async () => {
        fetchMock.mockResolvedValue(new Response('{}', { status: 500 }));
        const { container } = render(
            <VideoPlayer video={video} progressUrl="/learning/v1/progress" />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'learning.show.play' }),
        );
        fireEvent.play(container.querySelector('video')!);

        await waitFor(() =>
            expect(
                screen.getByText('learning.show.progress_failed'),
            ).toBeVisible(),
        );
        expect(container.querySelector('video')).not.toBeNull();
    });
});
