import { useId, type ReactNode } from 'react';
import CorrectionLine from '@/components/forms/correction-line';
import InfoTip from '@/components/info-tip';
import { Label } from '@/components/ui/label';
import { useErrorToast } from '@/hooks/use-error-toast';
import { cn } from '@/lib/utils';

type FieldRenderProps = {
    id: string;
    'aria-describedby': string | undefined;
    'aria-invalid': boolean | undefined;
    'aria-required': boolean | undefined;
};

/**
 * Label, description, control, and error for one form field (§33.5).
 *
 * The control is a render prop rather than a plain child so this component can
 * hand it the accessibility wiring — matching `id`, `aria-describedby` pointing
 * at both the description and the error, `aria-invalid`, `aria-required`. Getting
 * that right once here is the difference between a form that works with a screen
 * reader and one that only looks like it does (§33.9).
 *
 * The error sits directly beneath its own field, never collected in a summary at
 * the top: someone correcting a long KYC form should not have to work out which
 * of fourteen inputs a message refers to.
 */
export default function FormField({
    label,
    children,
    description,
    info,
    error,
    required = false,
    hint,
    correction,
    className,
}: {
    label: string;
    children: (props: FieldRenderProps) => ReactNode;
    /**
     * One short line of guidance, always under the control: above it, it would
     * push this box lower than the one beside it (owner, 2026-12-30).
     */
    description?: string;
    /** A rule of this field, behind a mark beside its label. */
    info?: string;
    error?: string;
    required?: boolean;
    /** Secondary note shown after the control, e.g. a format reminder. */
    hint?: string;
    /**
     * Banij asked for this field to be fixed (D117): its note, or an empty
     * string when there is none. Left out when nothing was asked.
     */
    correction?: string;
    className?: string;
}) {
    const id = useId();
    const correctionId =
        correction !== undefined ? `${id}-correction` : undefined;
    useErrorToast(error);
    const descriptionId = description ? `${id}-description` : undefined;
    const errorId = error ? `${id}-error` : undefined;
    const hintId = hint ? `${id}-hint` : undefined;

    const infoId = info ? `${id}-info` : undefined;

    const describedBy =
        [errorId, correctionId, descriptionId, hintId, infoId]
            .filter(Boolean)
            .join(' ') || undefined;

    return (
        <div className={cn('grid content-start gap-2', className)}>
            {/* The mark is beside the label, not in it: pressing it must not
                put the cursor in the field. */}
            <div className="flex items-center gap-1.5">
                <Label
                    htmlFor={id}
                    className={cn(
                        'flex items-center gap-1',
                        error && 'text-danger',
                    )}
                >
                    {label}
                    {required && (
                        <>
                            <span className="text-danger" aria-hidden="true">
                                *
                            </span>
                            <span className="sr-only">(required)</span>
                        </>
                    )}
                </Label>
                {info && <InfoTip text={info} />}
            </div>
            {info && (
                <span id={infoId} className="sr-only">
                    {info}
                </span>
            )}

            {children({
                id,
                'aria-describedby': describedBy,
                'aria-invalid': error ? true : undefined,
                'aria-required': required || undefined,
            })}

            {/* Only where asked for: it reads the page's words, and a field is
                also drawn where there is no page (ConfirmIdentityHost). */}
            {correction !== undefined && (
                <CorrectionLine id={correctionId} note={correction} />
            )}

            {description && (
                <p id={descriptionId} className="text-muted-foreground text-xs">
                    {description}
                </p>
            )}

            {hint && !error && (
                <p id={hintId} className="text-muted-foreground text-xs">
                    {hint}
                </p>
            )}

            {/* Shown as a notification; kept here for screen readers. */}
            {error && (
                <p id={errorId} className="sr-only">
                    {error}
                </p>
            )}
        </div>
    );
}
