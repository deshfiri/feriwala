import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ComponentProps } from 'react';
import { ChevronDown } from '@/components/icons';
import CountryFlag from '@/components/country-flag';
import CountryList from '@/components/forms/country-list';
import type { CountryOption } from '@/components/forms/country-list';
import { useTranslation } from '@/hooks/use-translation';
import {
    formatNational,
    limitPhone,
    parsePhone,
    phoneCountry,
    phoneExample,
} from '@/lib/phone';
import { cn } from '@/lib/utils';

export type DiallingCode = {
    value: string;
    label: string;
    name: string;
    code: string;
};

/**
 * A mobile number of any country: the flag and calling code, then the number.
 *
 * The number must be a mobile of the chosen country; until it is, the form does
 * not submit and the field says what one looks like. A number pasted in full
 * (`+44 7…`) chooses its own country. The server checks the same rules again.
 * With one country in `codes` there is nothing to choose: its flag and code
 * stand still, and a number of any other country is wrong.
 */
export default function PhoneField({
    codes,
    country,
    number,
    onCountryChange,
    onNumberChange,
    hideMessage = false,
    stored,
    className,
    disabled,
    ...props
}: {
    codes: DiallingCode[];
    country: string;
    number: string;
    onCountryChange: (value: string) => void;
    onNumberChange: (value: string) => void;
    /** The server's own message is already shown for what was typed. */
    hideMessage?: boolean;
    /** What is saved now, which may stay even in an old shape. */
    stored?: string;
} & Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'type'>) {
    const { t } = useTranslation();
    const box = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);
    const [open, setOpen] = useState(false);
    const [focused, setFocused] = useState(false);
    const [left, setLeft] = useState(false);
    // Tabbing in selects the whole number, to type over it.
    const selected = useRef(false);
    const close = useCallback(() => setOpen(false), []);

    const options = useMemo<CountryOption[]>(
        () =>
            codes.map(({ value, name, code }) => ({
                value,
                label: name,
                code,
            })),
        [codes],
    );
    const chosen = codes.find((option) => option.value === country);
    const parsed = parsePhone(country, number);
    const wrong = number !== '' && parsed === null && number !== stored;
    const message = t('onboarding.mobile.invalid', {
        country: chosen?.name ?? '',
        // Kept on one line.
        example: phoneExample(country).replace(/ /g, '\u00a0'),
    });

    useEffect(() => {
        input.current?.setCustomValidity(wrong ? message : '');
    }, [wrong, message]);

    // Writing it as plain digits loses that selection, and what is typed next
    // would land after a full number and be dropped.
    useLayoutEffect(() => {
        if (focused && selected.current) {
            selected.current = false;
            input.current?.select();
        }
    }, [focused]);

    const type = (text: string) => {
        const digits = limitPhone(country, text);
        const typedIn = phoneCountry(digits, country);
        const fullCountry = codes.some(({ value }) => value === typedIn)
            ? typedIn
            : null;
        const owner = fullCountry ?? country;
        const found = parsePhone(owner, digits);
        const next = found?.country ?? owner;

        if (next !== country) {
            onCountryChange(next);
        }

        onNumberChange(fullCountry && found ? found.national : digits);
    };

    return (
        <div>
            <div
                ref={box}
                className={cn(
                    'border-input relative flex h-9 w-full min-w-0 items-center rounded-lg border bg-transparent shadow-xs transition-[color,box-shadow] max-sm:h-10',
                    'focus-within:border-ring focus-within:ring-ring/50 focus-within:ring-[3px]',
                    (props['aria-invalid'] || (left && wrong)) &&
                        'border-destructive ring-destructive/20',
                    disabled && 'opacity-50',
                    className,
                )}
            >
                {codes.length === 1 ? (
                    <span
                        className="bg-muted flex h-full shrink-0 items-center gap-2 rounded-s-md border-e px-3 text-sm"
                        data-test="phone-code"
                    >
                        <CountryFlag country={codes[0].value} />
                        <span className="tabular-nums">+{codes[0].code}</span>
                    </span>
                ) : (
                    <button
                        type="button"
                        disabled={disabled}
                        aria-haspopup="listbox"
                        aria-expanded={open}
                        aria-label={`${t('onboarding.mobile.country')}: ${chosen?.label ?? ''}`}
                        onClick={() => setOpen((was) => !was)}
                        className="hover:bg-accent focus-visible:bg-accent flex h-full shrink-0 items-center gap-2 rounded-s-md border-e px-3 text-sm outline-none disabled:cursor-not-allowed"
                    >
                        {chosen && <CountryFlag country={chosen.value} />}
                        <span className="tabular-nums">+{chosen?.code}</span>
                        <ChevronDown
                            className="text-muted-foreground size-4"
                            aria-hidden="true"
                        />
                    </button>
                )}
                <input
                    {...props}
                    ref={input}
                    type="tel"
                    inputMode="tel"
                    autoComplete="tel-national"
                    disabled={disabled}
                    placeholder={phoneExample(country)}
                    // Plain digits while typing, so the cursor stays put; as
                    // the country writes it when done.
                    value={
                        !focused && parsed
                            ? formatNational(parsed.country, parsed.national)
                            : number
                    }
                    onFocus={({ currentTarget: field }) => {
                        selected.current =
                            field.value !== '' &&
                            field.selectionStart === 0 &&
                            field.selectionEnd === field.value.length;
                        setFocused(true);
                    }}
                    onBlur={() => {
                        setFocused(false);
                        setLeft(true);

                        if (parsed && parsed.national !== number) {
                            onNumberChange(parsed.national);
                        }
                    }}
                    onChange={(event) => type(event.target.value)}
                    aria-invalid={
                        props['aria-invalid'] || (left && wrong) || undefined
                    }
                    className="placeholder:text-muted-foreground h-full w-0 min-w-0 flex-1 rounded-e-md bg-transparent px-3 text-base tabular-nums outline-none disabled:cursor-not-allowed md:text-sm"
                />
                {open && (
                    <CountryList
                        box={box}
                        options={options}
                        value={country}
                        label={t('onboarding.mobile.country')}
                        onClose={close}
                        onSelect={(choice) => {
                            onCountryChange(choice);
                            setOpen(false);
                            input.current?.focus();
                        }}
                    />
                )}
            </div>

            {left && !focused && wrong && !hideMessage && (
                <p
                    role="alert"
                    className="text-danger mt-2 text-xs font-medium"
                    data-test="phone-wrong"
                >
                    {message}
                </p>
            )}
        </div>
    );
}
