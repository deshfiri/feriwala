import { TriangleAlert } from '@/components/icons';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * "Banij asked you to fix this", with Banij's note (D117): under a field, or
 * under a part of a form, wherever a reviewer sent something back. Renders
 * nothing when `note` is undefined (nothing was asked); an empty string means
 * asked without a note.
 */
export default function CorrectionLine({
    note,
    label,
    id,
    className,
}: {
    note: string | undefined;
    /** Names the field, where the line stands under a whole part of the form. */
    label?: string;
    id?: string;
    className?: string;
}) {
    const { t } = useTranslation();

    if (note === undefined) {
        return null;
    }

    const text =
        note === ''
            ? t('onboarding.correction.fix_this')
            : t('onboarding.correction.fix_this_note', { note });

    return (
        <p
            id={id}
            className={cn(
                'text-warning flex items-start gap-1.5 text-sm',
                className,
            )}
        >
            <TriangleAlert
                className="mt-0.5 size-4 shrink-0"
                aria-hidden="true"
            />
            <span>
                {label && <span className="font-medium">{label}: </span>}
                {text}
            </span>
        </p>
    );
}
