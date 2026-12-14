/** "4:05", or "1:02:09" past an hour. */
export function formatDuration(
    seconds: number | null | undefined,
): string | null {
    if (seconds === null || seconds === undefined || seconds <= 0) {
        return null;
    }

    const whole = Math.round(seconds);
    const hours = Math.floor(whole / 3600);
    const minutes = Math.floor((whole % 3600) / 60);
    const rest = String(whole % 60).padStart(2, '0');

    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}`
        : `${minutes}:${rest}`;
}

/** "3 days ago", in the reader's language. */
export function timeAgo(
    iso: string | null,
    locale: string,
    now: number = Date.now(),
): string {
    if (iso === null) {
        return '';
    }

    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    const steps: [Intl.RelativeTimeFormatUnit, number][] = [
        ['second', 60],
        ['minute', 60],
        ['hour', 24],
        ['day', 30],
        ['month', 12],
    ];
    let value = Math.round((new Date(iso).getTime() - now) / 1000);

    for (const [unit, size] of steps) {
        if (Math.abs(value) < size) {
            return format.format(value, unit);
        }

        value = Math.round(value / size);
    }

    return format.format(value, 'year');
}
