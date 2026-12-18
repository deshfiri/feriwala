import type {
    NotificationChannel,
    NotificationRow,
} from '@/types/announcements';

type Translate = (
    key: string,
    replacements?: Record<string, string | number>,
) => string;

/** A moment as the admin reads it: "18 Dec 2026, 10:30 AM". */
export function formatMoment(instant: string, locale: string): string {
    return new Date(instant).toLocaleString(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

/**
 * The one moment that matters for where a notification stands: when a draft
 * was last changed, when a scheduled one goes out, when it was sent or
 * archived.
 */
export function notificationMoment(
    row: Pick<
        NotificationRow,
        'status' | 'updated_at' | 'scheduled_at' | 'sent_at' | 'archived_at'
    >,
    t: Translate,
    locale: string,
): string | null {
    const at = {
        draft: row.updated_at,
        scheduled: row.scheduled_at,
        sending: row.sent_at,
        sent: row.sent_at,
        archived: row.archived_at,
    }[row.status.value];

    return at
        ? t(`announcements.moments.${row.status.value}`, {
              at: formatMoment(at, locale),
          })
        : null;
}

/**
 * "Email, SMS" — the channels a notification goes by, in words. `short` is
 * for a list's narrow column: "Email · SMS · Bell".
 */
export function channelNames(
    channels: NotificationChannel[],
    t: Translate,
    short = false,
): string {
    return channels
        .map((channel) =>
            t(
                `announcements.${short ? 'channel_short' : 'channel'}.${channel}`,
            ),
        )
        .join(short ? ' · ' : ', ');
}

/** How many SMS a text takes: 160/153 plain characters, 70/67 with Bangla. */
export function smsParts(text: string): number {
    if (text.length === 0) {
        return 0;
    }

    // eslint-disable-next-line no-control-regex
    const unicode = /[^\x00-\x7F]/.test(text);
    const single = unicode ? 70 : 160;
    const multi = unicode ? 67 : 153;

    return text.length <= single ? 1 : Math.ceil(text.length / multi);
}
