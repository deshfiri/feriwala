// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

import type { LearningVideoDetail } from '@/types/learning';
import VideoPlayer from './video-player';

const youtubeVideo: LearningVideoDetail = {
    id: 'v1',
    title: 'Set up your first product',
    category: { id: 'c', name: 'Getting Started' },
    thumbnail: null,
    duration_seconds: 120,
    published_at: null,
    views: 0,
    featured: false,
    progress: { percent: 20, position_seconds: 30, completed: false },
    url: '/learning/v1',
    description: null,
    posters: [],
    player: { source: 'youtube', provider_id: 'dQw4w9WgXcQ' },
    previous: null,
    next: null,
    related: [],
};

const vimeoVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: { source: 'vimeo', provider_id: '76979871' },
};

const PLAYING = 1;
const PAUSED = 2;
const ENDED = 0;

type YoutubeOptions = {
    videoId: string;
    host: string;
    playerVars: Record<string, unknown>;
    events: {
        onReady: () => void;
        onStateChange: (event: { data: number }) => void;
        onError: () => void;
    };
};

/** Where the embedded video is, as the provider's player would say. */
let now = 30;
let youtubePlayers: YoutubeOptions[] = [];
let vimeoPlayers: FakeVimeo[] = [];

class FakeVimeo {
    handlers: Record<string, () => unknown> = {};
    setCurrentTime = vi.fn(() => Promise.resolve(0));

    constructor(
        _element: HTMLElement,
        public options: Record<string, unknown>,
    ) {
        vimeoPlayers.push(this);
    }

    on(event: string, callback: () => unknown) {
        this.handlers[event] = callback;
    }

    getCurrentTime = () => Promise.resolve(now);
    getDuration = () => Promise.resolve(120);
    destroy = () => Promise.resolve();
}

class FakeYoutube {
    constructor(_element: HTMLElement, options: YoutubeOptions) {
        youtubePlayers.push(options);
    }

    getCurrentTime = () => now;
    getDuration = () => 120;
    destroy = () => undefined;
}

/** Press play, let YouTube's script "load", and return the embed it made. */
async function startYoutube() {
    fireEvent.click(screen.getByRole('button', { name: 'learning.show.play' }));
    act(() => window.onYouTubeIframeAPIReady?.());
    await waitFor(() => expect(youtubePlayers).toHaveLength(1));
    const player = youtubePlayers[0];
    act(() => player.events.onReady());

    return player;
}

const fetchMock = vi.fn();

function body(call: number): Record<string, unknown> {
    return JSON.parse(
        (fetchMock.mock.calls[call][1] as RequestInit).body as string,
    ) as Record<string, unknown>;
}

