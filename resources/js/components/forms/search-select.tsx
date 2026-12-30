import {
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { CSSProperties, KeyboardEvent, ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronDown } from '@/components/icons';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type SearchOption = {
    id: string;
    label: string;
    /** Other words that find it: another spelling, the other language. */
    words?: string[];
    /** A small note beside it. */
    note?: string;
};

/** Letters and digits only, so "Amin-Bazar" is found by "aminbazar". */
export const plainText = (text: string) =>
    text.toLowerCase().replace(/[^\p{L}\p{M}\p{N}]/gu, '');

/** The open list's most height, and the least room it settles for below the field. */
const LIST_HEIGHT = 320;
const LEAST_BELOW = 240;
/** The least width of the list: a half-width field still shows whole names. */
const LIST_WIDTH = 256;
const GAP = 4;
const EDGE = 8;

/** The dialog or sheet the field is in, if any. */
const dialogOf = (field: HTMLElement) =>
    field.closest<HTMLElement>('[role="dialog"], [role="alertdialog"]');

/**
 * Where the open list floats: under the field, or over it when there is little
 * room below and more above. Never past the screen (less a phone's keyboard)
 * or the dialog that would cut it off.
 */
function floatingPlace(
    field: HTMLElement,
    dialog: HTMLElement | null,
): CSSProperties {
    const rect = field.getBoundingClientRect();
    const screen = window.visualViewport;
    const around = dialog?.getBoundingClientRect();
    const top = Math.max(screen?.offsetTop ?? 0, around?.top ?? 0);
    const bottom = Math.min(
        (screen?.offsetTop ?? 0) + (screen?.height ?? window.innerHeight),
        around?.bottom ?? Infinity,
    );
    const start = Math.max(0, around?.left ?? 0) + EDGE;
    const end = Math.min(window.innerWidth, around?.right ?? Infinity) - EDGE;

    const below = bottom - rect.bottom - GAP - EDGE;
    const above = rect.top - top - GAP - EDGE;
    const up = below < LEAST_BELOW && above > below;
    const width = Math.max(rect.width, Math.min(LIST_WIDTH, end - start));
    const left = Math.max(start, Math.min(rect.left, end - width));
    const size = {
        width,
        maxHeight: Math.max(0, Math.min(LIST_HEIGHT, up ? above : below)),
    };

    if (!dialog || !around) {
        return {
            ...size,
            position: 'fixed',
            left,
            ...(up
                ? { bottom: window.innerHeight - rect.top + GAP }
                : { top: rect.bottom + GAP }),
        };
    }

    // A dialog is its own frame: measured from inside its border.
    const y = around.top + dialog.clientTop - dialog.scrollTop;

    return {
        ...size,
        position: 'absolute',
        left: left - around.left - dialog.clientLeft + dialog.scrollLeft,
        ...(up
            ? { bottom: y + dialog.clientHeight - rect.top + GAP }
            : { top: rect.bottom - y + GAP }),
    };
}

/**
 * A select you can type into, over a list the page already has. Arrow keys,
 * Enter and Escape work; leaving it without choosing keeps what was chosen.
 *
 * The open list floats over everything, so a card or a scrolling form that
 * clips what runs past its edge never cuts it short. Inside a dialog or a sheet
 * it floats over that dialog's own content, where the dialog keeps it working.
 */
export default function SearchSelect({
    id,
    value,
    options,
    onSelect,
    placeholder,
    disabled,
    loading,
    invalid,
    openSignal = 0,
}: {
    id: string;
    /** The chosen option's id, or an empty string. */
    value: string;
    options: SearchOption[];
    onSelect: (option: SearchOption) => void;
    placeholder?: string;
    disabled?: boolean;
    loading?: boolean;
    invalid?: boolean;
    /** Each new number above 0 opens the list and puts the cursor in the field. */
    openSignal?: number;
}) {
    const { t } = useTranslation();
    const listId = useId();
    const box = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const [term, setTerm] = useState<string | null>(null);
    const [active, setActive] = useState(0);
    const [place, setPlace] = useState<{
        into: HTMLElement;
        style: CSSProperties;
    } | null>(null);

    const open = term !== null && !disabled;
    const placed = place !== null;
    const chosen = options.find((option) => option.id === value);

    const found = useMemo(() => {
        const wanted = plainText(term ?? '');

        return wanted === ''
            ? options
            : options.filter((option) =>
                  [option.label, ...(option.words ?? [])].some((word) =>
                      plainText(word).includes(wanted),
                  ),
              );
    }, [options, term]);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            const target = event.target as Node;

            if (
                !box.current?.contains(target) &&
                !list.current?.contains(target)
            ) {
                setTerm(null);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    // Follows the field as the page or the form scrolls, the screen changes
    // size, or a phone's keyboard opens.
    useLayoutEffect(() => {
        const field = box.current;

        if (!open || !field) {
            setPlace(null);

            return;
        }

        const dialog = dialogOf(field);
        const put = () =>
            setPlace({
                into: dialog ?? document.body,
                style: floatingPlace(field, dialog),
            });
        let frame = 0;
        const follow = (event?: Event) => {
            // The list's own scrolling moves nothing.
            if (event?.target === list.current && list.current !== null) {
                return;
            }

            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(put);
        };

        put();
        window.addEventListener('scroll', follow, true);
        window.addEventListener('resize', follow);
        window.visualViewport?.addEventListener('resize', follow);

        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('scroll', follow, true);
            window.removeEventListener('resize', follow);
            window.visualViewport?.removeEventListener('resize', follow);
        };
    }, [open]);

    useEffect(() => {
        list.current
            ?.querySelector('[aria-selected="true"]')
            ?.scrollIntoView?.({ block: 'nearest' });
    }, [active, placed]);

    const choose = (option: SearchOption) => {
        onSelect(option);
        setTerm(null);
    };

    const start = () => {
        if (term === null) {
            setTerm('');
            setActive(
                Math.max(
                    0,
                    options.findIndex((option) => option.id === value),
                ),
            );
        }
    };

    const opened = useRef(0);

    useEffect(() => {
        if (openSignal > opened.current && !disabled) {
            opened.current = openSignal;
            input.current?.focus();
            start();
        }
    });

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            start();
            setActive((index) =>
                open ? Math.min(index + 1, found.length - 1) : index,
            );
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter' && open) {
            // Never submits the form half-way through choosing.
            event.preventDefault();

            if (found[active]) {
                choose(found[active]);
            }
        } else if (event.key === 'Escape' && open) {
            event.stopPropagation();
            setTerm(null);
        } else if (event.key === 'Tab') {
            setTerm(null);
        }
    };

    const floating = (content: ReactNode) =>
        place ? createPortal(content, place.into) : null;

    return (
        <div ref={box} className="relative">
            <Input
                ref={input}
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-invalid={invalid ? true : undefined}
                autoComplete="off"
                className="pe-9"
                disabled={disabled}
                placeholder={
                    open
                        ? (chosen?.label ?? t('address.select.search'))
                        : (placeholder ?? t('address.select.placeholder'))
                }
                value={term ?? chosen?.label ?? ''}
                onChange={(event) => {
                    setTerm(event.target.value);
                    setActive(0);
                }}
                // Opens on a click or a key, never by being focused: a dialog
                // focuses its first field. Typing replaces what was chosen.
                onFocus={(event) => event.currentTarget.select()}
                onClick={start}
                onKeyDown={onKeyDown}
            />
            <ChevronDown
                className="text-muted-foreground pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2"
                aria-hidden="true"
            />

            {open &&
                floating(
                    <ul
                        ref={list}
                        id={listId}
                        role="listbox"
                        // Opens at every menu's pace (motion.css).
                        data-slot="menu-panel"
                        style={place?.style}
                        className="bg-popover text-popover-foreground animate-in fade-in-0 z-50 origin-top overflow-y-auto overscroll-contain rounded-xl border shadow-md motion-reduce:animate-none"
                    >
                        {found.length === 0 ? (
                            <li className="text-muted-foreground px-3 py-2 text-sm">
                                {t(
                                    loading
                                        ? 'address.select.loading'
                                        : 'address.select.nothing',
                                )}
                            </li>
                        ) : (
                            found.map((option, index) => (
                                <li
                                    key={option.id}
                                    role="option"
                                    aria-selected={index === active}
                                    // The field keeps the cursor; the click chooses.
                                    onMouseDown={(event) =>
                                        event.preventDefault()
                                    }
                                    onClick={() => choose(option)}
                                    onMouseEnter={() => setActive(index)}
                                    className={cn(
                                        'flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-sm pointer-coarse:py-2.5',
                                        index === active && 'bg-accent',
                                        option.id === value && 'font-medium',
                                    )}
                                >
                                    <span className="min-w-0 break-words">
                                        {option.label}
                                    </span>
                                    {option.note && (
                                        <span className="text-muted-foreground shrink-0 text-xs">
                                            {option.note}
                                        </span>
                                    )}
                                    {option.id === value && (
                                        <Check
                                            className="text-brand size-4 shrink-0"
                                            aria-hidden="true"
                                        />
                                    )}
                                </li>
                            ))
                        )}
                    </ul>,
                )}
        </div>
    );
}
