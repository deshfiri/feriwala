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
    player: {
        source: 'youtube',
        provider_id: 'dQw4w9WgXcQ',
        embed_url: null,
        src: null,
        hls: false,
        private: false,
    },
    previous: null,
    next: null,
    related: [],
};

const vimeoVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'vimeo',
        provider_id: '76979871',
    },
};

const bunnyVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'bunny',
        provider_id: '12345/0f1e2d3c-4b5a-6978-8091-a2b3c4d5e6f7',
        embed_url:
            'https://iframe.mediadelivery.net/embed/12345/0f1e2d3c-4b5a-6978-8091-a2b3c4d5e6f7',
    },
};

const cloudflareVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'cloudflare_stream',
        provider_id: '0123456789abcdef0123456789abcdef',
        embed_url:
            'https://iframe.videodelivery.net/0123456789abcdef0123456789abcdef',
    },
};

const fileVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'url',
        provider_id: null,
        src: 'https://cdn.example/lesson.mp4',
    },
};

const privateR2Video: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'r2',
        provider_id: null,
        src: '/learning/v1/stream',
        private: true,
    },
};

const hlsVideo: LearningVideoDetail = {
    ...youtubeVideo,
    player: {
        ...youtubeVideo.player,
        source: 'url',
        provider_id: null,
        src: 'https://cdn.example/lesson/index.m3u8',
        hls: true,
    },
};

/** Press play, then let a provider's script "load". */
function startWithScript(src: string) {
    fireEvent.click(screen.getByRole('button', { name: 'learning.show.play' }));
    const script = document.head.querySelector(`script[src="${src}"]`);

    if (script) {
        act(() => {
            script.dispatchEvent(new Event('load'));
        });
    }

    return script;
}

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

    it('plays Bunny Stream in its own player, followed through Player.js', async () => {
        const handlers: Record<string, () => unknown> = {};
        const setCurrentTime = vi.fn();
        window.playerjs = {
            Player: class {
                on(event: string, callback: () => unknown) {
                    handlers[event] = callback;
                }
                getCurrentTime(reply: (seconds: number) => void) {
                    reply(now);
                }
                getDuration(reply: (seconds: number) => void) {
                    reply(120);
                }
                setCurrentTime = setCurrentTime;
            } as never,
        };
        render(
            <VideoPlayer
                video={bunnyVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        startWithScript(
            'https://assets.mediadelivery.net/playerjs/playerjs-latest.min.js',
        );
        const frame = document.querySelector('iframe')!;
        expect(frame.src).toBe(
            'https://iframe.mediadelivery.net/embed/12345/0f1e2d3c-4b5a-6978-8091-a2b3c4d5e6f7?autoplay=true&preload=true&responsive=true',
        );
        expect(frame).toHaveAttribute('allowfullscreen');

        await waitFor(() => expect(handlers.ready).toBeDefined());
        act(() => {
            void handlers.ready();
        });
        expect(setCurrentTime).toHaveBeenCalledWith(30);

        act(() => {
            void handlers.play();
        });
        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        expect(body(0)).toMatchObject({ event: 'play', position: 30 });
    });

    it('plays Cloudflare Stream in its own player, starting where the person stopped', async () => {
        const handlers: Record<string, () => unknown> = {};
        window.Stream = vi.fn(() => ({
            get currentTime() {
                return now;
            },
            duration: 120,
            addEventListener: (event: string, callback: () => unknown) => {
                handlers[event] = callback;
            },
        })) as never;
        render(
            <VideoPlayer
                video={cloudflareVideo}
                progressUrl="/learning/v1/progress"
            />,
        );

        startWithScript(
            'https://embed.cloudflarestream.com/embed/sdk.latest.js',
        );
        expect(document.querySelector('iframe')!.src).toBe(
            'https://iframe.videodelivery.net/0123456789abcdef0123456789abcdef?autoplay=true&preload=auto&startTime=30s',
        );

        await waitFor(() => expect(handlers.play).toBeDefined());
        act(() => {
            void handlers.play();
        });
        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        expect(body(0)).toMatchObject({ event: 'play', position: 30 });
    });

    describe("a file link in the browser's own player", () => {
        beforeEach(() => {
            vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(
                () => Promise.resolve(),
            );
            vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(
                () => undefined,
            );
        });

        afterEach(() => vi.restoreAllMocks());

        it("plays it with fullscreen controls and Banij's speed control, and reports real playback", async () => {
            render(
                <VideoPlayer
                    video={fileVideo}
                    progressUrl="/learning/v1/progress"
                />,
            );

            fireEvent.click(
                screen.getByRole('button', { name: 'learning.show.play' }),
            );
            const element = document.querySelector('video')!;
            expect(element.src).toBe('https://cdn.example/lesson.mp4');
            expect(element.controls).toBe(true);
            Object.defineProperty(element, 'currentTime', {
                get: () => now,
                set: (value: number) => (now = value),
                configurable: true,
            });

            fireEvent.change(screen.getByLabelText('learning.show.speed'), {
                target: { value: '1.5' },
            });
            expect(element.playbackRate).toBe(1.5);

            fireEvent.play(element);
            await waitFor(() => expect(fetchMock).toHaveBeenCalled());
            expect(body(0)).toMatchObject({ event: 'play', position: 30 });
        });

        it('asks for a fresh signed link when a private R2 one runs out, carrying on where it was', async () => {
            render(
                <VideoPlayer
                    video={privateR2Video}
                    progressUrl="/learning/v1/progress"
                />,
            );

            fireEvent.click(
                screen.getByRole('button', { name: 'learning.show.play' }),
            );
            const element = document.querySelector('video')!;
            expect(element.getAttribute('src')).toBe('/learning/v1/stream');

            fireEvent.error(element);
            expect(element.getAttribute('src')).toMatch(
                /^\/learning\/v1\/stream\?fresh=\d+$/,
            );
            expect(screen.queryByText('learning.show.unavailable')).toBeNull();

            // A link that keeps failing is given up on.
            fireEvent.error(element);
            fireEvent.error(element);
            fireEvent.error(element);
            expect(screen.getByText('learning.show.unavailable')).toBeVisible();
        });

        it('plays an HLS playlist through the pinned, fingerprinted hls.js where the browser has no HLS', async () => {
            const loadSource = vi.fn();
            window.Hls = Object.assign(
                class {
                    loadSource = loadSource;
                    attachMedia = vi.fn();
                    on = vi.fn();
                    destroy = vi.fn();
                },
                { isSupported: () => true, Events: { ERROR: 'hlsError' } },
            ) as never;
            render(
                <VideoPlayer
                    video={hlsVideo}
                    progressUrl="/learning/v1/progress"
                />,
            );

            const script = startWithScript(
                'https://cdn.jsdelivr.net/npm/hls.js@1.7.5/dist/hls.min.js',
            );
            expect(script).toHaveAttribute(
                'integrity',
                'sha384-OYXwUsBNRex9vwWB4Qxhv5BJQXmysScivKT6Q/AC3xiCOcczxtUcVMrTZ4DbM7M2',
            );
            expect(script).toHaveAttribute('crossorigin', 'anonymous');

            await waitFor(() =>
                expect(loadSource).toHaveBeenCalledWith(
                    'https://cdn.example/lesson/index.m3u8',
                ),
            );
        });
    });
});
