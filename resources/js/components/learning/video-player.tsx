import { Play } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';
import { xsrfToken } from '@/lib/xsrf';
import type { LearningVideoDetail } from '@/types/learning';
import { formatDuration } from './format';

/** How often the player reports where the person is, while playing. */
const REPORT_EVERY_MS = 10_000;
/**
 * Playback faster than this between two checks is a seek, not watching. The
 * embed's own speed setting goes up to 2×.
 */
const MAX_RATE = 2.5;
/** The most stretches one report carries; the rest go with the next. */
const SEGMENTS_PER_REPORT = 50;

/** What both embeds give the reporter, whichever provider it is. */
type Controls = {
    time: () => Promise<number>;
    duration: () => Promise<number>;
};

type Answer = { percent: number; position_seconds: number; completed: boolean };

/** A stretch of the video that was played, from and to, in seconds. */
type Segment = [number, number];

const roundTenth = (seconds: number) => Math.round(seconds * 10) / 10;

/**
 * Plays a learning video inside Banij as an embed (decided 2026-12-14: "it
 * will be embed video") — the YouTube or Vimeo player with its own controls,
 * speed and fullscreen included. Nothing loads until the person presses play.
 *
 * It resumes where they stopped, and reports to the server (made strict the
 * same day: "make the video watching tracking strong"):
 *
 *   - "play" once playback really starts (a view);
 *   - every ten seconds, and on pause, end, leaving or hiding the page: where
 *     they are, how long they watched since, and which stretches of the video
 *     that was. A jump is not a stretch, and time with the page hidden is not
 *     watching, so only seconds really played in front of the person count;
 *   - a report that fails is kept and sent with the next.
 *
 * The server counts each second of the video once and holds every report to
 * the clock; see RecordLearningProgress.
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
    const [failed, setFailed] = useState(false);
    const [unavailable, setUnavailable] = useState(false);
    const controls = useRef<Controls | null>(null);
    const resumeAt =
        video.progress && !video.progress.completed
            ? video.progress.position_seconds
            : 0;

    // Watched but not yet saved: seconds, and the stretches they were.
    const pending = useRef(0);
    const segments = useRef<Segment[]>([]);
    // Where playback was at the last check, and what the player last said.
    const last = useRef<number | null>(null);
    const position = useRef(resumeAt);
    const length = useRef<number | null>(video.duration_seconds);
    const playing = useRef(false);

    const report = useCallback(
        async (event: 'play' | 'progress' | 'ended', keepalive = false) => {
            const watched = Math.min(600, Math.round(pending.current));
            const sent = segments.current.slice(0, SEGMENTS_PER_REPORT);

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
                        position: Math.max(0, Math.floor(position.current)),
                        duration:
                            length.current && Number.isFinite(length.current)
                                ? Math.round(length.current)
                                : null,
                        watched,
                        segments: sent.map(([from, to]) => [
                            roundTenth(from),
                            roundTenth(to),
                        ]),
                    }),
                });

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                pending.current = Math.max(0, pending.current - watched);
                segments.current = unsent(segments.current, sent);
                setFailed(false);
                onProgress?.(
                    ((await response.json()) as { data: Answer }).data,
                );
            } catch {
                // Kept in `pending` and `segments`: the next report carries it.
                setFailed(true);
            }
        },
        [progressUrl, onProgress],
    );

    /**
     * Count real playback since the last check. A jump is not watching, and
     * neither is time with the page hidden — unless `visible` says the page
     * was in view until just now.
     */
    const tick = useCallback(async (visible = !document.hidden) => {
        const player = controls.current;

        if (!player) {
            return;
        }

        const [now, duration] = await Promise.all([
            player.time(),
            player.duration(),
        ]);
        position.current = now;

        if (duration > 0 && Number.isFinite(duration)) {
            length.current = duration;
        }

        if (playing.current && visible && last.current !== null) {
            const step = now - last.current;

            if (step > 0 && step <= (REPORT_EVERY_MS / 1000) * MAX_RATE) {
                pending.current += step;
                segments.current = extend(segments.current, [
                    last.current,
                    now,
                ]);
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

        const unsaved = () =>
            pending.current > 0 || segments.current.length > 0;

        // Hiding the page saves what was watched until then, and stops the count.
        const onVisibility = async () => {
            if (document.hidden) {
                await tick(true);

                if (playing.current || unsaved()) {
                    void report('progress', true);
                }
            } else {
                // Back in view: count from here, not from when it was hidden.
                last.current = controls.current
                    ? await controls.current.time()
                    : null;
            }
        };

        // Leaving the page saves where they were.
        const leave = () => {
            if (playing.current || unsaved()) {
                void report('progress', true);
            }
        };

        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('pagehide', leave);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('pagehide', leave);
            leave();
        };
    }, [started, tick, report]);

    const handlers = {
        onPlay,
        onPause,
        onEnded,
        onUnavailable: () => setUnavailable(true),
    };

    return (
        <div>
            <div className="relative aspect-video w-full overflow-hidden bg-black">
                {!started ? (
                    <button
                        type="button"
                        onClick={() => setStarted(true)}
                        className="group focus-visible:ring-ring/50 absolute inset-0 block size-full focus-visible:ring-3 focus-visible:outline-none focus-visible:ring-inset"
                        aria-label={t('learning.show.play')}
                    >
                        <Poster video={video} />
                        <span className="absolute inset-0 bg-gradient-to-t from-black/50 via-black/10 to-transparent transition-colors group-hover:from-black/60" />
                        <span className="absolute inset-0 flex items-center justify-center">
                            <span className="bg-primary text-primary-foreground inline-flex h-12 items-center gap-2 rounded-full px-6 text-sm font-semibold shadow-lg transition-transform group-hover:scale-105">
                                <Play
                                    className="size-4 fill-current"
                                    aria-hidden="true"
                                />
                                {resumeAt > 0
                                    ? t('learning.show.resume_from', {
                                          time:
                                              formatDuration(resumeAt) ??
                                              '0:00',
                                      })
                                    : t('learning.show.play')}
                            </span>
                        </span>
                    </button>
                ) : unavailable ? (
                    <div className="flex size-full items-center justify-center p-6 text-center text-sm text-white">
                        {t('learning.show.unavailable')}
                    </div>
                ) : video.player.source === 'youtube' ? (
                    <YoutubeFrame
                        id={video.player.provider_id}
                        start={resumeAt}
                        controls={controls}
                        {...handlers}
                    />
                ) : (
                    <VimeoFrame
                        id={video.player.provider_id}
                        start={resumeAt}
                        controls={controls}
                        {...handlers}
                    />
                )}
            </div>

            {failed && (
                <div className="border-t p-4">
                    <Notice tone="warning" inset>
                        {t('learning.show.progress_failed')}
                    </Notice>
                </div>
            )}
        </div>
    );
}

