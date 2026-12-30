import {
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { KeyboardEvent, RefObject } from 'react';
import { Search } from '@/components/icons';
import CountryFlag from '@/components/country-flag';
import { plainText } from '@/components/forms/search-select';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type CountryOption = {
    value: string;
    label: string;
    /** Calling code, without the plus. */
    code?: string;
};

/**
 * The panel a country is chosen from: a search box over every country with its
 * flag. Sits under its `box`, and closes on a choice, Escape or a click away.
 */
export default function CountryList({
    box,
    options,
    value,
    label,
    onSelect,
    onClose,
}: {
    /** The control it belongs to; a click inside it does not close the panel. */
    box: RefObject<HTMLElement | null>;
    options: CountryOption[];
    value: string;
    label: string;
    onSelect: (value: string) => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const listId = useId();
    const list = useRef<HTMLUListElement>(null);
    const search = useRef<HTMLInputElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    const [up, setUp] = useState(false);
    const [term, setTerm] = useState('');
    const [active, setActive] = useState(() =>
        Math.max(
            0,
            options.findIndex((option) => option.value === value),
        ),
    );

    const found = useMemo(() => {
        const wanted = plainText(term);

        return wanted === ''
            ? options
            : options.filter(
                  (option) =>
                      plainText(option.label.normalize('NFD')).includes(
                          plainText(term.normalize('NFD')),
                      ) ||
                      plainText(
                          option.label.normalize('NFD').replace(/\p{M}/gu, ''),
                      ).includes(wanted) ||
                      option.value.toLowerCase() === wanted ||
                      (option.code ?? '').startsWith(wanted),
              );
    }, [options, term]);

    // Upwards when there is no room below, in a dialog or on a short screen.
    useLayoutEffect(() => {
        const control = box.current?.getBoundingClientRect();
        const height = panel.current?.offsetHeight ?? 0;

        if (control) {
            const frame = box.current
                ?.closest('[role="dialog"]')
                ?.getBoundingClientRect();
            const below =
                Math.min(frame?.bottom ?? Infinity, window.innerHeight) -
                control.bottom;
            const above = control.top - Math.max(frame?.top ?? 0, 0);

            setUp(below < height + 8 && above > below);
        }
    }, [box]);

    useEffect(() => {
        search.current?.focus({ preventScroll: true });
    }, []);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            if (!box.current?.contains(event.target as Node)) {
                onClose();
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, [box, onClose]);

    useEffect(() => {
        list.current
            ?.querySelector('[data-active="true"]')
            ?.scrollIntoView?.({ block: 'nearest' });
    }, [active]);

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActive((index) => Math.min(index + 1, found.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter') {
            // Never submits the form half-way through choosing.
            event.preventDefault();

            if (found[active]) {
                onSelect(found[active].value);
            }
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            onClose();
        } else if (event.key === 'Tab') {
            onClose();
        }
    };

    return (
        <div
            ref={panel}
            className={cn(
                'bg-popover text-popover-foreground absolute inset-x-0 z-50 overflow-hidden rounded-md border shadow-md',
                up ? 'bottom-full mb-1' : 'top-full mt-1',
            )}
        >
            <div className="flex items-center gap-2 border-b px-3">
                <Search
                    className="text-muted-foreground size-4 shrink-0"
                    aria-hidden="true"
                />
                <input
                    ref={search}
                    type="text"
                    role="combobox"
                    aria-label={label}
                    aria-expanded
                    aria-controls={listId}
                    aria-autocomplete="list"
                    aria-activedescendant={
                        found[active]
                            ? `${listId}-${found[active].value}`
                            : undefined
                    }
                    autoComplete="off"
                    className="placeholder:text-muted-foreground h-10 w-full min-w-0 bg-transparent text-base outline-none md:text-sm"
                    placeholder={t('onboarding.mobile.search_country')}
                    value={term}
                    onChange={(event) => {
                        setTerm(event.target.value);
                        setActive(0);
                    }}
                    onKeyDown={onKeyDown}
                />
            </div>

            <ul
                ref={list}
                id={listId}
                role="listbox"
                aria-label={label}
                className="max-h-60 overflow-y-auto py-1"
            >
                {found.length === 0 && (
                    <li className="text-muted-foreground px-3 py-2 text-sm">
                        {t('onboarding.mobile.no_country')}
                    </li>
                )}
                {found.map((option, index) => (
                    <li
                        key={option.value}
                        id={`${listId}-${option.value}`}
                        role="option"
                        aria-selected={option.value === value}
                        data-active={index === active}
                        onMouseDown={(event) => {
                            event.preventDefault();
                            onSelect(option.value);
                        }}
                        onMouseMove={() => setActive(index)}
                        className={cn(
                            'flex cursor-pointer items-center gap-3 px-3 py-2 text-sm pointer-coarse:py-2.5',
                            index === active && 'bg-accent',
                            option.value === value && 'font-medium',
                        )}
                    >
                        <CountryFlag country={option.value} />
                        <span className="min-w-0 flex-1 truncate">
                            {option.label}
                        </span>
                        {option.code && (
                            <span className="text-muted-foreground shrink-0 tabular-nums">
                                +{option.code}
                            </span>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}
