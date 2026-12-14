import { Play } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import NativeSelect from '@/components/forms/native-select';
import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';
import { xsrfToken } from '@/lib/xsrf';
import type { LearningVideoDetail } from '@/types/learning';
import { formatDuration } from './format';
import { VideoThumbnail } from './video-card';

/** How often the player reports where the person is, while playing. */
const REPORT_EVERY_MS = 10_000;
/** Playback faster than this between two reports is a seek, not watching. */
const MAX_RATE = 2.5;
const SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

/** What every player gives the reporter, whichever provider it is. */
type Controls = {
    time: () => Promise<number>;
    duration: () => Promise<number>;
    setRate: (rate: number) => void;
};

type Answer = { percent: number; position_seconds: number; completed: boolean };

/**
 * Plays a learning video inside Banij (decided 2026-12-14) — YouTube and Vimeo
 * through their own player APIs, an uploaded file or a direct link through the
 * browser's. Nothing loads until the person presses play.
 *
 * It resumes where they stopped, and reports to the server: "play" once
 * playback really starts (a view), then every few seconds how far they are and
 * how much they actually watched since — a jump forward counts as nothing — so
 * completion (90%) means watching, not seeking. A report that fails is kept
 * and sent with the next.
 */
export default function VideoPlayer({
    video,
    progressUrl,
    onProgress,
}: {
    video: LearningVideoDetail;
    progressUrl: string;
    onProgress?: (answer: Answer) => void;
}) {
    const { t } = useTranslation();
    const [started, setStarted] = useState(false);
    const [rate, setRate] = useState(1);
    const [failed, setFailed] = useState(false);
    const [unavailable, setUnavailable] = useState(false);
    const controls = useRef<Controls | null>(null);
    const resumeAt =
        video.progress && !video.progress.completed
            ? video.progress.position_seconds
            : 0;

    // What was watched but not yet saved, and where playback was at the last tick.
    const pending = useRef(0);
    const last = useRef<number | null>(null);
    const playing = useRef(false);

    const report = useCallback(
        async (event: 'play' | 'progress' | 'ended', keepalive = false) => {
            const player = controls.current;

            if (!player) {
                return;
            }

            const [position, duration] = await Promise.all([
                player.time(),
                player.duration(),
            ]);
            const watched = Math.min(600, Math.round(pending.current));

            try {
                const response = await fetch(progressUrl, {
                    method: 'POST',
                    keepalive,
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({
                        event,
                        position: Math.max(0, Math.floor(position)),
                        duration:
                            duration > 0 && Number.isFinite(duration)
                                ? Math.round(duration)
                                : null,
                        watched,
                    }),
                });

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                pending.current = Math.max(0, pending.current - watched);
                setFailed(false);
                onProgress?.(
                    ((await response.json()) as { data: Answer }).data,
                );
            } catch {
                // Kept in `pending`: the next report carries it.
                setFailed(true);
            }
        },
        [progressUrl, onProgress],
    );

    // Count real playback between ticks; a jump is not watching.
    const tick = useCallback(async () => {
        const player = controls.current;

        if (!player || !playing.current) {
            return;
        }

        const now = await player.time();

        if (last.current !== null) {
            const step = now - last.current;

            if (step > 0 && step <= (REPORT_EVERY_MS / 1000) * MAX_RATE) {
                pending.current += step;
            }
        }

        last.current = now;
    }, []);

    const onPlay = useCallback(async () => {
        playing.current = true;
        last.current = controls.current ? await controls.current.time() : null;
        void report('play');
    }, [report]);

    const onPause = useCallback(async () => {
        await tick();
        playing.current = false;
        void report('progress');
    }, [tick, report]);

    const onEnded = useCallback(async () => {
        await tick();
        playing.current = false;
        void report('ended');
    }, [tick, report]);

    useEffect(() => {
        if (!started) {
            return;
        }

        const timer = window.setInterval(async () => {
            if (playing.current) {
                await tick();
                void report('progress');
            }
        }, REPORT_EVERY_MS);

        // Leaving the page saves where they were.
        const leave = () => {
            if (playing.current || pending.current > 0) {
                void report('progress', true);
            }
        };

        window.addEventListener('pagehide', leave);

        return () => {
            window.clearInterval(timer);
            window.removeEventListener('pagehide', leave);
            leave();
        };
    }, [started, tick, report]);

    const changeRate = (next: number) => {
        setRate(next);
        controls.current?.setRate(next);
    };

    const handlers = {
        onPlay,
        onPause,
        onEnded,
        onUnavailable: () => setUnavailable(true),
    };

    return (
        <div className="space-y-3">
            <div className="overflow-hidden rounded-xl bg-black">
                {!started ? (
                    <button
                        type="button"
                        onClick={() => setStarted(true)}
                        className="group focus-visible:ring-ring/50 relative block w-full focus-visible:ring-3 focus-visible:outline-none"
                        aria-label={t('learning.show.play')}
                    >
                        <VideoThumbnail
                            video={video}
                            eager
                            className="rounded-none"
                        />
                        <span className="absolute inset-0 flex items-center justify-center bg-black/25 transition-colors group-hover:bg-black/35">
                            <span className="bg-primary text-primary-foreground flex size-16 items-center justify-center rounded-full shadow-lg">
                                <Play
                                    className="ml-1 size-7"
                                    aria-hidden="true"
                                />
                            </span>
                        </span>
                    </button>
                ) : unavailable ? (
                    <div className="flex aspect-video items-center justify-center p-6 text-center text-sm text-white">
                        {t('learning.show.unavailable')}
                    </div>
                ) : video.player.source === 'youtube' &&
                  video.player.provider_id ? (
                    <YoutubeFrame
                        id={video.player.provider_id}
                        start={resumeAt}
                        controls={controls}
                        {...handlers}
                    />
                ) : video.player.source === 'vimeo' &&
                  video.player.provider_id ? (
                    <VimeoFrame
                        id={video.player.provider_id}
                        start={resumeAt}
                        controls={controls}
                        {...handlers}
                    />
                ) : video.player.src ? (
                    <FileVideo
                        src={video.player.src}
                        start={resumeAt}
                        controls={controls}
                        {...handlers}
                    />
                ) : (
                    <div className="flex aspect-video items-center justify-center p-6 text-center text-sm text-white">
                        {t('learning.show.unavailable')}
                    </div>
                )}
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                <p className="text-muted-foreground">
                    {resumeAt > 0 && !started
                        ? t('learning.show.resume', {
                              time: formatDuration(resumeAt) ?? '0:00',
                          })
                        : null}
                </p>
                {started && !unavailable && (
                    <label className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            {t('learning.show.speed')}
                        </span>
                        <NativeSelect
                            size="sm"
                            value={String(rate)}
                            onChange={(event) =>
                                changeRate(Number(event.target.value))
                            }
                            className="w-24"
                        >
                            {SPEEDS.map((speed) => (
                                <option key={speed} value={speed}>
                                    {speed}×
                                </option>
                            ))}
                        </NativeSelect>
                    </label>
                )}
            </div>

            {failed && (
                <Notice tone="warning" inset>
                    {t('learning.show.progress_failed')}
                </Notice>
            )}
        </div>
    );
}

