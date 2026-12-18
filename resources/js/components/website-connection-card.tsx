import { Link } from '@inertiajs/react';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

/** How a website's connection stands, as the server worked it out (D80). */
export type WebsiteConnectionState = {
    state: string;
    status: string;
    label: string;
    reason: string;
    /** What the store answered, or where it moved to, for a named problem. */
    detail?: string | null;
    since?: string | null;
};

export const websiteConnectionTones: Record<string, StatusTone> = {
    action_required: 'danger',
    disconnected: 'neutral',
    reconnecting: 'warning',
    degraded: 'warning',
    synchronizing: 'info',
    connected: 'success',
    not_connected: 'neutral',
};

export function websiteConnectionTone(status: string): StatusTone {
    return websiteConnectionTones[status] ?? 'neutral';
}

/**
 * How a partner website's store is connected, for staff: one word, what is the
 * matter in a sentence, when the store was last heard from, and the way to its
 * connection page. The words are the server's; nothing here works them out.
 */
export default function WebsiteConnectionCard({
    connection,
    lastHeardAt,
    lastDeliveryAt,
    href,
}: {
    connection: WebsiteConnectionState;
    lastHeardAt: string | null;
    lastDeliveryAt: string | null;
    href?: string;
}) {
    const { t, locale } = useTranslation();
    const when = (value: string | null) =>
        value
            ? new Date(value).toLocaleString(locale)
            : t('website.integration.never');

    return (
        <section
            aria-label={t('website.connection.title')}
            className="bg-card flex flex-wrap items-start justify-between gap-4 rounded-xl border p-4 sm:p-5"
            data-test="website-connection"
        >
            <div className="min-w-0 space-y-2">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-medium">
                        {t('website.connection.title')}
                    </span>
                    <StatusPill
                        tone={websiteConnectionTone(connection.status)}
                        label={connection.label}
                    />
                </div>
                <p className="text-sm">{connection.reason}</p>
                {connection.detail && (
                    <p className="text-muted-foreground font-mono text-xs break-all">
                        {connection.detail}
                    </p>
                )}
                <dl className="text-muted-foreground flex flex-wrap gap-x-4 gap-y-1 text-xs">
                    <div className="flex gap-1">
                        <dt>{t('website.connection.last_heard')}:</dt>
                        <dd>{when(lastHeardAt)}</dd>
                    </div>
                    <div className="flex gap-1">
                        <dt>{t('website.connection.last_delivery')}:</dt>
                        <dd>{when(lastDeliveryAt)}</dd>
                    </div>
                </dl>
            </div>
            {href && (
                <Button size="sm" variant="outline" asChild>
                    <Link href={href}>{t('website.connection.open')}</Link>
                </Button>
            )}
        </section>
    );
}
