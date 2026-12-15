import { ChevronsUpDown } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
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

/**
 * A select you can type into, over a list the page already has. Arrow keys,
 * Enter and Escape work; leaving it without choosing keeps what was chosen.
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
            if (!box.current?.contains(event.target as Node)) {
                setTerm(null);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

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
            <ChevronsUpDown
                className="text-muted-foreground pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2"
                aria-hidden="true"
            />

            {open && (
                <ul
                    ref={list}
                    id={listId}
                    role="listbox"
                    className="bg-popover text-popover-foreground absolute z-50 mt-1 max-h-60 w-full overflow-y-auto rounded-xl border shadow-md"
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
                                <span className="min-w-0 truncate">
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
                </ul>
            )}
        </div>
    );
}
