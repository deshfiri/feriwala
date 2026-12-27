import { ChevronDown } from 'lucide-react';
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

/** The list's most height: `max-h-60`. */
const LIST_HEIGHT = 240;

/**
 * Where the open list floats on the page: under the field, or over it when
 * the screen has no room below and more above.
 */
function floatingPlace(field: HTMLElement): CSSProperties {
    const rect = field.getBoundingClientRect();
    const below = window.innerHeight - rect.bottom;
    const above = rect.top;
    const up = below < LIST_HEIGHT + 8 && above > below;

    return {
        position: 'fixed',
        left: rect.left,
        width: rect.width,
        ...(up
            ? { bottom: window.innerHeight - rect.top + 4 }
            : { top: rect.bottom + 4 }),
    };
}

/**
 * A select you can type into, over a list the page already has. Arrow keys,
 * Enter and Escape work; leaving it without choosing keeps what was chosen.
 *
 * On a page the open list floats over everything, so a card that clips what
 * runs past its edge (a section card does) never cuts it short. Inside a
 * dialog or a sheet it stays in place, where the dialog keeps it working.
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
}) {
    const { t } = useTranslation();
    const listId = useId();
    const box = useRef<HTMLDivElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const [term, setTerm] = useState<string | null>(null);
    const [active, setActive] = useState(0);
    const [place, setPlace] = useState<CSSProperties | null>(null);

    const open = term !== null && !disabled;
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

    // Floats only on a page, never inside a dialog, and follows the field as
    // the page scrolls or the screen changes size.
    useLayoutEffect(() => {
        const field = box.current;

        if (!open || !field || field.closest('[role="dialog"]')) {
            setPlace(null);

            return;
        }

        let frame = 0;
        const follow = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => setPlace(floatingPlace(field)));
        };

        setPlace(floatingPlace(field));
        window.addEventListener('scroll', follow, true);
        window.addEventListener('resize', follow);

        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('scroll', follow, true);
            window.removeEventListener('resize', follow);
        };
    }, [open]);

    useEffect(() => {
        list.current
            ?.querySelector('[aria-selected="true"]')
            ?.scrollIntoView?.({ block: 'nearest' });
    }, [active]);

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
        place ? createPortal(content, document.body) : content;

    return (
        <div ref={box} className="relative">
            <Input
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
                        style={place ?? undefined}
                        className={cn(
                            'bg-popover text-popover-foreground animate-in fade-in-0 z-50 max-h-60 origin-top overflow-y-auto rounded-xl border shadow-md motion-reduce:animate-none',
                            !place && 'absolute mt-1 w-full',
                        )}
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
                                    onMouseDown={(event) => {
                                        event.preventDefault();
                                        choose(option);
                                    }}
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
                                </li>
                            ))
                        )}
                    </ul>,
                )}
        </div>
    );
}
