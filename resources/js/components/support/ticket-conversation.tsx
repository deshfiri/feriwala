import {
    ArrowRightLeft,
    CircleDot,
    FileText,
    Flag,
    History,
    ImageIcon,
    Lock,
    UserCheck,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useRef } from 'react';
import { PersonAvatar, useAgo } from '@/components/support/support-ui';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/hooks/use-translation';
import type { SupportHistoryEntry, SupportMessage } from '@/types/support';

/**
 * A ticket as one chronological conversation: messages and the history of
 * what happened to it, interleaved by time. What is passed in is already what
 * the reader may see — the server never sends a partner an internal note.
 */
export default function TicketConversation({
    messages,
    history,
    olderMessages,
    viewer,
}: {
    messages: SupportMessage[];
    history: SupportHistoryEntry[];
    olderMessages: number;
    viewer: 'partner' | 'staff';
}) {
    const { t, locale } = useTranslation();
    const ago = useAgo();
    // A message arriving while the ticket is open is brought into view; the
    // page itself opens where it always has.
    const end = useRef<HTMLSpanElement>(null);
    const seen = useRef(messages.length);

    useEffect(() => {
        if (messages.length > seen.current) {
            end.current?.scrollIntoView?.({
                behavior: 'smooth',
                block: 'nearest',
            });
        }
        seen.current = messages.length;
    }, [messages.length]);

    const when = (iso: string) =>
        new Date(iso).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        });

    const items = [
        ...messages.map((message) => ({
            kind: 'message' as const,
            at: message.created_at,
            message,
        })),
        ...history.map((entry, index) => ({
            kind: 'history' as const,
            at: entry.at,
            entry,
            index,
        })),
    ].sort((a, b) => a.at.localeCompare(b.at));

    return (
        <ol className="grid gap-5" aria-label={t('support.conversation')}>
            {olderMessages > 0 && (
                <li className="text-muted-foreground text-center text-xs">
                    {t('support.older_messages', {
                        count: String(olderMessages),
                    })}
                </li>
            )}
            {items.map((item) => {
                if (item.kind === 'history') {
                    const Icon = HISTORY_ICONS[item.entry.type] ?? History;

                    return (
                        <li
                            key={`h-${item.index}`}
                            className="flex items-center gap-3"
                        >
                            <span className="bg-border h-px flex-1" />
                            <span className="text-muted-foreground bg-muted/60 inline-flex max-w-[80%] flex-wrap items-center justify-center gap-x-1.5 rounded-full px-3 py-1 text-center text-xs">
                                <Icon
                                    className="size-3.5 shrink-0"
                                    aria-hidden
                                />
                                {historyLine(item.entry, viewer, t)}
                                <span aria-hidden>·</span>
                                <time dateTime={item.at} title={when(item.at)}>
                                    {ago(item.at)}
                                </time>
                                {item.entry.reason && (
                                    <span className="basis-full italic">
                                        “{item.entry.reason}”
                                    </span>
                                )}
                            </span>
                            <span className="bg-border h-px flex-1" />
                        </li>
                    );
                }

                const message = item.message;
                const own = ownSide(message, viewer);
                const staff = message.from === 'staff';

                return (
                    <li
                        key={message.id}
                        className={cn(
                            'flex items-end gap-2.5',
                            own && 'flex-row-reverse',
                        )}
                    >
                        <PersonAvatar
                            name={message.author}
                            staff={staff}
                            className="mb-5"
                        />
                        <div
                            className={cn(
                                'grid max-w-[85%] min-w-0 gap-1',
                                own && 'justify-items-end',
                            )}
                        >
                            <header
                                className={cn(
                                    'flex flex-wrap items-center gap-x-2 text-xs',
                                    own && 'justify-end',
                                )}
                            >
                                <span className="font-medium">
                                    {message.author}
                                </span>
                                {(staff || viewer === 'staff') && (
                                    <span className="text-muted-foreground">
                                        {staff
                                            ? t('support.from_banij')
                                            : t('support.from_partner')}
                                    </span>
                                )}
                                {message.internal && (
                                    <span className="text-warning inline-flex items-center gap-1 font-medium">
                                        <Lock className="size-3" aria-hidden />
                                        {t('support.internal_note')}
                                    </span>
                                )}
                            </header>
                            <article
                                className={cn(
                                    'rounded-2xl border px-4 py-3 text-sm shadow-xs',
                                    own ? 'rounded-br-md' : 'rounded-bl-md',
                                    message.internal
                                        ? 'border-warning/40 bg-warning-subtle border-dashed'
                                        : own
                                          ? 'bg-brand-subtle border-brand/20'
                                          : 'bg-card',
                                )}
                            >
                                {message.body !== '' && (
                                    <p className="break-words whitespace-pre-wrap">
                                        {message.body}
                                    </p>
                                )}
                                {message.attachments.length > 0 && (
                                    <ul
                                        className={cn(
                                            'flex flex-wrap gap-2',
                                            message.body !== '' && 'mt-3',
                                        )}
                                    >
                                        {message.attachments.map((file) => (
                                            <li key={file.id}>
                                                <a
                                                    href={file.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="bg-background hover:bg-accent inline-flex max-w-64 items-center gap-2 rounded-lg border px-2.5 py-1.5 text-xs transition-colors"
                                                >
                                                    {file.mime_type.startsWith(
                                                        'image/',
                                                    ) ? (
                                                        <ImageIcon
                                                            className="text-muted-foreground size-4 shrink-0"
                                                            aria-hidden
                                                        />
                                                    ) : (
                                                        <FileText
                                                            className="text-muted-foreground size-4 shrink-0"
                                                            aria-hidden
                                                        />
                                                    )}
                                                    <span className="truncate font-medium">
                                                        {file.name}
                                                    </span>
                                                    <span className="text-muted-foreground shrink-0">
                                                        {formatSize(
                                                            file.size_bytes,
                                                        )}
                                                    </span>
                                                </a>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </article>
                            <time
                                dateTime={message.created_at}
                                title={when(message.created_at)}
                                className="text-muted-foreground px-1 text-[11px]"
                            >
                                {when(message.created_at)}
                            </time>
                        </div>
                    </li>
                );
            })}
            <li aria-hidden="true" className="h-0">
                <span ref={end} />
            </li>
        </ol>
    );
}

const HISTORY_ICONS: Record<SupportHistoryEntry['type'], LucideIcon> = {
    status: CircleDot,
    assigned: UserCheck,
    transferred: ArrowRightLeft,
    priority: Flag,
};

function ownSide(message: SupportMessage, viewer: 'partner' | 'staff') {
    return message.from === viewer;
}

function historyLine(
    entry: SupportHistoryEntry,
    viewer: 'partner' | 'staff',
    t: (key: string, replace?: Record<string, string>) => string,
): string {
    const who = viewer === 'staff' && entry.actor ? entry.actor : '';

    switch (entry.type) {
        case 'status':
            return t('support.history.status', {
                to: entry.to ?? '',
                who,
            }).trim();
        case 'assigned':
            return entry.to
                ? t('support.history.assigned', { to: entry.to, who })
                : t('support.history.unassigned', { who });
        case 'transferred':
            return t('support.history.transferred', {
                to: entry.to ?? '',
                who,
            });
        case 'priority':
            return t('support.history.priority', {
                to: entry.to ?? '',
                who,
            });
    }
}

export function formatSize(bytes: number): string {
    if (bytes >= 1024 * 1024) {
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    }

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