type FrameProps = {
    start: number;
    controls: React.MutableRefObject<Controls | null>;
    onPlay: () => void;
    onPause: () => void;
    onEnded: () => void;
    onUnavailable: () => void;
};

/** Loads a provider's script once, however many players ask for it. */
const scripts = new Map<string, Promise<void>>();

function loadScript(
    src: string,
    ready?: (resolve: () => void) => void,
): Promise<void> {
    const existing = scripts.get(src);

    if (existing) {
        return existing;
    }

    const loading = new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        script.async = true;
        script.onerror = () => reject(new Error(src));

        if (ready) {
            ready(resolve);
        } else {
            script.onload = () => resolve();
        }

        document.head.appendChild(script);
    });

    scripts.set(src, loading);

    return loading;
}

type YoutubePlayer = {
    getCurrentTime: () => number;
    getDuration: () => number;
    setPlaybackRate: (rate: number) => void;
    destroy: () => void;
};

declare global {
    interface Window {
        YT?: {
            Player: new (
                element: HTMLElement,
                options: Record<string, unknown>,
            ) => YoutubePlayer;
            PlayerState: { PLAYING: number; PAUSED: number; ENDED: number };
        };
        onYouTubeIframeAPIReady?: () => void;
        Vimeo?: {
            Player: new (
                element: HTMLElement,
                options: Record<string, unknown>,
            ) => VimeoPlayer;
        };
    }
}

