/**
 * A YouTube video's length, read through a muted, hidden player (decided
 * 2026-12-14) — YouTube's oEmbed does not say it, Vimeo's does. Null when it
 * cannot be read in time — staff can type it.
 */
const TIMEOUT_MS = 15_000;

function withTimeout<T>(work: Promise<T>): Promise<T | null> {
    return Promise.race([
        work,
        new Promise<null>((resolve) =>
            window.setTimeout(() => resolve(null), TIMEOUT_MS),
        ),
    ]);
}

export function durationOfYoutube(id: string): Promise<number | null> {
    return withTimeout(
        new Promise<number | null>((resolve) => {
            const start = () => {
                if (!window.YT) {
                    resolve(null);

                    return;
                }

                const host = document.createElement('div');
                host.style.cssText =
                    'position:fixed;width:1px;height:1px;left:-10px;top:-10px;opacity:0;pointer-events:none';
                document.body.appendChild(host);

                const target = document.createElement('div');
                host.appendChild(target);

                const done = (seconds: number | null) => {
                    resolve(seconds);
                    window.setTimeout(() => {
                        player.destroy();
                        host.remove();
                    }, 0);
                };

                const player = new window.YT.Player(target, {
                    videoId: id,
                    host: 'https://www.youtube-nocookie.com',
                    playerVars: { autoplay: 1, mute: 1, controls: 0 },
                    events: {
                        onStateChange: () => {
                            const seconds = player.getDuration();

                            if (seconds > 0) {
                                done(Math.round(seconds));
                            }
                        },
                        onError: () => done(null),
                    },
                });
            };

            if (window.YT?.Player) {
                start();

                return;
            }

            const previous = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = () => {
                previous?.();
                start();
            };

            if (
                !document.querySelector(
                    'script[src="https://www.youtube.com/iframe_api"]',
                )
            ) {
                const script = document.createElement('script');
                script.src = 'https://www.youtube.com/iframe_api';
                script.async = true;
                script.onerror = () => resolve(null);
                document.head.appendChild(script);
            }
        }),
    );
}
