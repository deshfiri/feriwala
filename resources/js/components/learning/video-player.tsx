import { Play } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import NativeSelect from '@/components/forms/native-select';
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
/** Speeds offered for a file link; the providers' own players offer theirs. */
const SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

/** The providers' own player scripts, loaded only when one of their videos plays. */
const BUNNY_PLAYERJS =
    'https://assets.mediadelivery.net/playerjs/playerjs-latest.min.js';
const CLOUDFLARE_SDK = 'https://embed.cloudflarestream.com/embed/sdk.latest.js';
/**
 * hls.js for an HLS link in a browser without HLS of its own (most desktop
 * browsers; Safari and phones have it). Pinned, and checked against its
 * fingerprint, so only this exact file ever runs.
 */
const HLS_JS = 'https://cdn.jsdelivr.net/npm/hls.js@1.7.5/dist/hls.min.js';
const HLS_JS_INTEGRITY =
    'sha384-OYXwUsBNRex9vwWB4Qxhv5BJQXmysScivKT6Q/AC3xiCOcczxtUcVMrTZ4DbM7M2';
/** How many times a private R2 video asks for a fresh signed link before giving up. */
const REFRESHES = 3;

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
 * Plays a learning video inside Banij (decided 2026-12-14; sources widened
 * 2026-12-15). YouTube, Vimeo, Bunny Stream and Cloudflare Stream play in the
 * provider's own player, with its own speed and fullscreen controls; a
 * Cloudflare R2 or other MP4/HLS link plays in the browser's player, with
 * Banij's speed control below it. Nothing loads until the person presses play.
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
    const [rate, setRate] = useState(1);
    const controls = useRef<Controls | null>(null);
    const isFile =
        video.player.source === 'r2' || video.player.source === 'url';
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
                ) : (
                    <Embed
                        video={video}
                        start={resumeAt}
                        rate={rate}
                        controls={controls}
                        {...handlers}
                    />
                )}
            </div>

            {started && !unavailable && isFile && (
                <div className="flex items-center justify-end gap-2 border-t px-4 py-2.5">
                    <label
                        htmlFor={`speed-${video.id}`}
                        className="text-muted-foreground text-sm"
                    >
                        {t('learning.show.speed')}
                    </label>
                    <NativeSelect
                        id={`speed-${video.id}`}
                        size="sm"
                        value={String(rate)}
                        onChange={(event) =>
                            setRate(Number(event.target.value))
                        }
                        className="w-24"
                    >
                        {SPEEDS.map((speed) => (
                            <option key={speed} value={speed}>
                                {speed}×
                            </option>
                        ))}
                    </NativeSelect>
                </div>
            )}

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

/** The player for the video's source. */
function Embed({
    video,
    rate,
    ...frame
}: FrameProps & { video: LearningVideoDetail; rate: number }) {
    const { player } = video;

    switch (player.source) {
        case 'youtube':
            return <YoutubeFrame id={player.provider_id ?? ''} {...frame} />;
        case 'vimeo':
            return <VimeoFrame id={player.provider_id ?? ''} {...frame} />;
        case 'bunny':
            return (
                <BunnyFrame
                    src={player.embed_url ?? ''}
                    title={video.title}
                    {...frame}
                />
            );
        case 'cloudflare_stream':
            return (
                <CloudflareFrame
                    src={player.embed_url ?? ''}
                    title={video.title}
                    {...frame}
                />
            );
        default:
            return (
                <FileVideo
                    src={player.src ?? ''}
                    hls={player.hls}
                    refreshable={player.private}
                    poster={video.posters[0] ?? video.thumbnail}
                    rate={rate}
                    {...frame}
                />
            );
    }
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
    integrity?: string,
): Promise<void> {
    const existing = scripts.get(src);

    if (existing) {
        return existing;
    }

    const loading = new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        script.async = true;
        script.onerror = () => {
            // Asked for again next time, rather than failing for good.
            scripts.delete(src);
            reject(new Error(src));
        };

        if (integrity) {
            script.setAttribute('integrity', integrity);
            script.setAttribute('crossorigin', 'anonymous');
        }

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
        playerjs?: { Player: new (element: HTMLIFrameElement) => PlayerJs };
        Stream?: (element: HTMLIFrameElement) => StreamPlayer;
        Hls?: HlsStatic;
    }
}

/** The Player.js protocol, which Bunny Stream's player speaks. */
type PlayerJs = {
    on: (event: string, callback: () => void) => void;
    getCurrentTime: (callback: (seconds: number) => void) => void;
    getDuration: (callback: (seconds: number) => void) => void;
    setCurrentTime: (seconds: number) => void;
};

/** Cloudflare Stream's player, through its SDK. */
type StreamPlayer = {
    currentTime: number;
    duration: number;
    addEventListener: (event: string, callback: () => void) => void;
};

type HlsInstance = {
    loadSource: (src: string) => void;
    attachMedia: (media: HTMLMediaElement) => void;
    on: (
        event: string,
        callback: (event: string, data: { fatal?: boolean }) => void,
    ) => void;
    destroy: () => void;
};

type HlsStatic = {
    new (config?: Record<string, unknown>): HlsInstance;
    isSupported: () => boolean;
    Events: { ERROR: string };
};

/** What an iframe player answers by callback, or a fallback if it does not answer in time. */
function answer(
    ask: (reply: (value: number) => void) => void,
): Promise<number> {
    return new Promise((resolve) => {
        const timer = window.setTimeout(() => resolve(0), 2000);
        ask((value) => {
            window.clearTimeout(timer);
            resolve(Number(value) || 0);
        });
    });
}

