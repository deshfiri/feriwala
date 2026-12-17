import { Link } from '@inertiajs/react';
import { BookmarkPlus, MessageSquareQuote, Settings2 } from 'lucide-react';
import {
    useImperativeHandle,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent,
    type Ref,
} from 'react';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type SavedReply = {
    id: string;
    title: string;
    shortcut: string;
    body: string;
    team: boolean;
};

/** What the placeholders in a saved reply are filled with: `{partner}` → the partner's name. */
export type SavedReplyFill = Partial<
    Record<'partner' | 'owner' | 'ticket' | 'subject' | 'agent', string>
>;

/** The text after a "/" that starts a word, up to the caret, or null. */
const TRIGGER = /(^|\s)\/([a-z0-9-]*)$/;
const MAX_SHOWN = 9;

export function fillSavedReply(body: string, fill: SavedReplyFill): string {
    return body.replace(
        /\{(partner|owner|ticket|subject|agent)\}/g,
        (whole, key: keyof SavedReplyFill) => fill[key] ?? whole,
    );
}

/**
 * The reply box with saved replies: type "/" and the list opens under it,
 * numbered. A number picks one (while nothing has been typed after the "/"),
 * typing narrows it by shortcut or title, ↑ ↓ move, Enter or Tab inserts and
 * Esc closes. The "/word" is replaced by the reply, its placeholders filled in.
 */
