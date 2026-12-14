/**
 * A video's length and picture, read in the admin form (decided 2026-12-14,
 * file links 2026-12-15): YouTube's length through a muted, hidden player —
 * its oEmbed does not say it, Vimeo's does — and a file link's through a
 * hidden <video>. Null when it cannot be read in time — staff can type it.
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

/** The length of a video file or a direct link, read through a hidden <video>. */
export function durationOfMedia(src: string): Promise<number | null> {
    return withTimeout(
        new Promise<number | null>((resolve) => {
            const video = document.createElement('video');
            video.preload = 'metadata';
            video.muted = true;
            video.onloadedmetadata = () =>
                resolve(
                    Number.isFinite(video.duration) && video.duration > 0
                        ? Math.round(video.duration)
                        : null,
                );
            video.onerror = () => resolve(null);
            video.src = src;
        }),
    );
}

/**
 * A picture from a video file to use as its thumbnail (decided 2026-12-15):
 * the frame a tenth of the way in, at most two seconds, as a JPEG at most
 * 1280 wide. Null when it cannot be taken — the site holding the file must
 * allow it to be read (CORS); staff then choose a picture themselves.
 */
export function captureFrame(src: string): Promise<Blob | null> {
    return withTimeout(
        new Promise<Blob | null>((resolve) => {
            const video = document.createElement('video');
            video.crossOrigin = 'anonymous';
            video.preload = 'auto';
            video.muted = true;
            video.playsInline = true;
            video.onloadedmetadata = () => {
                video.currentTime = Math.min(2, (video.duration || 0) / 10);
            };
            video.onseeked = () => {
                try {
                    const width = Math.min(1280, video.videoWidth);
                    const height = Math.round(
                        (video.videoHeight / video.videoWidth) * width,
                    );
                    const canvas = document.createElement('canvas');
                    canvas.width = width;
                    canvas.height = height;
                    canvas
                        .getContext('2d')
                        ?.drawImage(video, 0, 0, width, height);
                    canvas.toBlob((blob) => resolve(blob), 'image/jpeg', 0.85);
                } catch {
                    resolve(null);
                }
            };
            video.onerror = () => resolve(null);
            video.src = src;
        }),
    );
}