const IFRAME_ALLOW =
    'accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture; fullscreen';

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

/** Bunny Stream's player, followed through the Player.js protocol it speaks. */
function BunnyFrame({
    src,
    title,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & { src: string; title: string }) {
    const frame = useRef<HTMLIFrameElement>(null);

    useEffect(() => {
        let cancelled = false;

        loadScript(BUNNY_PLAYERJS)
            .then(() => {
                if (cancelled || !frame.current || !window.playerjs) {
                    return;
                }

                const player = new window.playerjs.Player(frame.current);

                player.on('ready', () => {
                    if (cancelled) {
                        return;
                    }

                    controls.current = {
                        time: () =>
                            answer((reply) => player.getCurrentTime(reply)),
                        duration: () =>
                            answer((reply) => player.getDuration(reply)),
                    };

                    if (start > 0) {
                        player.setCurrentTime(start);
                    }

                    player.on('play', onPlay);
                    player.on('pause', onPause);
                    player.on('ended', onEnded);
                    player.on('error', onUnavailable);
                });
            })
            .catch(() => onUnavailable());

        return () => {
            cancelled = true;
            controls.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [src]);

    return (
        <iframe
            ref={frame}
            src={`${src}?autoplay=true&preload=true&responsive=true`}
            title={title}
            allow={IFRAME_ALLOW}
            allowFullScreen
            className="size-full border-0"
        />
    );
}

/** Cloudflare Stream's player, followed through its SDK. */
function CloudflareFrame({
    src,
    title,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & { src: string; title: string }) {
    const frame = useRef<HTMLIFrameElement>(null);
    const at = start > 0 ? `&startTime=${Math.floor(start)}s` : '';

    useEffect(() => {
        let cancelled = false;

        loadScript(CLOUDFLARE_SDK)
            .then(() => {
                if (cancelled || !frame.current || !window.Stream) {
                    return;
                }

                const player = window.Stream(frame.current);
                controls.current = {
                    time: async () => player.currentTime || 0,
                    duration: async () => player.duration || 0,
                };
                player.addEventListener('play', onPlay);
                player.addEventListener('pause', onPause);
                player.addEventListener('ended', onEnded);
                player.addEventListener('error', onUnavailable);
            })
            .catch(() => onUnavailable());

        return () => {
            cancelled = true;
            controls.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [src]);

    return (
        <iframe
            ref={frame}
            src={`${src}?autoplay=true&preload=auto${at}`}
            title={title}
            allow={IFRAME_ALLOW}
            allowFullScreen
            className="size-full border-0"
        />
    );
}

/**
 * A Cloudflare R2 or other file link in the browser's own player, with its
 * fullscreen; an HLS playlist through hls.js where the browser has no HLS of
 * its own. A private R2 file's signed link may run out mid-video: then a
 * fresh one is asked for, and playback carries on from where it was.
 */
function FileVideo({
    src,
    hls,
    refreshable,
    poster,
    rate,
    start,
    controls,
    onPlay,
    onPause,
    onEnded,
    onUnavailable,
}: FrameProps & {
    src: string;
    hls: boolean;
    refreshable: boolean;
    poster: string | null;
    rate: number;
}) {
    const element = useRef<HTMLVideoElement>(null);
    const resumeTo = useRef(start);
    const refreshes = useRef(0);

    useEffect(() => {
        const video = element.current;

        if (!video) {
            return;
        }

        let cancelled = false;
        let stopHls: (() => void) | null = null;

        controls.current = {
            time: async () => video.currentTime,
            duration: async () => video.duration,
        };

        const play = () => void video.play().catch(() => undefined);

        if (hls && !video.canPlayType('application/vnd.apple.mpegurl')) {
            loadScript(HLS_JS, undefined, HLS_JS_INTEGRITY)
                .then(() => {
                    const Hls = window.Hls;

                    if (cancelled) {
                        return;
                    }

                    if (!Hls?.isSupported()) {
                        onUnavailable();

                        return;
                    }

                    const instance = new Hls();
                    instance.on(Hls.Events.ERROR, (_event, data) => {
                        if (data.fatal) {
                            onUnavailable();
                        }
                    });
                    instance.loadSource(src);
                    instance.attachMedia(video);
                    stopHls = () => instance.destroy();
                    play();
                })
                .catch(() => onUnavailable());
        } else {
            video.src = src;
            play();
        }

        return () => {
            cancelled = true;
            stopHls?.();
            controls.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [src, hls]);

    useEffect(() => {
        if (element.current) {
            element.current.defaultPlaybackRate = rate;
            element.current.playbackRate = rate;
        }
    }, [rate]);

    const recover = () => {
        const video = element.current;

        if (!video || !refreshable || refreshes.current >= REFRESHES) {
            onUnavailable();

            return;
        }

        // The signed link ran out: ask Banij for a fresh one, from where it was.
        refreshes.current += 1;
        resumeTo.current = video.currentTime || resumeTo.current;
        video.src = `${src}${src.includes('?') ? '&' : '?'}fresh=${Date.now()}`;
        void video.play().catch(() => undefined);
    };

    return (
        <video
            ref={element}
            controls
            playsInline
            preload="metadata"
            poster={poster ?? undefined}
            controlsList="nodownload"
            className="size-full bg-black"
            onLoadedMetadata={(event) => {
                const media = event.currentTarget;
                media.playbackRate = rate;

                if (resumeTo.current > 0 && resumeTo.current < media.duration) {
                    media.currentTime = resumeTo.current;
                }
            }}
            onPlay={onPlay}
            onPause={onPause}
            onEnded={onEnded}
            onError={recover}
        />
    );
}