describe('the learning video embed', () => {
    beforeEach(() => {
        now = 30;
        youtubePlayers = [];
        vimeoPlayers = [];
        window.YT = {
            Player: FakeYoutube as never,
            PlayerState: { PLAYING, PAUSED, ENDED },
        };
        window.Vimeo = { Player: FakeVimeo as never };
        fetchMock.mockReset();
        fetchMock.mockImplementation(() =>
            Promise.resolve(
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
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('loads no embed until play is pressed, and says where it resumes', () => {
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        expect(youtubePlayers).toHaveLength(0);
        expect(screen.getByText('learning.show.resume_from')).toBeVisible();
    });

    it('embeds YouTube privately, resuming where the person stopped, with no controls of its own', async () => {
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();

        expect(player.videoId).toBe('dQw4w9WgXcQ');
        expect(player.host).toBe('https://www.youtube-nocookie.com');
        expect(player.playerVars).toMatchObject({ start: 30, rel: 0 });
        // Speed and fullscreen are the embed's own.
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('reports a view once playback really starts', async () => {
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        expect(fetchMock).not.toHaveBeenCalled();

        act(() => player.events.onStateChange({ data: PLAYING }));

        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        expect(fetchMock.mock.calls[0][0]).toBe('/learning/v1/progress');
        expect(body(0)).toMatchObject({
            event: 'play',
            watched: 0,
            segments: [],
        });
    });

    it('reports how much was really watched every ten seconds, and a jump as nothing', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        act(() => player.events.onStateChange({ data: PLAYING }));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));

        // Ten seconds of playing.
        now = 40;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        expect(body(1)).toMatchObject({
            event: 'progress',
            position: 40,
            duration: 120,
            watched: 10,
            segments: [[30, 40]],
        });

        // A jump to near the end is not watching.
        now = 115;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3));
        expect(body(2)).toMatchObject({
            event: 'progress',
            position: 115,
            watched: 0,
            segments: [],
        });

        // The end is reported as the end.
        now = 120;
        act(() => player.events.onStateChange({ data: ENDED }));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(4));
        expect(body(3)).toMatchObject({
            event: 'ended',
            position: 120,
            watched: 5,
            segments: [[115, 120]],
        });
    });

    it('counts nothing while the page is hidden, saving what was watched when it is hidden', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        let hidden = false;
        Object.defineProperty(document, 'hidden', {
            configurable: true,
            get: () => hidden,
        });
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        act(() => player.events.onStateChange({ data: PLAYING }));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));

        // Five seconds in view, then the page is hidden: those five are saved at once.
        now = 35;
        hidden = true;
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        expect(body(1)).toMatchObject({ watched: 5, segments: [[30, 35]] });
        expect((fetchMock.mock.calls[1][1] as RequestInit).keepalive).toBe(
            true,
        );

        // Playing on while hidden is not watching.
        now = 45;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3));
        expect(body(2)).toMatchObject({ watched: 0, segments: [] });

        // Back in view: counted from there.
        now = 50;
        hidden = false;
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.waitFor(() => undefined);
        now = 60;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(4));
        expect(body(3)).toMatchObject({ watched: 10, segments: [[50, 60]] });

        Reflect.deleteProperty(document, 'hidden');
    });

    it('keeps a report that failed and sends it with the next', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        act(() => player.events.onStateChange({ data: PLAYING }));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));

        fetchMock.mockImplementationOnce(() =>
            Promise.resolve(new Response('{}', { status: 500 })),
        );
        now = 40;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));

        now = 50;
        await vi.advanceTimersByTimeAsync(10_000);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3));
        expect(body(2)).toMatchObject({ watched: 20, segments: [[30, 50]] });
    });

    it('embeds Vimeo, resumes it, and reports its playback the same way', async () => {
        render(
            <VideoPlayer
                video={vimeoVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'learning.show.play' }),
        );
        const script = document.head.querySelector(
            'script[src="https://player.vimeo.com/api/player.js"]',
        );
        expect(script).not.toBeNull();
        act(() => {
            script!.dispatchEvent(new Event('load'));
        });

        await waitFor(() => expect(vimeoPlayers).toHaveLength(1));
        const player = vimeoPlayers[0];
        expect(player.options).toMatchObject({ id: 76979871, dnt: true });
        expect(player.setCurrentTime).toHaveBeenCalledWith(30);

        // Vimeo calls the async handler itself; its promise is not act's to wait on.
        act(() => {
            void player.handlers.play();
        });
        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        expect(body(0)).toMatchObject({ event: 'play', position: 30 });
    });

    it('says the video cannot be played when the provider refuses it', async () => {
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        act(() => player.events.onError());

        expect(screen.getByText('learning.show.unavailable')).toBeVisible();
    });

    it('warns, without stopping playback, when progress cannot be saved', async () => {
        fetchMock.mockImplementation(() =>
            Promise.resolve(new Response('{}', { status: 500 })),
        );
        render(
            <VideoPlayer
                video={youtubeVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        const player = await startYoutube();
        act(() => player.events.onStateChange({ data: PLAYING }));

        await waitFor(() =>
            expect(
                screen.getByText('learning.show.progress_failed'),
            ).toBeVisible(),
        );
        expect(screen.queryByText('learning.show.unavailable')).toBeNull();
    });
});
