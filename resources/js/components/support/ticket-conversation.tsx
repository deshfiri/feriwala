import { Fragment, useState } from 'react';
import {
    ArrowRightLeft,
    CircleDot,
    FileText,
    Flag,
    History,
    Lock,
    Pencil,
    UserCheck,
    type LucideIcon,
} from '@/components/icons';
import MessageEditor, {
    type MessageEditForm,
} from '@/components/support/message-editor';
import { PersonAvatar, useAgo } from '@/components/support/support-ui';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/hooks/use-translation';
import type {
    SupportAttachment,
    SupportHistoryEntry,
    SupportMessage,
} from '@/types/support';

/** Messages from one person this close together read as one turn: one name, one picture. */
const SAME_TURN_MS = 5 * 60 * 1000;

/**
 * A ticket as one chronological conversation: messages and the history of
 * what happened to it, interleaved by time, under a heading for each day. What
 * is passed in is already what the reader may see — the server never sends a
 * partner an internal note.
 *
 * An agent changes the words of their own messages here (`editForm`), one at a
 * time; everybody then sees "Edited" beside its time.
 *
 * Bringing the newest message into view is the page's work
 * ({@see TicketWorkspace}), as it knows where the reader is.
 */
export default function TicketConversation({
    messages,
    history,
    olderMessages,
    viewer,
    editForm,
}: {
    messages: SupportMessage[];
    history: SupportHistoryEntry[];
    olderMessages: number;
    viewer: 'partner' | 'vendor' | 'staff';
    /** Staff only: where a message's new words are sent, by its id. */
    editForm?: (messageId: string) => MessageEditForm;
}) {
    const { t, locale } = useTranslation();
    const ago = useAgo();
    const [editing, setEditing] = useState<string | null>(null);

    const when = (iso: string) =>
        new Date(iso).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        });
    const clock = (iso: string) =>
        new Date(iso).toLocaleTimeString(locale, {
            hour: 'numeric',
            minute: '2-digit',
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
        <ol className="grid gap-1" aria-label={t('support.conversation')}>
            {olderMessages > 0 && (
                <li className="text-muted-foreground pb-3 text-center text-xs">
                    {t('support.older_messages', {
                        count: String(olderMessages),
                    })}
                </li>
            )}
            {items.map((item, position) => {
                const previous = items[position - 1];
                const newDay =
                    previous === undefined ||
                    dayOf(previous.at) !== dayOf(item.at);
                const day = newDay ? (
                    <li
                        className="flex items-center gap-3 py-3"
                        data-test="ticket-day"
                    >
                        <span className="bg-border h-px flex-1" />
                        <span className="text-muted-foreground text-xs font-medium">
                            {dayLabel(item.at, locale, t)}
                        </span>
                        <span className="bg-border h-px flex-1" />
                    </li>
                ) : null;

                if (item.kind === 'history') {
                    const Icon = HISTORY_ICONS[item.entry.type] ?? History;

                    return (
                        <Fragment key={`h-${item.index}`}>
                            {day}
                            <li className="flex justify-center py-2">
                                <span className="text-muted-foreground bg-muted/60 inline-flex max-w-[90%] flex-wrap items-center justify-center gap-x-1.5 rounded-full px-3 py-1 text-center text-xs">
                                    <Icon
                                        className="size-3.5 shrink-0"
                                        aria-hidden
                                    />
                                    {historyLine(item.entry, viewer, t)}
                                    <span aria-hidden>·</span>
                                    <time
                                        dateTime={item.at}
                                        title={when(item.at)}
                                    >
                                        {ago(item.at)}
                                    </time>
                                    {item.entry.reason && (
                                        <span className="basis-full italic">
                                            “{item.entry.reason}”
                                        </span>
                                    )}
                                </span>
                            </li>
                        </Fragment>
                    );
                }

                const message = item.message;
                const own = message.from === viewer;
                const staff = message.from === 'staff';
                const before =
                    previous?.kind === 'message' && !newDay
                        ? previous.message
                        : null;
                // A second message straight after the first, from the same person, in the same kind.
                const continues =
                    before !== null &&
                    before.author === message.author &&
                    before.internal === message.internal &&
                    Date.parse(message.created_at) -
                        Date.parse(before.created_at) <
                        SAME_TURN_MS;
                const images = message.attachments.filter((file) =>
                    file.mime_type.startsWith('image/'),
                );
                const mayEdit =
                    editForm !== undefined && message.can_edit === true;
                const beingEdited = mayEdit && editing === message.id;
                const others = message.attachments.filter(
                    (file) => !file.mime_type.startsWith('image/'),
                );

                return (
                    <Fragment key={message.id}>
                        {day}
                        <li
                            className={cn(
                                'group/message flex items-start gap-2.5',
                                own && 'flex-row-reverse',
                                continues ? 'pt-0.5' : 'pt-3',
                            )}
                            data-test="ticket-message"
                        >
                            {continues ? (
                                <span className="w-8 shrink-0" aria-hidden />
                            ) : (
                                <PersonAvatar
                                    name={message.author}
                                    staff={staff}
                                />
                            )}
                            <div
                                className={cn(
                                    'grid max-w-[min(85%,42rem)] min-w-0 gap-1',
                                    own && 'justify-items-end',
                                    beingEdited && 'w-full',
                                )}
                            >
                                {!continues && (
                                    <header
                                        className={cn(
                                            'flex flex-wrap items-baseline gap-x-2 text-xs',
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
                                                    : message.from === 'vendor'
                                                      ? t('support.from_vendor')
                                                      : t(
                                                            'support.from_partner',
                                                        )}
                                            </span>
                                        )}
                                        {message.internal && (
                                            <span className="text-warning inline-flex items-center gap-1 font-medium">
                                                <Lock
                                                    className="size-3"
                                                    aria-hidden
                                                />
                                                {t('support.internal_note')}
                                            </span>
                                        )}
                                    </header>
                                )}
                                <article
                                    className={cn(
                                        'rounded-2xl border px-3.5 py-2.5 text-sm',
                                        own ? 'rounded-tr-md' : 'rounded-tl-md',
                                        message.internal
                                            ? 'border-warning/40 bg-warning-subtle border-dashed'
                                            : own
                                              ? 'bg-brand-subtle border-brand/20'
                                              : 'bg-muted/50',
                                        beingEdited && 'w-full',
                                    )}
                                >
                                    {beingEdited ? (
                                        <MessageEditor
                                            form={editForm(message.id)}
                                            body={message.body}
                                            internal={message.internal}
                                            onDone={() => setEditing(null)}
                                        />
                                    ) : (
                                        message.body !== '' && (
                                            <p className="break-words whitespace-pre-wrap">
                                                {message.body}
                                            </p>
                                        )
                                    )}
                                    {images.length > 0 && (
                                        <ul
                                            className={cn(
                                                'flex flex-wrap gap-2',
                                                message.body !== '' && 'mt-2.5',
                                            )}
                                        >
                                            {images.map((file) => (
                                                <li key={file.id}>
                                                    <a
                                                        href={file.url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="focus-visible:ring-ring block overflow-hidden rounded-lg border focus-visible:ring-2 focus-visible:outline-none"
                                                        title={file.name}
                                                    >
                                                        <img
                                                            src={file.url}
                                                            alt={file.name}
                                                            loading="lazy"
                                                            className="bg-background h-32 max-w-56 object-cover sm:h-36"
                                                        />
                                                    </a>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    {others.length > 0 && (
                                        <ul
                                            className={cn(
                                                'flex flex-wrap gap-2',
                                                (message.body !== '' ||
                                                    images.length > 0) &&
                                                    'mt-2.5',
                                            )}
                                        >
                                            {others.map((file) => (
                                                <li key={file.id}>
                                                    <FileChip file={file} />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </article>
                                <div className="text-muted-foreground flex items-center gap-1.5 px-1 text-[11px]">
                                    {mayEdit && !beingEdited && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setEditing(message.id)
                                            }
                                            aria-label={t(
                                                'support.edit_message',
                                            )}
                                            className={cn(
                                                'hover:text-foreground focus-visible:ring-ring inline-flex items-center gap-1 rounded-sm font-medium focus-visible:ring-2 focus-visible:outline-none',
                                                // Out of the way until pointed at. On a touch screen always there,
                                                // as the pencil alone with room for a finger.
                                                'opacity-0 group-hover/message:opacity-100 focus-visible:opacity-100 pointer-coarse:-m-2.5 pointer-coarse:p-2.5 pointer-coarse:opacity-100',
                                            )}
                                        >
                                            <Pencil
                                                className="size-3 pointer-coarse:size-3.5"
                                                aria-hidden
                                            />
                                            <span className="pointer-coarse:sr-only">
                                                {t('common.actions.edit')}
                                            </span>
                                        </button>
                                    )}
                                    {message.edited_at && (
                                        <span
                                            title={when(message.edited_at)}
                                            data-test="ticket-message-edited"
                                        >
                                            {t('support.edited')} ·
                                        </span>
                                    )}
                                    <time
                                        dateTime={message.created_at}
                                        title={when(message.created_at)}
                                    >
                                        {clock(message.created_at)}
                                    </time>
                                </div>
                            </div>
                        </li>
                    </Fragment>
                );
            })}
        </ol>
    );
}

function FileChip({ file }: { file: SupportAttachment }) {
    return (
        <a
            href={file.url}
            target="_blank"
            rel="noopener noreferrer"
            className="bg-background hover:bg-accent inline-flex max-w-64 items-center gap-2 rounded-lg border px-2.5 py-1.5 text-xs transition-colors"
        >
            <FileText
                className="text-muted-foreground size-4 shrink-0"
                aria-hidden
            />
            <span className="truncate font-medium">{file.name}</span>
            <span className="text-muted-foreground shrink-0">
                {formatSize(file.size_bytes)}
            </span>
        </a>
    );
}

const HISTORY_ICONS: Record<SupportHistoryEntry['type'], LucideIcon> = {
    status: CircleDot,
    assigned: UserCheck,
    transferred: ArrowRightLeft,
    priority: Flag,
};

/** The reader's own calendar day of a moment, for grouping. */
function dayOf(iso: string): string {
    const date = new Date(iso);

    return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

function dayLabel(
    iso: string,
    locale: string,
    t: (key: string, replace?: Record<string, string>) => string,
): string {
    const date = new Date(iso);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);

    if (dayOf(iso) === dayOf(today.toISOString())) {
        return t('support.day_today');
    }

    if (dayOf(iso) === dayOf(yesterday.toISOString())) {
        return t('support.day_yesterday');
    }

    return date.toLocaleDateString(locale, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        ...(date.getFullYear() === today.getFullYear()
            ? {}
            : { year: 'numeric' }),
    });
}

function historyLine(
    entry: SupportHistoryEntry,
    viewer: 'partner' | 'vendor' | 'staff',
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
