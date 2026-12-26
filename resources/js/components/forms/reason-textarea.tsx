import { useState, type ChangeEvent, type ComponentProps } from 'react';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import { useTranslation } from '@/hooks/use-translation';
import {
    REASON_PRESETS,
    SECURITY_REASON_CONTEXTS,
    type ReasonContext,
} from '@/lib/reasons';
type Props = ComponentProps<'textarea'> & {
    /** Which ready-made reasons to offer; defaults to the general set. */
    context?: ReasonContext;
    /**
     * What is sent when nothing is chosen, shown as the first choice in place
     * of "Choose a reason…". Choosing it posts nothing: the server fills in
     * the same text.
     */
    fallback?: string;
};

const OTHER = '__other';

/**
 * A reason is only demanded where it is a security matter: who can do what,
 * an account's standing, and moving money by hand ({@see SECURITY_REASON_CONTEXTS}).
 * Everywhere else it is optional, and the server fills in "No reason given."
 * when it is left out.
 */
const SECURITY_CONTEXTS: ReasonContext[] = SECURITY_REASON_CONTEXTS;

/**
 * A reason, chosen rather than typed: a list of ready-made reasons for the part
 * of the system it is asked in, and "Other" to write one by hand. Drawn with
 * the shared `NativeSelect` and `Textarea`, so it looks like every other
 * dropdown and text box on the form it sits in (polish, 2026-12-15).
 *
 * A drop-in for the `<textarea name="reason">` it replaces. Chosen from the
 * list, the reason is posted exactly as a typed one would be (a hidden field of
 * the same name); under "Other" the textarea appears with every prop it was
 * given. A controlled caller (`value` / `onChange`) is told the chosen text the
 * same way it is told typing, so nothing downstream changes.
 */
export default function ReasonTextarea({
    context = 'generic',
    fallback,
    name,
    required: requiredProp,
    id,
    value,
    defaultValue,
    onChange,
    className,
    ...rest
}: Props) {
    const { t } = useTranslation();
    const required = requiredProp && SECURITY_CONTEXTS.includes(context);

    const keys = REASON_PRESETS[context] ?? REASON_PRESETS.generic;
    const textOf = (key: string) => t(`reasons.items.${key}`);

    const initial = String(value ?? defaultValue ?? '');
    const initialKey = keys.find((key) => textOf(key) === initial);

    const [choice, setChoice] = useState<string>(
        initialKey ?? (initial !== '' ? OTHER : ''),
    );

    // A controlled caller that sets the reason itself (cleared after a save,
    // the same window opened again for another row) is followed, so the list
    // never shows one reason while the form holds another.
    const [given, setGiven] = useState(value);

    if (value !== given) {
        setGiven(value);

        if (value !== undefined) {
            const text = String(value);
            const key = keys.find((item) => textOf(item) === text);
            const shown =
                choice !== '' && choice !== OTHER ? textOf(choice) : null;

            // Under "Other" the box shows what is typed, whatever it is:
            // choosing "Other" itself empties the value.
            if (choice !== OTHER && shown !== text) {
                setChoice(key ?? (text !== '' ? OTHER : ''));
            }
        }
    }

    const preset = choice !== '' && choice !== OTHER ? textOf(choice) : null;

    const emit = (text: string) =>
        onChange?.({
            target: { value: text, name },
            currentTarget: { value: text, name },
        } as unknown as ChangeEvent<HTMLTextAreaElement>);

    const choose = (next: string) => {
        setChoice(next);
        emit(next === '' || next === OTHER ? '' : textOf(next));
    };

    return (
        <div className="space-y-2">
            <NativeSelect
                id={id}
                value={choice}
                required={required && preset === null && choice !== OTHER}
                aria-label={rest['aria-label']}
                aria-invalid={rest['aria-invalid']}
                aria-describedby={rest['aria-describedby']}
                onChange={(event) => choose(event.target.value)}
            >
                <option value="">{fallback ?? t('reasons.choose')}</option>
                {keys.map((key) => (
                    <option key={key} value={key}>
                        {textOf(key)}
                    </option>
                ))}
                <option value={OTHER}>{t('reasons.other')}</option>
            </NativeSelect>

            {preset !== null && name !== undefined && (
                <input type="hidden" name={name} value={preset} />
            )}

            {choice === OTHER && (
                <Textarea
                    {...rest}
                    minLength={required ? rest.minLength : undefined}
                    name={name}
                    required={required}
                    rows={rest.rows ?? 3}
                    placeholder={t('reasons.write')}
                    value={value}
                    defaultValue={
                        value === undefined ? defaultValue : undefined
                    }
                    onChange={onChange}
                    className={className}
                    // Typing is the point of "Other": go straight to it.
                    autoFocus
                />
            )}
        </div>
    );
}