/** The stretch just played, joined to the one before when it carries on from it. */
function extend(segments: Segment[], [from, to]: Segment): Segment[] {
    const previous = segments.at(-1);

    if (previous && Math.abs(previous[1] - from) < 0.5) {
        return [...segments.slice(0, -1), [previous[0], to]];
    }

    return [...segments, [from, to]];
}

/**
 * What is left to send once `sent` was saved. The last stretch sent may have
 * grown while the report was on its way; what it grew by is still unsent.
 */
function unsent(current: Segment[], sent: Segment[]): Segment[] {
    const rest = current.slice(sent.length);
    const lastSent = sent.at(-1);
    const nowLast = current[sent.length - 1];

    if (
        lastSent &&
        nowLast &&
        nowLast !== lastSent &&
        nowLast[1] > lastSent[1]
    ) {
        return [[lastSent[1], nowLast[1]], ...rest];
    }

    return rest;
}

/**
 * The picture before play: the largest the provider has, trying each size in
 * turn (YouTube answers a missing size with a tiny grey stand-in), then the
 * card's thumbnail.
 */
function Poster({ video }: { video: LearningVideoDetail }) {
    const sources = [...video.posters, video.thumbnail].filter(
        (source): source is string => Boolean(source),
    );
    const [at, setAt] = useState(0);
    const source = sources[at];

    if (!source) {
        return <span className="bg-muted absolute inset-0" />;
    }

    return (
        <img
            src={source}
            alt=""
            loading="eager"
            decoding="async"
            className="absolute inset-0 size-full object-cover"
            onLoad={(event) => {
                if (event.currentTarget.naturalWidth <= 120) {
                    setAt((index) => index + 1);
                }
            }}
            onError={() => setAt((index) => index + 1)}
        />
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