function YoutubeFrame({
    id,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & { id: string }) {
    const host = useRef<HTMLDivElement>(null);

    useEffect(() => {
        let player: YoutubePlayer | null = null;
        let cancelled = false;

        loadScript('https://www.youtube.com/iframe_api', (resolve) => {
            const previous = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = () => {
                previous?.();
                resolve();
            };
        })
            .then(() => {
                if (cancelled || !host.current || !window.YT) {
                    return;
                }

                const states = window.YT.PlayerState;
                player = new window.YT.Player(host.current, {
                    videoId: id,
                    host: 'https://www.youtube-nocookie.com',
                    playerVars: {
                        autoplay: 1,
                        start: Math.floor(start),
                        rel: 0,
                        modestbranding: 1,
                        playsinline: 1,
                    },
                    events: {
                        onReady: () => {
                            controls.current = {
                                time: async () => player?.getCurrentTime() ?? 0,
                                duration: async () =>
                                    player?.getDuration() ?? 0,
                                setRate: (rate) =>
                                    player?.setPlaybackRate(rate),
                            };
                        },
                        onStateChange: (event: { data: number }) => {
                            if (event.data === states.PLAYING) {
                                onPlay();
                            } else if (event.data === states.PAUSED) {
                                onPause();
                            } else if (event.data === states.ENDED) {
                                onEnded();
                            }
                        },
                        onError: () => onUnavailable(),
                    },
                });
            })
            .catch(() => onUnavailable());

        return () => {
            cancelled = true;
            controls.current = null;
            player?.destroy();
        };
        // The player is made once for this video.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [id]);

    return (
        <div className="aspect-video w-full [&>iframe]:size-full">
            <div ref={host} />
        </div>
    );
}

type VimeoPlayer = {
    getCurrentTime: () => Promise<number>;
    getDuration: () => Promise<number>;
    setCurrentTime: (seconds: number) => Promise<number>;
    setPlaybackRate: (rate: number) => Promise<number>;
    on: (event: string, callback: () => void) => void;
    destroy: () => Promise<void>;
};

function VimeoFrame({
    id,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & { id: string }) {
    const host = useRef<HTMLDivElement>(null);

    useEffect(() => {
        let player: VimeoPlayer | null = null;
        let cancelled = false;

        loadScript('https://player.vimeo.com/api/player.js')
            .then(() => {
                if (cancelled || !host.current || !window.Vimeo) {
                    return;
                }

                player = new window.Vimeo.Player(host.current, {
                    id: Number(id),
                    autoplay: true,
                    responsive: true,
                    dnt: true,
                });
                controls.current = {
                    time: () => player?.getCurrentTime() ?? Promise.resolve(0),
                    duration: () => player?.getDuration() ?? Promise.resolve(0),
                    // Some Vimeo plans do not allow a speed: the player keeps its own.
                    setRate: (rate) =>
                        void player
                            ?.setPlaybackRate(rate)
                            .catch(() => undefined),
                };

                if (start > 0) {
                    void player.setCurrentTime(start).catch(() => undefined);
                }

                player.on('play', onPlay);
                player.on('pause', onPause);
                player.on('ended', onEnded);
                player.on('error', onUnavailable);
            })
            .catch(() => onUnavailable());

        return () => {
            cancelled = true;
            controls.current = null;
            void player?.destroy();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [id]);

    return (
        <div ref={host} className="aspect-video w-full [&_iframe]:size-full" />
    );
}

function FileVideo({
    src,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & { src: string }) {
    const element = useRef<HTMLVideoElement>(null);

    useEffect(() => {
        const video = element.current;

        controls.current = {
            time: async () => video?.currentTime ?? 0,
            duration: async () => video?.duration ?? 0,
            setRate: (rate) => {
                if (video) {
                    video.playbackRate = rate;
                }
            },
        };

        return () => {
            controls.current = null;
        };
    }, [controls]);

    return (
        <video
            ref={element}
            src={src}
            controls
            autoPlay
            playsInline
            preload="metadata"
            className="aspect-video w-full bg-black"
            onLoadedMetadata={(event) => {
                if (start > 0 && start < event.currentTarget.duration) {
                    event.currentTarget.currentTime = start;
                }
            }}
            onPlay={onPlay}
            onPause={onPause}
            onEnded={onEnded}
            onError={onUnavailable}
        />
    );
}