export default function SavedReplyComposer({
    replies,
    fill,
    id,
    name,
    placeholder,
    manageUrl,
    compact = false,
    controls,
    textareaClassName,
    onInput,
}: {
    replies: SavedReply[];
    fill: SavedReplyFill;
    id: string;
    name: string;
    placeholder: string;
    manageUrl?: string;
    /**
     * Inside the reply box at the foot of a ticket: no button row of its own
     * (the box's toolbar opens the list through `controls`) and the list opens
     * upwards, where there is room.
     */
    compact?: boolean;
    controls?: Ref<{ openList: () => void }>;
    textareaClassName?: string;
    onInput?: (element: HTMLTextAreaElement) => void;
}) {
    const { t } = useTranslation();
    const field = useRef<HTMLTextAreaElement>(null);
    const [value, setValue] = useState('');
    const [query, setQuery] = useState<string | null>(null);
    const [active, setActive] = useState(0);

    const matches = useMemo(() => {
        if (query === null) {
            return [];
        }

        const needle = query.toLowerCase();

        return replies
            .filter(
                (reply) =>
                    reply.shortcut.startsWith(needle) ||
                    reply.title.toLowerCase().includes(needle),
            )
            .slice(0, MAX_SHOWN);
    }, [replies, query]);

    const open = query !== null;

    const readTrigger = (text: string, caret: number) => {
        const match = TRIGGER.exec(text.slice(0, caret));

        setQuery(match ? match[2] : null);
        setActive(0);
    };

    const insert = (reply: SavedReply) => {
        const element = field.current;
        const caret = element?.selectionStart ?? value.length;
        const before = value.slice(0, caret);
        const match = TRIGGER.exec(before);
        const start = match ? caret - match[2].length - 1 : caret;
        const text = fillSavedReply(reply.body, fill);
        const next = value.slice(0, start) + text + value.slice(caret);

        setValue(next);
        setQuery(null);

        requestAnimationFrame(() => {
            element?.focus();
            element?.setSelectionRange(
                start + text.length,
                start + text.length,
            );
        });
    };

    const openList = () => {
        const element = field.current;
        const caret = element?.selectionStart ?? value.length;
        const needsSpace = caret > 0 && !/\s/.test(value[caret - 1] ?? ' ');
        const next =
            value.slice(0, caret) +
            (needsSpace ? ' /' : '/') +
            value.slice(caret);
        const at = caret + (needsSpace ? 2 : 1);

        setValue(next);
        setQuery('');
        setActive(0);

        requestAnimationFrame(() => {
            element?.focus();
            element?.setSelectionRange(at, at);
        });
    };

    useImperativeHandle(controls, () => ({ openList }));

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (!open) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            setQuery(null);

            return;
        }

        if (matches.length === 0) {
            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActive(
                (current) =>
                    (current +
                        (event.key === 'ArrowDown' ? 1 : -1) +
                        matches.length) %
                    matches.length,
            );

            return;
        }

        if (event.key === 'Enter' || event.key === 'Tab') {
            event.preventDefault();
            insert(matches[active] ?? matches[0]);

            return;
        }

        // A number picks straight away, while nothing narrows the list yet.
        if (query === '' && /^[1-9]$/.test(event.key)) {
            const pick = matches[Number(event.key) - 1];

            if (pick) {
                event.preventDefault();
                insert(pick);
            }
        }
    };

    return (
        <div className="grid gap-2">
            <div className="relative">
                <Textarea
                    ref={field}
                    id={id}
                    name={name}
                    rows={compact ? 2 : 5}
                    maxLength={10000}
                    placeholder={placeholder}
                    className={cn(
                        !compact && 'min-h-32 resize-y',
                        textareaClassName,
                    )}
                    value={value}
                    role="combobox"
                    aria-expanded={open}
                    aria-controls={`${id}-saved`}
                    aria-autocomplete="list"
                    onChange={(event) => {
                        setValue(event.target.value);
                        onInput?.(event.target);
                        readTrigger(
                            event.target.value,
                            event.target.selectionStart,
                        );
                    }}
                    onKeyDown={onKeyDown}
                    onBlur={() => setTimeout(() => setQuery(null), 150)}
                />

                {open && (
                    <div
                        id={`${id}-saved`}
                        role="listbox"
                        aria-label={t('support.saved_replies.title')}
                        className={cn(
                            'bg-popover absolute inset-x-0 z-20 max-h-80 overflow-y-auto rounded-lg border p-1 shadow-lg',
                            compact ? 'bottom-full mb-2' : 'top-full mt-1',
                        )}
                    >
                        {matches.length === 0 ? (
                            <p className="text-muted-foreground px-3 py-2 text-sm">
                                {replies.length === 0
                                    ? t('support.saved_replies.none_yet')
                                    : t('support.saved_replies.no_match')}
                            </p>
                        ) : (
                            matches.map((reply, index) => (
                                <button
                                    key={reply.id}
                                    type="button"
                                    role="option"
                                    aria-selected={index === active}
                                    onMouseDown={(event) =>
                                        event.preventDefault()
                                    }
                                    onMouseEnter={() => setActive(index)}
                                    onClick={() => insert(reply)}
                                    className={cn(
                                        'flex w-full items-start gap-3 rounded-md px-3 py-2 text-left',
                                        index === active && 'bg-accent',
                                    )}
                                >
                                    <kbd className="bg-muted text-muted-foreground mt-0.5 inline-flex size-5 shrink-0 items-center justify-center rounded border font-mono text-[11px]">
                                        {index + 1}
                                    </kbd>
                                    <span className="grid min-w-0 flex-1 gap-0.5">
                                        <span className="flex items-center gap-2 text-sm font-medium">
                                            <span className="truncate">
                                                {reply.title}
                                            </span>
                                            <span className="text-muted-foreground font-mono text-xs">
                                                /{reply.shortcut}
                                            </span>
                                            {reply.team && (
                                                <span className="bg-info-subtle text-info rounded px-1.5 text-[10px] font-medium">
                                                    {t(
                                                        'support.saved_replies.team_badge',
                                                    )}
                                                </span>
                                            )}
                                        </span>
                                        <span className="text-muted-foreground line-clamp-2 text-xs">
                                            {fillSavedReply(reply.body, fill)}
                                        </span>
                                    </span>
                                </button>
                            ))
                        )}
                        <div className="text-muted-foreground flex items-center justify-between gap-3 border-t px-3 pt-2 pb-1 text-[11px]">
                            <span>{t('support.saved_replies.keys_hint')}</span>
                            {/* In the reply box the list is the way to its settings: no button row of its own. */}
                            {compact && manageUrl && (
                                <Link
                                    href={manageUrl}
                                    onMouseDown={(event) =>
                                        event.preventDefault()
                                    }
                                    className="text-brand shrink-0 font-medium underline-offset-4 hover:underline"
                                >
                                    {t('support.saved_replies.manage')}
                                </Link>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {!compact && (
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={openList}
                    >
                        <MessageSquareQuote aria-hidden="true" />
                        {t('support.saved_replies.insert')}
                    </Button>
                    {/* On a phone the two buttons share a row and the hint goes under them. */}
                    <span className="text-muted-foreground text-xs max-sm:order-last max-sm:basis-full">
                        {t('support.saved_replies.slash_hint')}
                    </span>
                    {manageUrl && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="ml-auto"
                            asChild
                        >
                            <Link href={manageUrl}>
                                {replies.length === 0 ? (
                                    <BookmarkPlus aria-hidden="true" />
                                ) : (
                                    <Settings2 aria-hidden="true" />
                                )}
                                {t('support.saved_replies.manage')}
                            </Link>
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}
