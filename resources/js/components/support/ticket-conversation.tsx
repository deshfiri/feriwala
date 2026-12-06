import { FileText, Lock, Paperclip } from 'lucide-react';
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
        <ol className="grid gap-4" aria-label={t('support.conversation')}>
            {olderMessages > 0 && (
                <li className="text-muted-foreground text-center text-xs">
                    {t('support.older_messages', {
                        count: String(olderMessages),
                    })}
                </li>
            )}
            {items.map((item) =>
                item.kind === 'history' ? (
                    <li
                        key={`h-${item.index}`}
                        className="text-muted-foreground text-center text-xs"
                    >
                        {historyLine(item.entry, viewer, t)} ·{' '}
                        <time dateTime={item.at}>{when(item.at)}</time>
                        {item.entry.reason && (
                            <div className="mt-0.5 italic">
                                “{item.entry.reason}”
                            </div>
                        )}
                    </li>
                ) : (
                    <li
                        key={item.message.id}
                        className={cn(
                            'flex',
                            ownSide(item.message, viewer)
                                ? 'justify-end'
                                : 'justify-start',
                        )}
                    >
                        <article
                            className={cn(
                                'max-w-[85%] rounded-xl border px-4 py-3 text-sm shadow-xs',
                                item.message.internal
                                    ? 'border-warning/40 bg-warning-subtle'
                                    : ownSide(item.message, viewer)
                                      ? 'bg-brand-subtle border-brand/20'
                                      : 'bg-card',
                            )}
                        >
                            <header className="mb-1 flex flex-wrap items-center gap-x-2 text-xs">
                                <span className="font-medium">
                                    {item.message.from === 'staff' &&
                                    viewer === 'partner'
                                        ? t('support.banij_support', {
                                              name: item.message.author,
                                          })
                                        : item.message.author}
                                </span>
                                <time
                                    dateTime={item.message.created_at}
                                    className="text-muted-foreground"
                                >
                                    {when(item.message.created_at)}
                                </time>
                                {item.message.internal && (
                                    <span className="text-warning inline-flex items-center gap-1 font-medium">
                                        <Lock className="size-3" aria-hidden />
                                        {t('support.internal_note')}
                                    </span>
                                )}
                            </header>
                            {item.message.body !== '' && (
                                <p className="break-words whitespace-pre-wrap">
                                    {item.message.body}
                                </p>
                            )}
                            {item.message.attachments.length > 0 && (
                                <ul className="mt-2 grid gap-1">
                                    {item.message.attachments.map((file) => (
                                        <li key={file.id}>
                                            <a
                                                href={file.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex items-center gap-1.5 text-xs underline-offset-4 hover:underline"
                                            >
                                                {file.mime_type.startsWith(
                                                    'image/',
                                                ) ? (
                                                    <Paperclip
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                ) : (
                                                    <FileText
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                )}
                                                {file.name}
                                                <span className="text-muted-foreground">
                                                    (
                                                    {formatSize(
                                                        file.size_bytes,
                                                    )}
                                                    )
                                                </span>
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </article>
                    </li>
                ),
            )}
        </ol>
    );
}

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
